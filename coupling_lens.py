"""P0: offline ranking of normalized evidence. No repository or network access."""
import argparse
import itertools
import json
import math
from collections import Counter, defaultdict
from pathlib import Path


def lcs(a, b):
    # P0 bounds memory; skip instead of silently truncating.
    if len(a) > 500 or len(b) > 500:
        return None
    d = [[0] * (len(b) + 1) for _ in range(len(a) + 1)]
    for i, x in enumerate(a, 1):
        for j, y in enumerate(b, 1):
            d[i][j] = d[i-1][j-1]+1 if x == y else max(d[i-1][j], d[i][j-1])
    i, j, result = len(a), len(b), []
    while i and j:
        if a[i-1] == b[j-1]:
            result.append(a[i-1]); i -= 1; j -= 1
        elif d[i-1][j] >= d[i][j-1]:
            i -= 1
        else:
            j -= 1
    return result[::-1]


def analyze(data, options=None):
    options = options or {}
    if data.get('schema_version') != 1 or not isinstance(data.get('snapshot'), str):
        raise ValueError('unsupported schema or missing snapshot')
    units = {}
    for unit in data['units']:
        uid = unit['id']
        if not isinstance(uid, str) or not uid or uid in units:
            raise ValueError('invalid or duplicate unit ID')
        p = unit['file']
        if not isinstance(p, str) or not p or Path(p).is_absolute() or '\\' in p or ':' in p or '..' in Path(p).parts:
            raise ValueError('file must be a relative POSIX path')
        if type(unit['line']) is not int or unit['line'] < 1:
            raise ValueError('invalid line')
        for field in ('resources', 'operations'):
            if field in unit and (not isinstance(unit[field], list) or any(not isinstance(x, str) or not x for x in unit[field])):
                raise ValueError(f'invalid {field}')
        if 'operations' in unit and unit.get('sequence_kind') not in ('static-lexical', 'runtime'):
            raise ValueError('missing or unknown sequence kind')
        units[uid] = unit
    df = Counter(t for u in units.values() for t in set(u.get('resources', [])))
    n = sum('resources' in u for u in units.values())
    weight = {t: 1 + math.log((n+1)/(f+1)) for t, f in df.items()}
    # P1 evidence-quality options (Design Doc 6.1): generic call tokens with very
    # high document frequency measure framework ceremony, not shared behavior.
    # Only call: tokens are filtered; resource-bearing tokens (rpc:/read:/write:/
    # delete:) are never dropped. Defaults keep P0 behavior unchanged.
    token_filter = None
    dropped = set()
    df_cap_frac = options.get('df_cap_frac')
    if df_cap_frac is not None:
        op_units = [u for u in units.values() if u.get('operations')]
        odf = Counter(t for u in op_units for t in set(u['operations']))
        cap = max(options.get('df_cap_min', 50), df_cap_frac * len(op_units))
        stoplist = set(options.get('stoplist') or ())
        dropped = {t for t, f in odf.items() if t.startswith('call:') and f > cap} | stoplist
        token_filter = lambda seq: [t for t in seq if t not in dropped]
    changes = {}
    seen_change_pairs = set()
    for c in data.get('cochanges', []):
        both, ca, cb = c['both'], c['count_a'], c['count_b']
        if any(type(x) is not int or x < 0 for x in (both, ca, cb)) or both > min(ca, cb) or c['a'] == c['b']:
            raise ValueError('invalid co-change counts')
        key = tuple(sorted((c['a'], c['b'])))
        if key in seen_change_pairs:
            raise ValueError('duplicate co-change pair')
        seen_change_pairs.add(key)
        if both >= 3:
            changes[key] = both/(ca+cb-both)
    # Scalable pair generation: stream pairs bucket by bucket from the
    # inverted index instead of materializing the pair set. Each pair is
    # processed exactly once, in the bucket of the smallest eligible key
    # it shares. Operation tokens
    # dropped by the active df-cap/stoplist filter never enter the index,
    # so they generate no pairs: a pair sharing only dropped tokens cannot
    # become a candidate under the filter, and a pair sharing other keys
    # still surfaces via those buckets.
    max_bucket = options.get('max_bucket', 5000)
    eff_keys = {}
    index = defaultdict(set)
    for uid, u in units.items():
        keys = set()
        for t in set(u.get('resources', [])):
            keys.add(('resources', t))
        for t in set(u.get('operations', [])):
            if t not in dropped:
                keys.add(('operations', t))
        eff_keys[uid] = keys
        for k in keys:
            index[k].add(uid)
    oversized_keys = {key for key, ids in index.items() if len(ids) > max_bucket}
    if oversized_keys:
        # A skipped key must not own a pair that also shares an eligible key.
        # Keep all scoring inputs unchanged; this only affects pair generation.
        for keys in eff_keys.values():
            keys.difference_update(oversized_keys)
    skipped_buckets = []
    candidates, skipped, pruned, pairs_considered = [], 0, 0, 0
    for key in sorted(index):
        ids = index[key]
        if key in oversized_keys:
            skipped_buckets.append({'field': key[0], 'token': key[1], 'units': len(ids)})
            continue
        for aid, bid in itertools.combinations(sorted(ids), 2):
            if min(eff_keys[aid] & eff_keys[bid]) != key:
                continue
            pairs_considered += 1
            a, b = units[aid], units[bid]
            ar, br = set(a.get('resources', [])), set(b.get('resources', []))
            shared = sorted(ar & br)
            r = None
            if 'resources' in a and 'resources' in b and ar | br:
                r = sum(weight[t] for t in shared)/sum(weight[t] for t in sorted(ar | br))
            common, behavior = [], None
            a_ops, b_ops = a.get('operations'), b.get('operations')
            if token_filter is not None:
                if a_ops: a_ops = token_filter(a_ops)
                if b_ops: b_ops = token_filter(b_ops)
            if a_ops and b_ops and a['sequence_kind'] == b['sequence_kind']:
                # Exact LCS pruning: |LCS| <= multiset-intersection size, so
                # behavior <= ub. If ub < .75 and the pair cannot qualify on
                # resources alone, it can never become a candidate and its
                # exact behavior is never reported; skip the LCS entirely.
                inter = sum((Counter(a_ops) & Counter(b_ops)).values())
                ub = 2*inter/(len(a_ops)+len(b_ops))
                if ub >= .75 or (r is not None and r >= .30 and len(shared) >= 2):
                    seq = lcs(a_ops, b_ops)
                    if seq is None:
                        skipped += 1
                    else:
                        common = seq
                        behavior = 2*len(seq)/(len(a_ops)+len(b_ops))
                else:
                    pruned += 1
            e = changes.get(tuple(sorted((a['file'], b['file'])))) if a['file'] != b['file'] else None
            similar = behavior is not None and behavior >= .75 and len(common) >= 3
            resource = r is not None and r >= .30
            extract_ok = similar and resource
            if extract_ok and options.get('gate_extract'):
                # P1 gate: an extract-use-case claim needs distinct entry points and
                # a concrete anchor (shared resource or a shared write/rpc operation).
                anchored = bool(shared) or any(t.split(':', 1)[0] in ('write', 'delete', 'rpc') for t in common)
                if a['file'] == b['file'] or not anchored:
                    extract_ok = False
            if extract_ok:
                pattern = 'extract-use-case-candidate'
            elif similar:
                pattern = 'similar-operation-sequence'
            elif resource and len(shared) >= 2:
                pattern = 'shared-resource-review'
            else:
                continue
            signals = {'resource': r, 'behavior': behavior, 'cochange_file_level': e}
            weights = {'resource': .35, 'behavior': .50, 'cochange_file_level': .15}
            available = [k for k,v in signals.items() if v is not None]
            score = sum(weights[k]*signals[k] for k in available)/sum(weights[k] for k in available)
            if options.get('demote_local'):
                # P1 demotion (Design Doc 6.1): same-file pairs and direct delegation
                # (one side calls the other by name) are usually normal structure.
                a_name = aid.rsplit(':', 1)[-1].split('~')[0]
                b_name = bid.rsplit(':', 1)[-1].split('~')[0]
                delegates = f'call:{a_name}' in (b.get('operations') or []) or f'call:{b_name}' in (a.get('operations') or [])
                if a['file'] == b['file'] or delegates:
                    score *= 0.7
            candidates.append({'a': {k:a[k] for k in ('id','file','line')}, 'b': {k:b[k] for k in ('id','file','line')}, 'pattern': pattern, 'score': round(score, 6), 'signals': {k: round(v, 6) if v is not None else None for k,v in signals.items()}, 'evidence_coverage': available, 'shared_resources': shared, 'common_operations': common, 'sequence_kind': a.get('sequence_kind') if behavior is not None else None, 'hypothesis': 'Potential shared responsibility; not proven semantic equivalence.', 'review': 'Check intentional differences in business rules, permissions, errors and transaction boundaries before extraction.'})
    candidates.sort(key=lambda x: (-x['score'], x['a']['id'], x['b']['id']))
    skipped_buckets.sort(key=lambda s: (-s['units'], s['field'], s['token']))
    return {'schema_version':1,'snapshot':data['snapshot'],'analyzed_units':len(units),'candidate_pairs_considered':pairs_considered,'pairs_pruned_upper_bound':pruned,'pair_generation_skipped_buckets':skipped_buckets[:20],'pair_generation_skipped_bucket_count':len(skipped_buckets),'sequence_comparisons_skipped_length':skipped,'options':{k: (sorted(v) if isinstance(v, (set, frozenset)) else v) for k, v in options.items()},'candidates':candidates,'limitations':['P0 normalized input only; no automatic collection.', 'Static lexical order is not runtime order.', 'Missing signals are unknown; scores do not establish design defects.', 'No delegation, control-flow or transitive-call analysis.']}


def markdown(report):
    lines = ['# Coupling Lens — P0 report', '', f"Snapshot: `{report['snapshot']}`", f"Units: {report['analyzed_units']}; pairs: {report['candidate_pairs_considered']}; skipped long sequences: {report['sequence_comparisons_skipped_length']}; skipped buckets: {report['pair_generation_skipped_bucket_count']}", '']
    for i,c in enumerate(report['candidates'],1):
        lines.extend([f"## {i}. {c['pattern']} ({c['score']:.3f})", '', f"- A: `{c['a']['id']}` — `{c['a']['file']}:{c['a']['line']}`", f"- B: `{c['b']['id']}` — `{c['b']['file']}:{c['b']['line']}`", f"- Signals: `{json.dumps(c['signals'], ensure_ascii=False)}`", f"- Shared resources: `{', '.join(c['shared_resources'])}`", f"- Common operations ({c['sequence_kind']}): `{' → '.join(c['common_operations'])}`", f"- Hypothesis: {c['hypothesis']}", f"- Review: {c['review']}", ''])
    return '\n'.join(lines+['## Limitations','']+['- '+x for x in report['limitations']])+'\n'


def main():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('input', type=Path); p.add_argument('--output',type=Path); p.add_argument('--markdown',type=Path)
    p.add_argument('--df-cap-frac', type=float, default=None, help='drop call: tokens appearing in more than this fraction of operation-bearing units')
    p.add_argument('--df-cap-min', type=int, default=50)
    p.add_argument('--stoplist', type=Path, default=None, help='file with one extra operation token to drop per line')
    p.add_argument('--gate-extract', action='store_true')
    p.add_argument('--demote-local', action='store_true')
    p.add_argument('--max-bucket', type=int, default=None, help='skip pair generation for tokens shared by more than this many units (default 5000)')
    args=p.parse_args()
    if any(x and x.resolve()==args.input.resolve() for x in (args.output,args.markdown)) or (args.output and args.markdown and args.output.resolve()==args.markdown.resolve()):
        p.error('input and output paths must differ')
    options={}
    if args.df_cap_frac is not None: options['df_cap_frac']=args.df_cap_frac; options['df_cap_min']=args.df_cap_min
    if args.stoplist: options['stoplist']={ln.strip() for ln in args.stoplist.read_text(encoding='utf-8').splitlines() if ln.strip()}
    if args.gate_extract: options['gate_extract']=True
    if args.demote_local: options['demote_local']=True
    if args.max_bucket is not None: options['max_bucket']=args.max_bucket
    result=analyze(json.loads(args.input.read_text(encoding='utf-8')), options)
    body=json.dumps(result,indent=2,ensure_ascii=False)+'\n'
    if args.output: args.output.write_text(body,encoding='utf-8')
    else: print(body,end='')
    if args.markdown: args.markdown.write_text(markdown(result),encoding='utf-8')

if __name__ == '__main__':
    main()
