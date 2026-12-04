# Phase 20 extension — category-based classification

This branch builds on e7ea210 (the three parser policies). No model,
socket, ranking, deployed extension, config flag, or cron change.

MediaWiki 1.43 categorylinks uses cl_from/cl_to. The category names are
Débats (fr), Debates (en), and Arguments (both). For each existing
retrieval batch, first perform the ordinary public current revision
reads and candidate identity checks. Then fetch both memberships for
unseen verified page/revision keys using one bounded primary SQL query
(categorylinks joined with page; at most 100 records). Cache membership
and classifications only within the request. The grouped retrieval
refactor applies equally to all five modes; it preserves original
source ranks, candidate limits, permission checks, revision visibility,
content type and rejection of redirects. No per-page category query.

Policies:
- reference: original parser, no classification memoization.
- fast: accelerated parser, no classification memoization.
- fast-memo: accelerated parser and request-local memoization.
- category: unique type membership is accepted for classification;
  missing or both are not admitted. On lookup failure or observed
  revision mismatch, fall back to the fast parser.
- category-fallback: unique membership is accepted; missing, both,
  lookup failure and observed revision mismatch use the fast parser.

The last two are CLI-only experiments, NOT authorization mechanisms.
A unique category can be stale or manually assigned, even when
page_latest matches the read revision. Neither policy can detect a
wrong unique category without independent evidence. All modes still
load current public wikitext and reject redirects. Do not remove content
reads or use this shortcut in production merely because the benchmark
returns the same top five results.

Run the differential parser and grouped search standalone tests first.
BenchmarkSearchClassification.php compares all five modes on 40 fixed
queries per wiki, 400 searches in total plus two preflights, in balanced
10-order rotations with 250 ms spacing. Each variant is independently
paired with reference; category disagreements do not invalidate parser
comparisons. Compare complete result arrays and statuses, candidate
verification counters and source call counts (excluding category-specific
and classification-specific counters/stages). Report discrepancies
instead of masking them. A failed/unprepared/stale category lookup makes
that capture degraded, even if the fallback works. Include SQL time
plus classification time when comparing the cost of the new method.
The reference shares the new batching structure, so its absolute
latency is not necessarily identical to phase 19 or the prior phase 20.

AuditSearchCategories.php independently enumerates mainspace pages
with page_is_redirect=0, by increasing page_id up to the initial
maximum. In batches of 100, check anonymous permission, current visible
wikitext, matching page ID and revision, then compare the original
parser with SQL categories. This includes pages missing both
categories, not only pages already in either category. Report the
confusion matrix (template type vs SQL membership), agreements, wrong
single categories, missing type categories, both categories, skipped
or changed pages, and up to 5,000 public examples. The read-only audit
pauses 100 ms per batch, caps enumeration at 100,000 pages and never
edits wiki pages. It is not a transactional snapshot; link updates,
edits and moves can occur during the scan. A read failure, hidden
revision or non-wikitext is excluded; excluded pages do not count as
agreements. Review incomplete or changed counts, and repeat if needed.

Decision: require equivalent parser outputs before selecting a parser
optimization. A category policy must have no unexpected result or
verification differences, and the full audit must show no wrong
single category, with missing/ambiguous memberships explicitly
understood. Even perfect observed agreement cannot establish future
category freshness; assess the consistency requirement before enabling.
If category lookup is not clearly faster than fast-memo, retain the
parser. Report the full cost and paired latency; do not compare only
the category classification shortcut while excluding its SQL cost.
