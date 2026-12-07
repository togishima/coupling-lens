#!/usr/bin/env python3
"""Import ineersa/call-graph JSON output into coupling-lens evidence.

Reads the `edges` array of a callgraph.json produced by the PHPStan
call-graph extension (format: see CALLGRAPH-FORMAT.md) and emits:

  * evidence JSON in the coupling-lens P0 input contract (design doc 5.3):
    one unit per observed caller, `operations` = call tokens ordered by
    call-site line, `sequence_kind` = "static-lexical". `resources` is
    omitted (unobserved) -- a separate resource collector adds it later.
  * an extended JSON with one record per edge, including the per-call
    resolution status reported by the tool.

Unit identity (design doc 5.1): `php:<repo-relative path>:<qualified symbol>`
where the symbol is `Class::method`, or `{global}` for file-scope code
(the tool attributes closure bodies to the file's global scope, so closures
cannot be distinguished -- this importer does not invent identities the
source data does not contain).

A unit's `line` is its first observed call-site line: the source format
carries no declaration locations.

Python standard library only. No fixture- or project-specific names.
"""

import argparse
import json
import os
import sys
from pathlib import Path


def call_token(edge):
    """One operation token for an edge."""
    if edge.get("unresolved") and edge.get("calleeMember") == "{dynamic-method}":
        # The tool's marker for a call whose target is runtime data.
        return "call:{dynamic-method}"
    if edge.get("calleeKind") == "function":
        return f"call:{edge['calleeMember']}"
    return f"call:{edge['calleeClass']}::{edge['calleeMember']}"


def caller_symbol(edge):
    cls = edge.get("callerClass") or ""
    member = edge.get("callerMember") or ""
    if not cls and member == "{global}":
        return "{global}"
    if cls:
        return f"{cls}::{member}"
    return member


def relativize(file, root):
    p = os.path.relpath(file, root)
    return Path(p).as_posix()


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("input", type=Path, help="callgraph.json from ineersa/call-graph")
    ap.add_argument("--root", default=None,
                    help="directory that edge file paths are made relative to "
                         "(default: longest common directory of all edge files)")
    ap.add_argument("--snapshot", default="php-callgraph",
                    help="snapshot label recorded in the output")
    ap.add_argument("--output", type=Path, required=True, help="evidence JSON output path")
    ap.add_argument("--extended-output", type=Path, default=None,
                    help="extended JSON (per-edge resolution) output path")
    args = ap.parse_args(argv)

    raw = json.loads(args.input.read_text(encoding="utf-8"))
    edges = raw.get("edges")
    if not isinstance(edges, list):
        print("input has no 'edges' array; is this call-graph output?", file=sys.stderr)
        return 1

    if args.root:
        root = args.root
    elif edges:
        root = os.path.commonpath([e["file"] for e in edges])
    else:
        root = "."

    # Group edges by caller unit, preserving raw order for same-line ties.
    units = {}
    ext_edges = []
    for idx, e in enumerate(edges):
        rel = relativize(e["file"], root)
        symbol = caller_symbol(e)
        uid = f"php:{rel}:{symbol}"
        unit = units.setdefault(uid, {"id": uid, "file": rel, "calls": []})
        unit["calls"].append((e["line"], idx, call_token(e)))
        ext_edges.append({
            "caller": uid,
            "callee": {
                "class": e.get("calleeClass", ""),
                "member": e.get("calleeMember", ""),
                "kind": e.get("calleeKind", ""),
            },
            "callType": e.get("callType", ""),
            "file": rel,
            "line": e["line"],
            "resolution": "unresolved" if e.get("unresolved") else "resolved",
        })

    out_units = []
    for uid in sorted(units):
        unit = units[uid]
        calls = sorted(unit["calls"], key=lambda c: (c[0], c[1]))
        out_units.append({
            "id": uid,
            "file": unit["file"],
            "line": calls[0][0],
            "operations": [tok for _, _, tok in calls],
            "sequence_kind": "static-lexical",
        })

    evidence = {
        "schema_version": 1,
        "snapshot": args.snapshot,
        "units": out_units,
    }
    args.output.write_text(json.dumps(evidence, indent=2, ensure_ascii=False) + "\n",
                           encoding="utf-8")

    if args.extended_output:
        resolved = sum(1 for e in ext_edges if e["resolution"] == "resolved")
        extended = {
            "schema_version": 1,
            "snapshot": args.snapshot,
            "collector": "ineersa/call-graph",
            "edges": ext_edges,
            "summary": {
                "edges": len(ext_edges),
                "resolved": resolved,
                "unresolved": len(ext_edges) - resolved,
                "units": len(out_units),
            },
        }
        args.extended_output.write_text(
            json.dumps(extended, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")

    print(f"units={len(out_units)} edges={len(ext_edges)} "
          f"unresolved={sum(1 for e in ext_edges if e['resolution'] == 'unresolved')}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
