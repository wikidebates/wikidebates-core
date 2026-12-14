# Phase 20 — equivalent faster page classification

Phase 19 completed all 80 searches. Mean grouped PHP latency was
126.845 ms (FR) and 124.959 ms (EN). Page classification accounted for
26.184 and 35.718 ms per query (20.64% and 28.58%), respectively.
Across both languages 4,480 classifications were requested and 3,844
distinct titles per request were read successfully. The difference is
a lower bound on repeated classifications; 695 repeated reads already
hit the existing request-local read cache. Permission checks cost about
1 ms per query. Do not remove any verification.

This isolated experiment keeps current revision reads, anonymous and
requester permissions, visible wikitext content, redirect rejection,
exact candidate identity checks, ranking and retrieval unchanged.
TemplateSyntax::parse has an optional fast path using strpos for plain
runs before protected markup and strcspn for plain runs between scanner
delimiters. The same masking rules, stack, link depth, closing checks,
byte offsets and original parts are retained. The original scan remains
the default; other parser callers do not opt in.

GroupedSearch creates a classifier per request, after the supported
query check. Compare:
- reference: original full parser, no classification memoization.
- fast: equivalent accelerated parser, no classification memoization.
- fast-memo: accelerated parser, per-request memo by verified page ID
  and revision ID, including null results. Fixed wiki configuration per
  classifier. No persistent or cross-request cache, no saved page data.

The reference in this branch also uses the classifier wrapper and
the optional scan guard; its live latency is not necessarily identical
to phase 19. The differential tests compare full parser outputs on
over 4,500 byte-level cases, including malformed structures, nested
templates, comments, nowiki, NUL and non-UTF-8 bytes. The grouped fixture
checks equal output, source call counts and verification counts,
negative memoization, revision isolation and redirect rejection.

Run tests/autoParentLinkSyntax.php and tests/nativeSearchCompletion.php
before using maintenance/BenchmarkSearchClassification.php with the
active socket. It explicitly loads the experimental parser and search
classes from its private checkout. The 40 frozen cases per wiki run
all three policies with rotating six-permutation order, 250 ms spacing
and one preflight per wiki. The active daemon is not restarted or
reconfigured. No wiki page writes or changes to the index policy.

A comparable triple requires all three successful statuses, identical
public result arrays (including order, titles and URLs), identical
verification/source counters except classifier-specific counters, and
identical stage call counts. Actual classification executions and cache
hits are measured separately; executions can include redirect rejection
and do not necessarily invoke the parser. Paired savings are reference
minus candidate, on comparable triples only. A changed live source or
revision can also cause differences; investigate rather than assuming
a parser bug. Require all 40 triples per wiki to be comparable before
selecting a policy. Report any degraded or differing triples and retain
the private report. Latency is measured within a warmed CLI process,
not fresh browser requests. Counterbalancing mitigates but cannot
eliminate cache warming or changing production conditions.

No new production flag, default ranking or daemon policy is introduced.
Only consider enabling a faster classifier after the equality tests and
paired timings have succeeded; do not extend the optimization to other
parser callers without their own regression checks.
