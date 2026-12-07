#!/usr/bin/env python3
"""Merge call-graph importer evidence with resource-collector evidence.

Two PHP evidence sources describe the same codebase from different angles:

  * importer evidence (import_callgraph.py, from ineersa/call-graph /
    PHPStan): one unit per observed *caller*, `operations` only, no
    `resources` key (unobserved). Blind spots, verified in part 1:
    closures are merged into the file's `{global}` unit, constructors
    produce no edges (callables that only get constructed may be
    absent), anonymous classes are invisible.
  * collector evidence (collect_resources.php, nikic/php-parser): one
    unit per declared callable (methods, functions, closures as their
    own units, anonymous-class methods), with `operations` (lexical
    call tokens) and `resources` (possibly empty = observed zero).

Merge rules (unit identity is the unit `id` string in both sources):

  1. The merged unit set is the union of both sources' units.
  2. Unit present in BOTH: `operations` and `line` come from the
     COLLECTOR (it sees the full callable body in lexical order and
     knows the declaration line; the importer only sees call sites of
     callers and orders by call-site line). `resources` come from the
     collector (the importer never observes resources). The choice is
     recorded in the merge report (`both`, with per-unit detail under
     `operation_source`). Consequence for `{global}` units: the
     importer's closure calls attributed to `{global}` are superseded
     by the collector's separate closure units — the calls are kept,
     at finer granularity.
  3. Unit only in the IMPORTER: kept as-is (importer operations; no
     `resources` key — still unobserved, not zero).
  4. Unit only in the COLLECTOR: kept as-is (this is where closures,
     constructors' containing classes' methods, and anonymous-class
     methods enter the evidence).
  5. `file` must agree when a unit is in both; a disagreement is a hard
     error (the two sources disagree about identity, not about facts).
  6. `snapshot` of the output is the collector's unless --snapshot is
     given; both inputs must carry schema_version 1.

Usage:
  merge_evidence.py [--importer evidence-importer.json] \
      --collector evidence-collector.json --output merged.json \
      [--snapshot label] [--report merge-report.json]

--importer may be omitted; the output is then the collector evidence
re-emitted in canonical (id-sorted) form, and the report says so.
"""

import argparse
import json
import sys
from pathlib import Path


def load(path):
    data = json.loads(Path(path).read_text(encoding="utf-8"))
    if data.get("schema_version") != 1 or not isinstance(data.get("units"), list):
        raise ValueError(f"{path}: not schema_version 1 evidence")
    units = {}
    for u in data["units"]:
        if u["id"] in units:
            raise ValueError(f"{path}: duplicate unit id {u['id']}")
        units[u["id"]] = u
    return data, units


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--importer", type=Path, default=None,
                    help="importer evidence JSON (optional)")
    ap.add_argument("--collector", type=Path, required=True,
                    help="collector evidence JSON")
    ap.add_argument("--output", type=Path, required=True, help="merged evidence output")
    ap.add_argument("--snapshot", default=None, help="snapshot label override")
    ap.add_argument("--report", type=Path, default=None, help="merge report JSON output")
    args = ap.parse_args(argv)

    collector_data, collector = load(args.collector)
    importer = {}
    if args.importer is not None:
        _, importer = load(args.importer)

    merged = {}
    detail = {"both": [], "importer_only": [], "collector_only": []}
    for uid in sorted(set(importer) | set(collector)):
        if uid in importer and uid in collector:
            imp, col = importer[uid], collector[uid]
            if imp["file"] != col["file"]:
                print(f"file disagreement for {uid}: importer={imp['file']} "
                      f"collector={col['file']}", file=sys.stderr)
                return 1
            merged[uid] = col  # rule 2: collector wins operations/line/resources
            detail["both"].append({
                "id": uid,
                "operation_source": "collector",
                "importer_operations": len(imp.get("operations", [])),
                "collector_operations": len(col.get("operations", [])),
                "operations_identical": imp.get("operations") == col.get("operations"),
            })
        elif uid in importer:
            merged[uid] = importer[uid]
            detail["importer_only"].append(uid)
        else:
            merged[uid] = collector[uid]
            detail["collector_only"].append(uid)

    snapshot = args.snapshot or collector_data.get("snapshot", "merged")
    out = {
        "schema_version": 1,
        "snapshot": snapshot,
        "units": [merged[uid] for uid in sorted(merged)],
    }
    args.output.write_text(json.dumps(out, indent=2, ensure_ascii=False) + "\n",
                           encoding="utf-8")

    report = {
        "snapshot": snapshot,
        "importer_units": len(importer),
        "collector_units": len(collector),
        "merged_units": len(merged),
        "both": len(detail["both"]),
        "importer_only": len(detail["importer_only"]),
        "collector_only": len(detail["collector_only"]),
        "detail": detail,
    }
    if args.report is not None:
        args.report.write_text(json.dumps(report, indent=2, ensure_ascii=False) + "\n",
                               encoding="utf-8")
    print(f"importer={len(importer)} collector={len(collector)} merged={len(merged)} "
          f"both={len(detail['both'])} importer_only={len(detail['importer_only'])} "
          f"collector_only={len(detail['collector_only'])}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
