#!/usr/bin/env php
<?php
/**
 * coupling-lens P1b — PHP resource collector.
 *
 * Walks the .php files of a Laravel-style codebase with nikic/php-parser
 * (AST only; no type inference engine) and emits coupling-lens evidence
 * (design doc 5.3): one unit per callable — class methods, functions, and
 * closures as their own units — with
 *
 *   operations : `call:<name>` tokens in lexical (source) order. Class
 *                calls are named by the syntactically resolved FQCN
 *                (`call:<FQCN>::<method>`); method calls are named that
 *                way only when the receiver type is known from local
 *                evidence ($this, typed parameter/property, or a local
 *                variable assigned `new X` / `X::...()`), otherwise the
 *                bare method name is used. This collector does NOT do
 *                PHPStan-style type inference; see limitations.
 *   resources  : resource IDs per design doc 5.1, connection/schema
 *                `unknown`:
 *                - Eloquent model references (static calls on a model,
 *                  `new Model`, model type-hints in parameters/return,
 *                  calls on a model-typed receiver, relation returns
 *                  inside a model) -> db:unknown:unknown:<table>, where
 *                  <table> is the model's literal `protected $table` if
 *                  declared in the codebase, else the Laravel convention
 *                  (snake_case plural of the class basename).
 *                - DB facade `table('x')` (direct or via a chain) and
 *                  query-builder starts on it -> db:unknown:unknown:x.
 *                - DB::select/insert/update/delete with a literal SQL
 *                  string -> table names after FROM/INTO/UPDATE/JOIN.
 *                - Cache facade key methods -> cache:<literal key>, the
 *                  literal prefix of an interpolated key, or
 *                  cache:unknown when the key is not literal.
 *                - Http facade verbs with a literal URL ->
 *                  external:<host>.
 *                - Storage facade -> external:storage.
 *                Queue job dispatch is a plain call token; no resource.
 *
 * Facades are recognised by their resolved framework class name
 * (Illuminate\Support\Facades\<Name>) after `use`-alias resolution via
 * php-parser's NameResolver. No application, model, or table names are
 * hardcoded anywhere in this collector.
 *
 * Unit identity (design doc 5.1), matching the call-graph importer:
 *   method   php:<path>:<FQCN>::<method>
 *   function php:<path>:<fq function name>
 *   closure  php:<path>:<enclosing symbol>::closure@<line>
 *            (a second closure starting on the same line gets `#2`, a third `#3`)
 *   anon-class method
 *            php:<path>:<enclosing symbol>::anon@<class line>::<method>
 *   file scope
 *            php:<path>:{global}
 *
 * Usage:
 *   php collect_resources.php <root> --snapshot <label> \
 *       --output evidence.json [--report report.json] \
 *       [--exclude <dir name>]...
 *
 * Files under a directory named vendor, tests, node_modules or .git are
 * always skipped. --exclude adds a directory name to that list (exact,
 * case-sensitive match on one path segment) and can be repeated, e.g.
 * `--exclude seeders --exclude factories`.
 *
 * The optional report JSON carries the model->table mapping table (with
 * the mapping source per model), every db:* extraction with its call
 * site, and run statistics, for later verification.
 */

declare(strict_types=1);

// `composer install` in this directory puts the autoloader in ./vendor;
// ./tools/vendor is the layout used by the evaluation runs.
$autoload = null;
foreach ([__DIR__ . '/vendor/autoload.php', __DIR__ . '/tools/vendor/autoload.php'] as $candidate) {
    if (is_file($candidate)) {
        $autoload = $candidate;
        break;
    }
}
if ($autoload === null) {
    fwrite(STDERR, "nikic/php-parser not found: run `composer install` in " . __DIR__ . "\n");
    exit(2);
}
require $autoload;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

// ---------------------------------------------------------------------------
// Small helpers
// ---------------------------------------------------------------------------

/** Laravel Str::snake equivalent for a class basename. */
function snake_case(string $name): string
{
    if (ctype_lower($name)) {
        return $name;
    }
    $name = preg_replace('/\s+/u', '', ucwords($name));
    return strtolower(preg_replace('/(.)(?=[A-Z])/u', '$1_', $name));
}

/**
 * Pluralize one lowercase word with the standard Laravel (doctrine-
 * inflector) regular rules plus a small irregular map.
 * Returns [plural, irregularUsed].
 */
function pluralize_word(string $word): array
{
    static $uncountable = [
        // doctrine-inflector uncountable list (subset relevant to table names).
        'access', 'advice', 'agenda', 'aid', 'art', 'baggage', 'blood',
        'butter', 'cash', 'chaos', 'clothes', 'coal', 'content', 'corn',
        'currency', 'damage', 'data', 'debris', 'deer', 'education',
        'electricity', 'equipment', 'evidence', 'feedback', 'fish', 'flour',
        'food', 'furniture', 'garbage', 'gold', 'grammar', 'grass',
        'hardware', 'harm', 'health', 'help', 'homework', 'honey',
        'humidity', 'information', 'knowledge', 'leisure', 'lightning',
        'literature', 'luggage', 'machinery', 'mail', 'management',
        'merchandise', 'metal', 'milk', 'money', 'mud', 'music', 'nature',
        'news', 'nonsense', 'oil', 'oxygen', 'paper', 'patience',
        'permission', 'pollution', 'poetry', 'police', 'pork', 'poverty',
        'power', 'pride', 'progress', 'publicity', 'quality', 'quantity',
        'research', 'respect', 'rice', 'salad', 'salt', 'sand', 'scenery',
        'seafood', 'series', 'shopping', 'silver', 'snow', 'software',
        'species', 'steam', 'steel', 'sunshine', 'tea', 'tennis',
        'thunder', 'traffic', 'travel', 'trust', 'underwear',
        'unemployment', 'validity', 'violence', 'vision', 'warmth',
        'water', 'weather', 'welfare', 'wheat', 'wildlife', 'wisdom',
        'wood', 'wool', 'work', 'yoga',
    ];
    static $irregular = [
        'person' => 'people', 'man' => 'men', 'woman' => 'women',
        'child' => 'children', 'foot' => 'feet', 'tooth' => 'teeth',
        'goose' => 'geese', 'mouse' => 'mice', 'louse' => 'lice',
        'die' => 'dice', 'ox' => 'oxen', 'knife' => 'knives',
        'life' => 'lives', 'wife' => 'wives', 'leaf' => 'leaves',
        'wolf' => 'wolves', 'half' => 'halves', 'self' => 'selves',
        'shelf' => 'shelves', 'loaf' => 'loaves', 'thief' => 'thieves',
        'potato' => 'potatoes', 'tomato' => 'tomatoes', 'hero' => 'heroes',
        'echo' => 'echoes', 'veto' => 'vetoes', 'cactus' => 'cacti',
        'fungus' => 'fungi', 'nucleus' => 'nuclei', 'focus' => 'foci',
        'phenomenon' => 'phenomena', 'criterion' => 'criteria',
        'analysis' => 'analyses', 'crisis' => 'crises',
        'octopus' => 'octopi', 'virus' => 'viri',
    ];
    if (in_array($word, $uncountable, true)) {
        return [$word, false];
    }
    if (isset($irregular[$word])) {
        return [$irregular[$word], true];
    }
    // Regular rules (doctrine-inflector subset, applied in order).
    if (preg_match('/(quiz)$/', $word)) {
        return [$word . 'zes', false];
    }
    if (preg_match('/^(m|l)ouse$/', $word)) {
        return [preg_replace('/ouse$/', 'ice', $word), true];
    }
    if (preg_match('/(matr|vert|ind)(ix|ex)$/', $word, $m)) {
        return [substr($word, 0, -strlen($m[2])) . 'ices', false];
    }
    if (preg_match('/(x|ch|ss|sh)$/', $word)) {
        return [$word . 'es', false];
    }
    if (preg_match('/([^aeiouy]|qu)y$/', $word)) {
        return [substr($word, 0, -1) . 'ies', false];
    }
    if (preg_match('/(hive|tive)$/', $word)) {
        return [$word . 's', false];
    }
    if (preg_match('/([ti])um$/', $word, $m)) {
        return [substr($word, 0, -1) . 'a', false];
    }
    if (preg_match('/(buffal|tomat|potat)o$/', $word)) {
        return [$word . 'es', false];
    }
    if (preg_match('/(alias|status|campus)$/', $word)) {
        return [$word . 'es', false];
    }
    if (preg_match('/(ax|test)is$/', $word)) {
        return [substr($word, 0, -2) . 'es', false];
    }
    if (preg_match('/sis$/', $word)) {
        return [substr($word, 0, -3) . 'ses', true];
    }
    if (str_ends_with($word, 's')) {
        return [$word, false];
    }
    return [$word . 's', false];
}

/** Laravel convention table for a class basename: snake_case + plural of the last word. */
function convention_table(string $basename): array
{
    $snake = snake_case($basename);
    $parts = explode('_', $snake);
    $last = array_pop($parts);
    [$plural, $irregular] = pluralize_word($last);
    $parts[] = $plural;
    return [implode('_', $parts), $irregular];
}

/** String value of a node if it is a plain string literal, else null. */
function literal_string(?Node $node): ?string
{
    if ($node instanceof Scalar\String_) {
        return $node->value;
    }
    return null;
}

/**
 * Literal key of a cache-key argument: the full string for a literal,
 * the literal prefix for an interpolated string, else null.
 */
function literal_key_prefix(?Node $node): ?string
{
    if ($node instanceof Scalar\String_) {
        return $node->value;
    }
    $encapsed = 'PhpParser\\Node\\Scalar\\InterpolatedString';
    $alt = 'PhpParser\\Node\\Scalar\\Encapsed';
    if ($node instanceof $encapsed || $node instanceof $alt) {
        $first = $node->parts[0] ?? null;
        if ($first !== null && isset($first->value) && is_string($first->value) && $first->value !== '') {
            return $first->value;
        }
    }
    return null;
}

/** Extract table names after FROM/INTO/UPDATE/JOIN in a literal SQL string. */
function sql_tables(string $sql): array
{
    $out = [];
    if (preg_match_all('/\b(?:FROM|INTO|UPDATE|JOIN)\s+`?([A-Za-z_][A-Za-z0-9_.]*)`?/i', $sql, $m)) {
        foreach ($m[1] as $name) {
            if (str_contains($name, '.')) {
                $name = substr($name, strrpos($name, '.') + 1);
            }
            if ($name !== '' && !in_array($name, $out, true)) {
                $out[] = $name;
            }
        }
    }
    return $out;
}

/** All class-name nodes inside a type node (unwrapping nullable/union/etc.). */
function type_class_names(?Node $type): array
{
    if ($type === null) {
        return [];
    }
    if ($type instanceof Name) {
        return [$type->toString()];
    }
    $out = [];
    foreach ($type->getSubNodeNames() as $sub) {
        $v = $type->$sub;
        if ($v instanceof Node) {
            $out = array_merge($out, type_class_names($v));
        } elseif (is_array($v)) {
            foreach ($v as $item) {
                if ($item instanceof Node) {
                    $out = array_merge($out, type_class_names($item));
                }
            }
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Collector
// ---------------------------------------------------------------------------

final class Collector
{
    private const MODEL_BASE = 'Illuminate\\Database\\Eloquent\\Model';
    private const FACADE_NS = 'Illuminate\\Support\\Facades\\';
    /**
     * Laravel's default global class aliases (Facade::defaultAliases()):
     * applications register these with the runtime alias loader, and code
     * imports them with e.g. `use DB;`, which name resolution turns into
     * the single-part root name. Map them back to the facade FQCN.
     */
    private const GLOBAL_ALIASES = [
        'App' => 'Illuminate\\Support\\Facades\\App',
        'Arr' => 'Illuminate\\Support\\Facades\\Arr',
        'Artisan' => 'Illuminate\\Support\\Facades\\Artisan',
        'Auth' => 'Illuminate\\Support\\Facades\\Auth',
        'Blade' => 'Illuminate\\Support\\Facades\\Blade',
        'Broadcast' => 'Illuminate\\Support\\Facades\\Broadcast',
        'Bus' => 'Illuminate\\Support\\Facades\\Bus',
        'Cache' => 'Illuminate\\Support\\Facades\\Cache',
        'Config' => 'Illuminate\\Support\\Facades\\Config',
        'Cookie' => 'Illuminate\\Support\\Facades\\Cookie',
        'Crypt' => 'Illuminate\\Support\\Facades\\Crypt',
        'Date' => 'Illuminate\\Support\\Facades\\Date',
        'DB' => 'Illuminate\\Support\\Facades\\DB',
        'Eloquent' => 'Illuminate\\Database\\Eloquent\\Model',
        'Event' => 'Illuminate\\Support\\Facades\\Event',
        'File' => 'Illuminate\\Support\\Facades\\File',
        'Gate' => 'Illuminate\\Support\\Facades\\Gate',
        'Hash' => 'Illuminate\\Support\\Facades\\Hash',
        'Http' => 'Illuminate\\Support\\Facades\\Http',
        'Js' => 'Illuminate\\Support\\Facades\\Js',
        'Lang' => 'Illuminate\\Support\\Facades\\Lang',
        'Log' => 'Illuminate\\Support\\Facades\\Log',
        'Mail' => 'Illuminate\\Support\\Facades\\Mail',
        'Notification' => 'Illuminate\\Support\\Facades\\Notification',
        'Password' => 'Illuminate\\Support\\Facades\\Password',
        'Queue' => 'Illuminate\\Support\\Facades\\Queue',
        'RateLimiter' => 'Illuminate\\Support\\Facades\\RateLimiter',
        'Redirect' => 'Illuminate\\Support\\Facades\\Redirect',
        'Request' => 'Illuminate\\Support\\Facades\\Request',
        'Response' => 'Illuminate\\Support\\Facades\\Response',
        'Route' => 'Illuminate\\Support\\Facades\\Route',
        'Schema' => 'Illuminate\\Support\\Facades\\Schema',
        'Session' => 'Illuminate\\Support\\Facades\\Session',
        'Storage' => 'Illuminate\\Support\\Facades\\Storage',
        'Str' => 'Illuminate\\Support\\Facades\\Str',
        'URL' => 'Illuminate\\Support\\Facades\\URL',
        'Validator' => 'Illuminate\\Support\\Facades\\Validator',
        'View' => 'Illuminate\\Support\\Facades\\View',
    ];
    private const CACHE_KEY_METHODS = [
        'get', 'put', 'add', 'forever', 'remember', 'rememberForever',
        'forget', 'has', 'pull', 'increment', 'decrement',
    ];
    private const HTTP_VERBS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options'];
    private const SQL_METHODS = ['select', 'insert', 'update', 'delete'];
    private const RELATION_METHODS = [
        'hasOne', 'hasMany', 'belongsTo', 'belongsToMany', 'morphOne',
        'morphMany', 'morphTo', 'morphToMany', 'morphedByMany', 'hasManyThrough',
    ];

    /** @var array<string,array> FQCN => class info */
    public array $classes = [];
    /** @var array<string,?array{table:string,source:string}> memoized model tables */
    private array $modelTableCache = [];
    /** @var array<string,bool> memoized is-model */
    private array $modelCache = [];

    /** @var list<array> finished units */
    public array $units = [];
    /** @var list<array> db extraction records for the report */
    public array $extractions = [];
    /** @var list<array> parse errors */
    public array $parseErrors = [];
    public int $filesWalked = 0;

    /** @var list<array> frame stack (innermost last) */
    private array $frames = [];
    /** @var list<array{fqcn:?string,propTypes:array}> class context stack */
    private array $classCtx = [];
    private string $file = '';

    // -- pass 1: class index -------------------------------------------------

    public function indexFileWithFile(array $stmts, string $file): void
    {
        $this->file = $file;
        $this->indexNodes($stmts, '');
    }

    private function indexNodes(array $nodes, string $ns): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            if ($node instanceof Stmt\Namespace_) {
                $this->indexNodes($node->stmts ?? [], $node->name ? $node->name->toString() : '');
                continue;
            }
            if ($node instanceof Stmt\ClassLike && $node->name !== null) {
                $fqcn = $ns === '' ? $node->name->toString() : $ns . '\\' . $node->name->toString();
                $table = null;
                $propTypes = [];
                foreach ($node->stmts ?? [] as $stmt) {
                    if ($stmt instanceof Stmt\Property) {
                        foreach ($stmt->props as $prop) {
                            $pname = $prop->name->toString();
                            if ($pname === 'table' && $prop->default instanceof Scalar\String_) {
                                $table = $prop->default->value;
                            }
                            $tnames = type_class_names($stmt->type);
                            if ($tnames !== []) {
                                $propTypes[$pname] = $tnames[0];
                            }
                        }
                    }
                    if ($stmt instanceof Stmt\ClassMethod && strtolower($stmt->name->toString()) === '__construct') {
                        foreach ($stmt->params as $param) {
                            if ($param->flags !== 0 && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                                $tnames = type_class_names($param->type);
                                if ($tnames !== []) {
                                    $propTypes[$param->var->name] = $tnames[0];
                                }
                            }
                        }
                    }
                }
                $this->classes[$fqcn] = [
                    'file' => $this->file,
                    'extends' => $node instanceof Stmt\Class_ && $node->extends ? $node->extends->toString() : null,
                    'table' => $table,
                    'propTypes' => $propTypes,
                ];
            }
            // Recurse into anything that can contain class declarations.
            foreach ($node->getSubNodeNames() as $sub) {
                $v = $node->$sub;
                if (is_array($v)) {
                    $this->indexNodes($v, $ns);
                } elseif ($v instanceof Node) {
                    $this->indexNodes([$v], $ns);
                }
            }
        }
    }

    public function isModel(string $fqcn): bool
    {
        if ($fqcn === self::MODEL_BASE) {
            return false; // the framework base class itself is not an application model
        }
        if (isset($this->modelCache[$fqcn])) {
            return $this->modelCache[$fqcn];
        }
        $seen = [];
        $cur = $fqcn;
        $result = false;
        while ($cur !== null && !isset($seen[$cur])) {
            $seen[$cur] = true;
            if ($cur === self::MODEL_BASE) {
                $result = true;
                break;
            }
            $cur = $this->classes[$cur]['extends'] ?? null;
            if ($cur === self::MODEL_BASE) {
                $result = true;
                break;
            }
        }
        return $this->modelCache[$fqcn] = $result;
    }

    /** @return ?array{table:string,source:string} table + mapping source for a model class */
    public function modelTable(string $fqcn): ?array
    {
        if (array_key_exists($fqcn, $this->modelTableCache)) {
            return $this->modelTableCache[$fqcn];
        }
        if (!$this->isModel($fqcn)) {
            return $this->modelTableCache[$fqcn] = null;
        }
        // Explicit $table: own declaration first, then inherited.
        $seen = [];
        $cur = $fqcn;
        while ($cur !== null && !isset($seen[$cur])) {
            $seen[$cur] = true;
            $t = $this->classes[$cur]['table'] ?? null;
            if ($t !== null) {
                return $this->modelTableCache[$fqcn] = ['table' => $t, 'source' => 'explicit'];
            }
            $cur = $this->classes[$cur]['extends'] ?? null;
        }
        $base = str_contains($fqcn, '\\') ? substr($fqcn, strrpos($fqcn, '\\') + 1) : $fqcn;
        [$table, $irregular] = convention_table($base);
        return $this->modelTableCache[$fqcn] = [
            'table' => $table,
            'source' => $irregular ? 'convention-irregular' : 'convention',
        ];
    }

    // -- pass 2: extraction ----------------------------------------------------

    public function extractFile(array $stmts, string $file): void
    {
        $this->file = $file;
        $this->frames = [];
        $this->classCtx = [];
        // Bottom frame: file scope ({global}); emitted only if it observes something.
        $global = $this->newFrame($file . ':{global}', '{global}', 1);
        $global['global'] = true;
        $this->frames[] = $global;
        $this->walkNodes($stmts, false);
        $g = array_pop($this->frames);
        if ($g['operations'] !== [] || $g['resources'] !== []) {
            $this->emit($g);
        }
    }

    /** @var array<string, int> closures seen per file and `<enclosing>::closure@<line>` */
    private array $closureIds = [];

    private function newFrame(string $symbol, string $idSymbol, int $line): array
    {
        return [
            'id' => 'php:' . $this->file . ':' . $idSymbol,
            'symbol' => $symbol,
            'file' => $this->file,
            'line' => $line,
            'operations' => [],
            'resources' => [],
            'resourceSet' => [],
            'varTypes' => [],
            'thisType' => null,
            'propTypes' => [],
            'classFqcn' => null,
            'global' => false,
        ];
    }

    private function &frame(): array
    {
        return $this->frames[count($this->frames) - 1];
    }

    private function emit(array $frame): void
    {
        $this->units[] = [
            'id' => $frame['id'],
            'file' => $frame['file'],
            'line' => $frame['line'],
            'resources' => $frame['resources'],
            'operations' => $frame['operations'],
            'sequence_kind' => 'static-lexical',
        ];
    }

    private function addOp(string $token): void
    {
        $f = &$this->frame();
        $f['operations'][] = $token;
    }

    private function addResource(string $resource, string $via, ?int $line = null, ?array $extra = null): void
    {
        $f = &$this->frame();
        if (!isset($f['resourceSet'][$resource])) {
            $f['resourceSet'][$resource] = true;
            $f['resources'][] = $resource;
        }
        if (str_starts_with($resource, 'db:')) {
            $rec = [
                'unit' => $f['id'],
                'resource' => $resource,
                'via' => $via,
                'file' => $this->file,
                'line' => $line ?? $f['line'],
            ];
            if ($extra !== null) {
                $rec = array_merge($rec, $extra);
            }
            $this->extractions[] = $rec;
        }
    }

    private function addModelResource(string $modelFqcn, string $via, ?int $line = null): void
    {
        $t = $this->modelTable($modelFqcn);
        if ($t === null) {
            return;
        }
        $this->addResource(
            'db:unknown:unknown:' . $t['table'],
            $via,
            $line,
            ['model' => $modelFqcn, 'table_source' => $t['source']]
        );
    }

    /** Pre-scan a callable body for local variable types (flow-insensitive). */
    private function collectVarTypes(Node $node, array &$varTypes): void
    {
        if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
            $t = $this->exprClass($node->expr);
            if ($t !== null) {
                $varTypes[$node->var->name] = $t;
            }
        }
        if ($node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_
            || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction
            || $node instanceof Stmt\Class_) {
            return; // nested callable boundary (the node itself is handled by caller)
        }
        foreach ($node->getSubNodeNames() as $sub) {
            $v = $node->$sub;
            if ($v instanceof Node) {
                $this->collectVarTypes($v, $varTypes);
            } elseif (is_array($v)) {
                foreach ($v as $item) {
                    if ($item instanceof Node) {
                        $this->collectVarTypes($item, $varTypes);
                    }
                }
            }
        }
    }

    /** Class an expression is known to produce: `new X` or `X::...()`. */
    private function exprClass(Node $expr): ?string
    {
        if ($expr instanceof Expr\New_ && $expr->class instanceof Name) {
            return $expr->class->toString();
        }
        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Name) {
            return $this->resolveSpecialName($expr->class->toString());
        }
        return null;
    }

    private function resolveSpecialName(string $name): ?string
    {
        $f = $this->frame();
        if ($name === 'self' || $name === 'static') {
            return $f['classFqcn'];
        }
        if ($name === 'parent') {
            $cf = $f['classFqcn'];
            return $cf !== null ? ($this->classes[$cf]['extends'] ?? null) : null;
        }
        return $name;
    }

    /** Resolved receiver class of a method-call target expression, if locally known. */
    private function receiverClass(Node $expr, array $frame): ?string
    {
        if ($expr instanceof Expr\Variable) {
            if ($expr->name === 'this') {
                return $frame['thisType'];
            }
            if (is_string($expr->name)) {
                return $frame['varTypes'][$expr->name] ?? null;
            }
            return null;
        }
        if ($expr instanceof Expr\PropertyFetch
            && $expr->var instanceof Expr\Variable && $expr->var->name === 'this'
            && $expr->name instanceof Node\Identifier) {
            return $frame['propTypes'][$expr->name->toString()] ?? null;
        }
        if ($expr instanceof Expr\New_ && $expr->class instanceof Name) {
            return $expr->class->toString();
        }
        return null;
    }

    private function walkNodes(array $nodes, bool $chainInner): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                $this->walkNode($node, $chainInner);
            }
        }
    }

    private function walkChildren(Node $node): void
    {
        foreach ($node->getSubNodeNames() as $sub) {
            $v = $node->$sub;
            if ($v instanceof Node) {
                // A method call that is the receiver of another method call is
                // chain-inner: it records its token but not chain resources.
                $inner = $node instanceof Expr\MethodCall && $sub === 'var' && $v instanceof Expr\MethodCall;
                $this->walkNode($v, $inner);
            } elseif (is_array($v)) {
                $this->walkNodes($v, false);
            }
        }
    }

    private function walkNode(Node $node, bool $chainInner): void
    {
        // --- callable boundaries -------------------------------------------
        if ($node instanceof Stmt\ClassMethod) {
            $this->walkCallable($node, 'method');
            return;
        }
        if ($node instanceof Stmt\Function_) {
            $this->walkCallable($node, 'function');
            return;
        }
        if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            $this->walkCallable($node, 'closure');
            return;
        }
        if ($node instanceof Stmt\ClassLike) {
            $this->walkClass($node);
            return;
        }

        // --- events ---------------------------------------------------------
        if ($node instanceof Expr\StaticCall) {
            $this->handleStaticCall($node);
            $this->walkChildren($node);
            return;
        }
        if ($node instanceof Expr\MethodCall) {
            $this->handleMethodCall($node, $chainInner);
            $this->walkChildren($node);
            return;
        }
        if ($node instanceof Expr\FuncCall) {
            $this->handleFuncCall($node);
            $this->walkChildren($node);
            return;
        }
        if ($node instanceof Expr\New_) {
            if ($node->class instanceof Name) {
                $cls = $this->resolveSpecialName($node->class->toString());
                if ($cls !== null) {
                    $this->addModelResource($cls, 'model-new', $node->getStartLine());
                }
            }
            $this->walkChildren($node);
            return;
        }
        $this->walkChildren($node);
    }

    private function walkClass(Stmt\ClassLike $node): void
    {
        if ($node->name !== null) {
            // Named class: find its FQCN from the index by file + name match.
            $fqcn = null;
            foreach ($this->classes as $candidate => $info) {
                if ($info['file'] === $this->file
                    && (str_contains($candidate, '\\')
                        ? substr($candidate, strrpos($candidate, '\\') + 1)
                        : $candidate) === $node->name->toString()) {
                    $fqcn = $candidate;
                    break;
                }
            }
            $this->classCtx[] = [
                'fqcn' => $fqcn,
                'propTypes' => $fqcn !== null ? ($this->classes[$fqcn]['propTypes'] ?? []) : [],
            ];
        } else {
            $this->classCtx[] = ['fqcn' => null, 'propTypes' => [], 'anonLine' => $node->getStartLine()];
        }
        $this->walkNodes($node->stmts ?? [], false);
        array_pop($this->classCtx);
    }

    private function walkCallable(Node $node, string $kind): void
    {
        $line = $node->getStartLine();
        $enclosing = $this->frame();
        $ctx = $this->classCtx[count($this->classCtx) - 1] ?? null;

        if ($kind === 'method') {
            /** @var Stmt\ClassMethod $node */
            $method = $node->name->toString();
            if ($ctx !== null && $ctx['fqcn'] !== null) {
                $symbol = $ctx['fqcn'] . '::' . $method;
            } elseif ($ctx !== null && isset($ctx['anonLine'])) {
                $symbol = $enclosing['symbol'] . '::anon@' . $ctx['anonLine'] . '::' . $method;
            } else {
                $symbol = $enclosing['symbol'] . '::' . $method;
            }
            $frame = $this->newFrame($symbol, $symbol, $line);
            $frame['thisType'] = $ctx['fqcn'] ?? null;
            $frame['classFqcn'] = $ctx['fqcn'] ?? null;
            $frame['propTypes'] = $ctx['propTypes'] ?? [];
        } elseif ($kind === 'function') {
            /** @var Stmt\Function_ $node */
            $fq = $node->namespacedName ? $node->namespacedName->toString() : $node->name->toString();
            $frame = $this->newFrame($fq, $fq, $line);
        } else { // closure
            $symbol = $enclosing['symbol'] . '::closure@' . $line;
            // Several closures can start on one line; the first keeps the
            // plain ID, later ones get #2, #3, ... in source order.
            $seen = $this->closureIds[$this->file . ':' . $symbol] = ($this->closureIds[$this->file . ':' . $symbol] ?? 0) + 1;
            if ($seen > 1) {
                $symbol .= '#' . $seen;
            }
            $frame = $this->newFrame($symbol, $symbol, $line);
            $frame['thisType'] = $enclosing['thisType'];
            $frame['classFqcn'] = $enclosing['classFqcn'];
            $frame['propTypes'] = $enclosing['propTypes'];
        }

        // Parameter types -> local var types + model type-hint resources.
        foreach ($node->params as $param) {
            $tnames = type_class_names($param->type);
            if ($param->var instanceof Expr\Variable && is_string($param->var->name) && $tnames !== []) {
                $frame['varTypes'][$param->var->name] = $tnames[0];
            }
            foreach ($tnames as $t) {
                $this->pushFrameModelHint($frame, $t, $line);
            }
        }
        if ($kind !== 'closure' && isset($node->returnType)) {
            foreach (type_class_names($node->returnType) as $t) {
                $this->pushFrameModelHint($frame, $t, $line);
            }
        }

        $this->frames[] = $frame;
        $idx = count($this->frames) - 1;
        // Local assignments -> var types (flow-insensitive, this callable only).
        $body = $kind === 'closure' && $node instanceof Expr\ArrowFunction
            ? [$node->expr]
            : ($node->stmts ?? []);
        foreach ($body as $stmt) {
            if ($stmt instanceof Node) {
                $this->collectVarTypes($stmt, $this->frames[$idx]['varTypes']);
            }
        }
        $this->walkNodes(is_array($body) ? $body : [], false);
        $done = array_pop($this->frames);
        $this->emit($done);
    }

    /** Record a model type-hint resource into a frame that is not yet on the stack. */
    private function pushFrameModelHint(array &$frame, string $fqcn, int $line): void
    {
        $t = $this->modelTable($fqcn);
        if ($t === null) {
            return;
        }
        $resource = 'db:unknown:unknown:' . $t['table'];
        if (!isset($frame['resourceSet'][$resource])) {
            $frame['resourceSet'][$resource] = true;
            $frame['resources'][] = $resource;
        }
        $this->extractions[] = [
            'unit' => $frame['id'],
            'resource' => $resource,
            'via' => 'model-typehint',
            'file' => $this->file,
            'line' => $line,
            'model' => $fqcn,
            'table_source' => $t['source'],
        ];
    }

    // -- call handlers ---------------------------------------------------------

    /** Map a single-part root class name through Laravel's global alias table. */
    private function normalizeAlias(?string $class): ?string
    {
        if ($class !== null && !str_contains($class, '\\') && isset(self::GLOBAL_ALIASES[$class])) {
            return self::GLOBAL_ALIASES[$class];
        }
        return $class;
    }

    private function facadeBase(?string $fqcn): ?string
    {
        if ($fqcn !== null && str_starts_with($fqcn, self::FACADE_NS)) {
            return substr($fqcn, strlen(self::FACADE_NS));
        }
        return null;
    }

    private function handleStaticCall(Expr\StaticCall $node): void
    {
        $line = $node->getStartLine();
        $method = $node->name instanceof Node\Identifier ? $node->name->toString() : null;
        $class = null;
        if ($node->class instanceof Name) {
            $class = $this->normalizeAlias($this->resolveSpecialName($node->class->toString()));
        }
        if ($method === null) {
            $this->addOp('call:{dynamic-method}');
            return;
        }
        $this->addOp($class !== null ? "call:{$class}::{$method}" : "call:{$method}");
        if ($class === null) {
            return;
        }
        $facade = $this->facadeBase($class);
        if ($facade === 'DB') {
            $this->handleDbFacade($node, $method, $line);
        } elseif ($facade === 'Cache') {
            $this->handleCacheFacade($node, $method);
        } elseif ($facade === 'Http') {
            if (in_array($method, self::HTTP_VERBS, true)) {
                $this->handleHttpVerb($node);
            }
        } elseif ($facade === 'Storage') {
            $this->addResource('external:storage', 'storage');
        }
        if ($this->isModel($class)) {
            $this->addModelResource($class, 'model-static', $line);
        }
    }

    private function handleDbFacade(Expr\StaticCall $node, string $method, int $line): void
    {
        $first = $node->args[0]->value ?? null;
        if ($method === 'table') {
            $table = literal_string($first);
            if ($table !== null) {
                $this->addResource('db:unknown:unknown:' . $table, 'db-table', $line, ['table_source' => 'literal']);
            }
            return;
        }
        if (in_array($method, self::SQL_METHODS, true)) {
            $sql = literal_string($first);
            if ($sql !== null) {
                foreach (sql_tables($sql) as $table) {
                    $this->addResource('db:unknown:unknown:' . $table, 'db-sql', $line, ['table_source' => 'sql-literal']);
                }
            }
        }
    }

    private function handleCacheFacade(Node $call, string $method): void
    {
        if (!in_array($method, self::CACHE_KEY_METHODS, true)) {
            return;
        }
        $key = literal_key_prefix($call->args[0]->value ?? null);
        $this->addResource('cache:' . ($key ?? 'unknown'), 'cache');
    }

    private function handleHttpVerb(Node $call): void
    {
        $url = literal_string($call->args[0]->value ?? null);
        if ($url === null) {
            return;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            $this->addResource('external:' . $host, 'http');
        }
    }

    private function handleMethodCall(Expr\MethodCall $node, bool $chainInner): void
    {
        $line = $node->getStartLine();
        $frame = $this->frame();
        $method = $node->name instanceof Node\Identifier ? $node->name->toString() : null;
        if ($method === null) {
            $this->addOp('call:{dynamic-method}');
            return;
        }
        $receiver = $this->receiverClass($node->var, $frame);
        $this->addOp($receiver !== null ? "call:{$receiver}::{$method}" : "call:{$method}");

        if ($receiver !== null && $this->isModel($receiver)) {
            $this->addModelResource($receiver, 'model-instance', $line);
        }

        // Relation returns inside a model: $this->hasMany(X::class) etc.
        if ($node->var instanceof Expr\Variable && $node->var->name === 'this'
            && $frame['classFqcn'] !== null && $this->isModel($frame['classFqcn'])
            && in_array($method, self::RELATION_METHODS, true)) {
            $arg = $node->args[0]->value ?? null;
            $target = null;
            if ($arg instanceof Expr\ClassConstFetch && $arg->class instanceof Name) {
                $target = $arg->class->toString();
            } elseif ($arg instanceof Scalar\String_ && isset($this->classes[$arg->value])) {
                $target = $arg->value;
            }
            if ($target !== null) {
                $this->addModelResource($target, 'relation', $line);
            }
        }

        if (!$chainInner) {
            $this->handleChainRoot($node);
        }
    }

    /** Facade chains: Http::withToken(..)->post(url), DB::connection(..)->table('x'), Cache::store(..)->get(k). */
    private function handleChainRoot(Expr\MethodCall $node): void
    {
        $chain = [];
        $cur = $node;
        while ($cur instanceof Expr\MethodCall) {
            $chain[] = $cur;
            $cur = $cur->var;
        }
        if (!$cur instanceof Expr\StaticCall || !$cur->class instanceof Name) {
            return;
        }
        $class = $this->normalizeAlias($this->resolveSpecialName($cur->class->toString()));
        $facade = $this->facadeBase($class);
        if ($facade === null) {
            return;
        }
        if ($facade === 'Http') {
            foreach ($chain as $call) {
                if ($call->name instanceof Node\Identifier
                    && in_array($call->name->toString(), self::HTTP_VERBS, true)) {
                    $this->handleHttpVerb($call);
                    break;
                }
            }
        } elseif ($facade === 'DB') {
            foreach ($chain as $call) {
                if ($call->name instanceof Node\Identifier && $call->name->toString() === 'table') {
                    $table = literal_string($call->args[0]->value ?? null);
                    if ($table !== null) {
                        $this->addResource(
                            'db:unknown:unknown:' . $table,
                            'db-table',
                            $call->getStartLine(),
                            ['table_source' => 'literal']
                        );
                    }
                    break;
                }
            }
        } elseif ($facade === 'Cache') {
            foreach ($chain as $call) {
                if ($call->name instanceof Node\Identifier) {
                    $this->handleCacheFacade($call, $call->name->toString());
                }
            }
        } elseif ($facade === 'Storage') {
            $this->addResource('external:storage', 'storage');
        }
    }

    private function handleFuncCall(Expr\FuncCall $node): void
    {
        if (!$node->name instanceof Name) {
            return; // variable function / dynamic: no honest token
        }
        $original = $node->name->getAttribute('originalName');
        if ($original instanceof Name && count($original->getParts()) === 1) {
            // Unqualified name as written (PHP falls back to the global
            // function); matches the call-graph importer's convention.
            $this->addOp('call:' . $original->toString());
            return;
        }
        $this->addOp('call:' . $node->name->toString());
    }
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

function main(array $argv): int
{
    $root = null;
    $snapshot = 'php-snapshot';
    $output = null;
    $reportPath = null;
    $exclude = [];
    $args = array_slice($argv, 1);
    for ($i = 0; $i < count($args); $i++) {
        $a = $args[$i];
        if ($a === '--snapshot') {
            $snapshot = $args[++$i];
        } elseif ($a === '--output') {
            $output = $args[++$i];
        } elseif ($a === '--report') {
            $reportPath = $args[++$i];
        } elseif ($a === '--exclude') {
            $exclude[] = $args[++$i];
        } elseif (!str_starts_with($a, '--')) {
            $root = $a;
        }
    }
    if ($root === null || $output === null) {
        fwrite(STDERR, "usage: collect_resources.php <root> --snapshot <label> --output <file> [--report <file>] [--exclude <dir name>]...\n");
        return 2;
    }
    $rootReal = realpath($root);
    if ($rootReal === false) {
        fwrite(STDERR, "root not found: {$root}\n");
        return 2;
    }

    $skipDirs = array_merge(['vendor', 'tests', 'node_modules', '.git'], $exclude);
    $files = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($rootReal, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $entry) {
        if (!$entry->isFile() || strtolower($entry->getExtension()) !== 'php') {
            continue;
        }
        $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($rootReal) + 1));
        $parts = explode('/', $rel);
        if (array_intersect($parts, $skipDirs) !== []) {
            continue;
        }
        $files[] = [$entry->getPathname(), $rel];
    }
    usort($files, fn($a, $b) => strcmp($a[1], $b[1]));

    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    $collector = new Collector();

    // Parse everything first: the class index must be global before extraction.
    $asts = [];
    foreach ($files as [$path, $rel]) {
        $collector->filesWalked++;
        try {
            $code = file_get_contents($path);
            $ast = $parser->parse($code);
        } catch (Throwable $e) {
            $collector->parseErrors[] = ['file' => $rel, 'error' => $e->getMessage()];
            continue;
        }
        if ($ast === null) {
            $collector->parseErrors[] = ['file' => $rel, 'error' => 'parser returned null'];
            continue;
        }
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver(null, ['preserveOriginalNames' => true]));
        $ast = $traverser->traverse($ast);
        $asts[$rel] = $ast;
    }
    // Index pass: the class index must be global before extraction starts.
    foreach ($asts as $rel => $ast) {
        $collector->indexFileWithFile($ast, $rel);
    }
    foreach ($asts as $rel => $ast) {
        $collector->extractFile($ast, $rel);
    }

    $units = $collector->units;
    usort($units, fn($a, $b) => strcmp($a['id'], $b['id']));
    $evidence = [
        'schema_version' => 1,
        'snapshot' => $snapshot,
        'units' => $units,
    ];
    file_put_contents($output, json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

    // Statistics + verification data.
    $tokenCounts = [];
    $resourceKinds = [];
    $withResources = 0;
    $withOps = 0;
    foreach ($units as $u) {
        if ($u['resources'] !== []) {
            $withResources++;
        }
        if ($u['operations'] !== []) {
            $withOps++;
        }
        foreach ($u['operations'] as $tok) {
            $tokenCounts[$tok] = ($tokenCounts[$tok] ?? 0) + 1;
        }
        foreach ($u['resources'] as $r) {
            $kind = strstr($r, ':', true) ?: $r;
            $resourceKinds[$kind] = ($resourceKinds[$kind] ?? 0) + 1;
        }
    }
    arsort($tokenCounts);
    $modelTables = [];
    foreach ($collector->classes as $fqcn => $info) {
        $t = $collector->modelTable($fqcn);
        if ($t !== null) {
            $modelTables[] = [
                'model' => $fqcn,
                'table' => $t['table'],
                'source' => $t['source'],
                'file' => $info['file'],
            ];
        }
    }
    usort($modelTables, fn($a, $b) => strcmp($a['model'], $b['model']));
    $report = [
        'snapshot' => $snapshot,
        'files_walked' => $collector->filesWalked,
        'files_parsed' => count($asts),
        'parse_errors' => $collector->parseErrors,
        'classes_indexed' => count($collector->classes),
        'units' => count($units),
        'units_with_resources' => $withResources,
        'units_with_operations' => $withOps,
        'operation_token_total' => array_sum($tokenCounts),
        'operation_token_distinct' => count($tokenCounts),
        'top_operation_tokens' => array_slice($tokenCounts, 0, 20, true),
        'resource_kinds' => $resourceKinds,
        'model_tables' => $modelTables,
        'db_extractions' => $collector->extractions,
    ];
    if ($reportPath !== null) {
        file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }
    printf(
        "files=%d parsed=%d units=%d with_resources=%d with_operations=%d parse_errors=%d models=%d\n",
        $report['files_walked'],
        $report['files_parsed'],
        $report['units'],
        $withResources,
        $withOps,
        count($collector->parseErrors),
        count($modelTables)
    );
    return 0;
}

exit(main($argv));
