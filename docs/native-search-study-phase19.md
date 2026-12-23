# Phase 19 — PHP search latency attribution

The live E5 service now uses an 80 ms bounded admission wait. Keep it
unchanged. This phase profiles the existing grouped V2 arguments and
reference hybrid debates path in a private CLI checkout, with the frozen
phase 15 corpus (40 cases per wiki).

The optional request-local collector records elapsed time and call counts
without changing candidate admission, ranking, permission checks, current
revision reads, content verification, lexical fallback or socket deadlines.
The report includes the ordinary result lists to permit result comparison.
No production query logging, persistent cache or web option is added.

Use BenchmarkSearchProfile.php with the active socket and a new private
output file. One measured search per case, plus one preflight per wiki,
with 250 ms spacing. Degraded captures are excluded from aggregates and
three consecutive degraded captures stop the run; an incomplete report
returns failure.

The nonoverlapping breakdown sums per-query elapsed times for CirrusSearch
text retrieval, completion, page reads (including permission/revision/
content), classification, semantic socket, semantic eligibility, ranking,
and the residual other time. Shares use sums over healthy cases, not ratios
of medians. Detailed stage timers include nested operations: never add
page.permission, page.revision and page.content to page.read, or add
lexical.* and semantic.verify_* to the breakdown. They describe PHP
wall-clock intervals, not isolated SQL query counts or CPU time. Counts of
semantic candidate rows can include the same page in multiple representations.

This is attribution, not an optimization or a cold HTTP benchmark. MediaWiki
CLI bootstrap is outside the measurement, caches may warm between cases,
and instrumentation has small overhead. Select an optimization only after
reviewing these measurements; then verify exact output and status equality,
security boundaries and real paired latency before deployment.
