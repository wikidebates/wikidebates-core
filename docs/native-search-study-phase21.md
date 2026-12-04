# Phase 21 — select fast-memo and measure relaxed-source value

Phase 20 compared five classification policies. The 80 fast-memo
captures had identical results and verification counts to reference.
Mean grouped latency was 91.009 ms (FR) and 82.274 ms (EN), versus
121.457 and 118.459 ms. The SQL category shortcuts were slower than
fast-memo on average and disagreed on verification counts in one
case. The audit found two wrong unique categories relative to the
reference parser. Do not replace current content verification with
category membership.

This branch starts at e7ea210 (the parser-only experiment) rather
than retaining the category classes, tests or extra SQL lookups.
Select fast-memo as the GroupedSearch default; preserve explicit
reference/fast modes for differential tests. The earlier parser-only
retrieval order is retained, whereas the category comparison used
a shared batching refactor. The default does not change TemplateSyntax
for other callers or GroupedCompletion.

In the 80 fast-memo captures, there were 160 ordinary text calls,
51 relaxed debate text calls, 42 relaxed argument text calls and
54 completion calls. The relaxed stages including page verification
cost a mean 25.441 ms per query across both languages. These stages
are nested in other timers; never add them to the entire breakdown.

First measure evidence before suppressing any live query.
BenchmarkSearchRelaxation.php captures the usual V2 search once on
each of the two frozen 40-query-per-language corpora, with 250 ms
spacing. A private optional V2 observer records only verified native,
relaxed, semantic and completion rows. The normal public return value,
ranking, permission/current revision checks, and source calls are
unchanged. All five replays use exactly these rows:
- reference: all sources.
- empty-native: omit the relaxed search for a group only if its
  ordinary verified native list is nonempty.
- no-relaxed-debates: omit only relaxed debate results.
- no-relaxed-arguments: omit only relaxed argument results.
- no-relaxed: omit both.

If omission would change semantic eligibility (e.g. the relaxed list
contained the exact title), mark the policy/case as requiring a
fresh live capture, instead of assuming missing semantic evidence.
Require reference replay to reproduce both actual result arrays.
Report healthy cases, changed ordered lists, changed first results,
lost/added page IDs, empty groups, and negative controls separately
for each policy and each corpus. Degraded captures do not count as
equivalence. Gross removed stage time is measured from the reference,
including verification; it is NOT measured speedup or a guarantee:
a later semantic/completion candidate may need a read that the
omitted lexical stage would have cached. Repeated CLI captures and
both already used corpora are not independent generalization evidence.

No relaxed query is actually suppressed in this phase. Before any
deployment of a reduced policy, assess each changed list's relevance
and measure live paired timing, semantic eligibility and lexical
fallback when E5 is unavailable or busy. Do not turn a missing
semantic response into an empty successful result. Preserve the
ordinary text search for both groups. No direct Elasticsearch
request, private CirrusSearch API, new index, cron change or daemon
restart. No change to duplicate detection.
