# Scaling fix — streaming pair generation (2026-12-07)

## Problem

`analyze()` materialized every shared-token pair in a set and refused to run
(`ValueError`) when a token bucket exceeded 500 units or total pairs exceeded
100,000. A full BookStack run (3,201 units, 223,309 shared-token pairs) was
refused; only a resource-bearing subset could be analyzed.

## Change (scoring semantics unchanged)

1. **Streaming pair generation with representative-token dedupe.** The pair set
   is never materialized. Buckets of the inverted index are visited in sorted
   key order and pairs are scored inline. Each unit's *effective key set*
   (resource keys + operation keys, excluding filter-dropped operation
   tokens) is precomputed; a pair is processed exactly once, in the bucket
   equal to `min(shared effective keys)`, and counted in
   `candidate_pairs_considered` at that moment.
2. **Dropped-token buckets generate no pairs.** Operation tokens dropped by
   the df-cap/stoplist filter never enter the index. A pair sharing only
   dropped tokens cannot become a candidate under the filter (its filtered
   sequences share nothing and it shares no resource), and a pair sharing
   other keys still surfaces via those buckets — candidate output is
   identical to the old behavior under the same options.
3. **Exact LCS pruning.** Before `lcs()`, an upper bound on behavior is
   computed from the multiset intersection of the filtered sequences
   (`ub = 2*|intersection| / (len_a + len_b)`; `|LCS| <= |intersection|`, so
   `behavior <= ub`). The LCS runs only when `ub >= 0.75` or the pair can
   qualify as `shared-resource-review` (R >= 0.30 and >= 2 shared resources).
   Pruned pairs can never be candidates and their exact behavior is never
   reported, so results stay exact. Pruned pairs are counted in the new
   output field `pairs_pruned_upper_bound`. The >500-length LCS skip is
   untouched.
4. **`--max-bucket` / `max_bucket` option (default 5000)** replaces both
   `ValueError` refusals. Oversized buckets are skipped for pair generation
   and reported in `pair_generation_skipped_buckets` (largest 20, as
   `{field, token, units}`) plus `pair_generation_skipped_bucket_count`.

Memory is now bounded by the index + candidate list, not by the pair count.

## Regression gates (all pass, 2026-12-07)

- **Unit tests:** 11/11 OK. No test asserted the old refusal errors, so no
  test changes were needed.
- **Fixture (default options):** top pair `MCP discovery | REST discovery`,
  score 1.0, pattern `extract-use-case-candidate` — unchanged.
- **CuraQ iteration-2 reproduction** (`p1a/evidence.json`, df-cap 0.1/50 +
  gate-extract + demote-local): candidate list **identical** to
  `p1a/report2.json` — 217 candidates, same ids/patterns/scores/signals in
  the same order; known pair at rank 34 with score 0.831933.
  `candidate_pairs_considered` is 33,421 (was 60,166) because pairs sharing
  only filter-dropped tokens are no longer generated; 32,404 pairs were
  pruned by the LCS upper bound. Candidate output is unaffected.
- **BookStack full run** (`p1b/evidence-bookstack.json`, same P1 options,
  default max-bucket): **completes** — 223,309 pairs considered, 211,441
  pruned, 0 skipped buckets, 927 candidates (442 similar-operation-sequence,
  438 shared-resource-review, 47 extract-use-case-candidate), wall time
  2.4 s, peak RSS ~21 MB.
