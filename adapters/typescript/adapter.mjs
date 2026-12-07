// coupling-lens P1a: TypeScript evidence collector (ts-morph).
// Generic AST patterns only. No feature/function names from the target
// codebase are hardcoded. No network, no LLM. Read-only over the target.
import { Project, Node, SyntaxKind, ts } from 'ts-morph';
import fs from 'node:fs';
import path from 'node:path';

const TARGET = path.resolve(process.argv[2] ?? path.join(import.meta.dirname, '..', 'target'));
const SRC = path.join(TARGET, 'src');
const SNAPSHOT = 'snapshot-1';

const rel = (abs) => path.relative(TARGET, abs).split(path.sep).join('/');
const isProduction = (abs) => {
  const r = rel(abs);
  return r.startsWith('src/') && /\.tsx?$/.test(r) && !r.endsWith('.d.ts')
    && !/\.test\.tsx?$/.test(r) && !r.split('/').includes('__tests__');
};

// ---- project ---------------------------------------------------------------
const project = new Project({
  tsConfigFilePath: path.join(TARGET, 'tsconfig.json'),
  skipAddingFilesFromTsConfig: false,
});
// Add production files the tsconfig excludes (client bundles etc.) so the
// walk covers all production callables under src/.
const walkDir = (dir, out = []) => {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walkDir(p, out);
    else out.push(p);
  }
  return out;
};
const present = new Set(project.getSourceFiles().map((f) => f.getFilePath()));
for (const f of walkDir(SRC).filter(isProduction)) {
  if (!present.has(f)) project.addSourceFileAtPath(f);
}
const checker = project.getTypeChecker();
const sourceFiles = project.getSourceFiles().filter((f) => isProduction(f.getFilePath()));
sourceFiles.sort((a, b) => (rel(a.getFilePath()) < rel(b.getFilePath()) ? -1 : 1));

// ---- helpers ---------------------------------------------------------------
const FUNCTION_LIKE = new Set([
  SyntaxKind.FunctionDeclaration, SyntaxKind.MethodDeclaration,
  SyntaxKind.Constructor, SyntaxKind.GetAccessor, SyntaxKind.SetAccessor,
  SyntaxKind.FunctionExpression, SyntaxKind.ArrowFunction,
]);
const isFunctionLike = (n) => FUNCTION_LIKE.has(n.getKind());

function* descendants(root) {
  for (const child of root.getChildren()) {
    if (child !== root && isFunctionLike(child)) continue; // nested callable boundary
    yield child;
    yield* descendants(child);
  }
}

function terminalName(expr) {
  if (!expr) return null;
  if (Node.isIdentifier(expr)) return expr.getText();
  if (Node.isPropertyAccessExpression(expr)) return expr.getName();
  if (Node.isElementAccessExpression(expr)) {
    const arg = expr.getArgumentExpression();
    if (arg && (Node.isStringLiteral(arg) || Node.isIdentifier(arg))) return arg.getText().replace(/^['"]|['"]$/g, '');
    return null;
  }
  if (Node.isCallExpression(expr)) return terminalName(expr.getExpression());
  if (Node.isParenthesizedExpression(expr) || Node.isAsExpression(expr)
    || Node.isSatisfiesExpression(expr) || Node.isNonNullExpression(expr)) {
    return terminalName(expr.getExpression());
  }
  return null;
}

function resolveCall(exprNode, fallback) {
  try {
    const sym = checker.getSymbolAtLocation(exprNode);
    if (sym) {
      let s = sym;
      if (s.getFlags() & ts.SymbolFlags.Alias) {
        const aliased = checker.getAliasedSymbol(s);
        if (aliased) s = aliased;
      }
      const decls = s.getDeclarations();
      const name = s.getName() || fallback;
      return { name, resolved: Boolean(decls && decls.length > 0) };
    }
  } catch { /* unresolved */ }
  return { name: fallback, resolved: false };
}

const CRUD = { select: 'read', insert: 'write', update: 'write', upsert: 'write', delete: 'delete' };
const isStringLitArg = (call, i = 0) => {
  const a = call.getArguments()[i];
  return a && Node.isStringLiteral(a) ? a.getLiteralText() : null;
};

// Analyze one from('table') call: walk up the method chain, return verbs in
// chain order and every CallExpression node belonging to the chain.
function analyzeFromChain(fromCall) {
  const methods = [];
  const chainNodes = new Set([fromCall]);
  let cur = fromCall;
  for (;;) {
    const parent = cur.getParent();
    if (parent && Node.isPropertyAccessExpression(parent) && parent.getExpression() === cur) {
      const grand = parent.getParent();
      if (grand && Node.isCallExpression(grand) && grand.getExpression() === parent) {
        methods.push(parent.getName());
        chainNodes.add(grand);
        cur = grand;
        continue;
      }
    }
    break;
  }
  return { methods, chainNodes };
}

// ---- unit discovery ----------------------------------------------------------
function qualifiedName(node, kind, ctx) {
  if (kind === 'function') return node.getName();
  if (kind === 'method') {
    const parent = node.getParent();
    let owner = 'object';
    if (parent && (Node.isClassDeclaration(parent) || Node.isClassExpression(parent))) {
      owner = parent.getName() ?? 'AnonymousClass';
    } else if (parent && Node.isObjectLiteralExpression(parent)) {
      const up = parent.getParent();
      if (up && Node.isVariableDeclaration(up)) owner = up.getName();
      else if (up && Node.isPropertyAssignment(up)) owner = up.getName();
    }
    const name = Node.isConstructorDeclaration(node) ? 'constructor' : node.getName();
    return `${owner}.${name}`;
  }
  if (kind === 'variable') return node.getName(); // VariableDeclaration
  return null;
}

function collectUnits(sf) {
  const roots = []; // {node, kind, nameHint}
  for (const n of sf.getDescendants()) {
    if (Node.isFunctionDeclaration(n) && n.getName()) roots.push({ node: n, kind: 'function' });
    else if (Node.isMethodDeclaration(n) || Node.isConstructorDeclaration(n)
      || Node.isGetAccessorDeclaration(n) || Node.isSetAccessorDeclaration(n)) {
      roots.push({ node: n, kind: 'method' });
    } else if (Node.isVariableDeclaration(n)) {
      const init = n.getInitializer();
      if (init && (Node.isArrowFunction(init) || Node.isFunctionExpression(init))) {
        roots.push({ node: init, kind: 'variable', nameHint: n.getName() });
      }
    } else if ((Node.isArrowFunction(n) || Node.isFunctionExpression(n))
      && n.getParent() && Node.isCallExpression(n.getParent())) {
      roots.push({ node: n, kind: 'anonymous' });
    }
  }
  const rootSet = new Set(roots.map((r) => r.node));
  const byNode = new Map();
  const usedIds = new Set();
  const file = rel(sf.getFilePath());
  for (const r of roots) {
    let q;
    if (r.kind === 'variable') q = r.nameHint;
    else if (r.kind === 'anonymous') {
      // enclosing unit's qualified name (resolved later if not yet known)
      let enc = null;
      let anc = r.node.getParent();
      while (anc) {
        if (rootSet.has(anc) && byNode.has(anc)) { enc = byNode.get(anc); break; }
        anc = anc.getParent();
      }
      const call = r.node.getParent();
      const callee = terminalName(call.getExpression()) ?? 'callback';
      q = `${enc ?? path.posix.basename(file).replace(/\.tsx?$/, '')}~${callee}@${r.node.getStartLineNumber()}`;
    } else q = qualifiedName(r.node, r.kind, {});
    let id = `ts:${file}:${q}`;
    if (usedIds.has(id)) id = `${id}@${r.node.getStartLineNumber()}`;
    if (usedIds.has(id)) id = `${id}#${usedIds.size}`;
    usedIds.add(id);
    byNode.set(r.node, q);
    r.id = id;
    r.qualified = q;
  }
  return roots;
}

// ---- per-unit evidence -------------------------------------------------------
function unitEvidence(root) {
  const operations = [];
  const resources = [];
  const seenRes = new Set();
  const calls = [];
  const addRes = (r) => { if (!seenRes.has(r)) { seenRes.add(r); resources.push(r); } };

  // Pass 1: from() chains (mark member calls consumed; emit at the from call).
  const chainByFrom = new Map();
  const consumed = new Set();
  for (const n of descendants(root.node)) {
    if (!Node.isCallExpression(n)) continue;
    const e = n.getExpression();
    if (Node.isPropertyAccessExpression(e) && e.getName() === 'from') {
      const table = isStringLitArg(n);
      if (table !== null) {
        const { methods, chainNodes } = analyzeFromChain(n);
        chainByFrom.set(n, { table, methods });
        for (const c of chainNodes) consumed.add(c);
      }
    }
  }

  // Pass 2: lexical-order emission.
  for (const n of descendants(root.node)) {
    if (!Node.isCallExpression(n)) continue;
    if (chainByFrom.has(n)) {
      const { table, methods } = chainByFrom.get(n);
      addRes(`db:unknown:unknown:${table}`);
      for (const m of methods) if (CRUD[m]) operations.push(`${CRUD[m]}:${table}`);
      continue;
    }
    if (consumed.has(n)) continue;
    const e = n.getExpression();
    if (Node.isPropertyAccessExpression(e) && e.getName() === 'rpc') {
      const name = isStringLitArg(n);
      if (name !== null) {
        operations.push(`rpc:${name}`);
        addRes(`rpc:supabase:${name}`);
        continue;
      }
    }
    if (Node.isIdentifier(e) && e.getText() === 'fetch') {
      operations.push('call:fetch');
      calls.push({ name: 'fetch', resolved: true, line: n.getStartLineNumber() });
      const url = isStringLitArg(n);
      if (url !== null) {
        try { addRes(`external:${new URL(url).hostname}`); } catch { /* not an absolute URL */ }
      }
      continue;
    }
    const fallback = terminalName(e);
    if (fallback === null) {
      calls.push({ name: e.getText().slice(0, 40), resolved: false, line: n.getStartLineNumber() });
      continue;
    }
    const { name, resolved } = resolveCall(e, fallback);
    operations.push(`call:${name}`);
    calls.push({ name, resolved, line: n.getStartLineNumber() });
  }
  return { operations, resources, calls };
}

// ---- run ---------------------------------------------------------------------
const units = [];
const extUnits = [];
const extFiles = [];
let fileCount = 0;
for (const sf of sourceFiles) {
  fileCount += 1;
  const file = rel(sf.getFilePath());
  const imports = sf.getImportDeclarations().map((d) => {
    const target = d.getModuleSpecifierSourceFile();
    return {
      specifier: d.getModuleSpecifierValue(),
      resolved: target ? rel(target.getFilePath()) : null,
    };
  });
  extFiles.push({ file, imports });
  for (const root of collectUnits(sf)) {
    const { operations, resources, calls } = unitEvidence(root);
    units.push({
      id: root.id, file, line: root.node.getStartLineNumber(),
      resources, operations, sequence_kind: 'static-lexical',
    });
    extUnits.push({ id: root.id, file, line: root.node.getStartLineNumber(), calls });
  }
  if (fileCount % 50 === 0) console.error(`files processed: ${fileCount}/${sourceFiles.length}`);
}
units.sort((a, b) => (a.file < b.file ? -1 : a.file > b.file ? 1 : a.line - b.line || (a.id < b.id ? -1 : 1)));
extUnits.sort((a, b) => (a.id < b.id ? -1 : 1));

fs.writeFileSync(path.join(import.meta.dirname, 'evidence.json'),
  JSON.stringify({ schema_version: 1, snapshot: SNAPSHOT, units }, null, 2) + '\n');
fs.writeFileSync(path.join(import.meta.dirname, 'evidence-extended.json'),
  JSON.stringify({ schema_version: 1, snapshot: SNAPSHOT, files: extFiles, units: extUnits }, null, 2) + '\n');
console.error(`done: files=${sourceFiles.length} units=${units.length}`);
