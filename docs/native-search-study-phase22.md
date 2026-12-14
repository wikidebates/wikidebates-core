# Phase 22 — deferred relaxed debate retrieval

Phase 21 completed 160 healthy captures and all reference replays
matched the live output. The live E5 instance stayed unchanged and
reported 158 additional successful calls (including two preflights),
no busy/timeout/internal or transport errors.

Removing the relaxed debate source in replay removes 98 calls and
2,106.428 ms of measured gross stage work (13.165 ms per query).
All 160 debate result sets are preserved; two lists reorder (one
first-result change). All argument lists remain unchanged.
Removing relaxed arguments instead changes 38 ordered lists, removes
76 displayed argument occurrences and leaves eight queries without
any argument result. Keep argument retrieval unchanged.

The experimental V2-only deferred policy starts with the existing
ordinary debate search. When an OR search would be needed and debate
semantic inference is enabled and eligible using the native source,
postpone that OR search. Keep the existing argument searches, one
semantic protocol call, candidate verification and ranking.

Omit the deferred debate OR only if debate semantic status is ok,
there are verified semantic debate rows, and the ranked debate list
is nonempty. Otherwise execute the original relaxed debate retrieval,
then recompute the lexical or hybrid debate list. Do not retry E5.
A recovered exact title or failed lexical rescue suppresses the
semantic debate ranking, as it would in reference. A native exact
title, disabled semantics and the V1 path keep the original policy.

This is not strict equivalence for all possible queries: an omitted
relaxed source may contain useful candidates or an exact title not
found in the native source; starting semantic inference before OR
can change the chosen protocol on future cases. Equal top five
sets in replay do not guarantee future relevance. The safety checks
on actual candidate identity, revision and permissions are unchanged.
The reference remains the default relaxation policy.

On the phase 21 captures, the conservative policy would omit 64
of 98 debate OR calls; all 98 had verified semantic rows, but 34
had an empty debate ranking without OR. Gross omitted stage time
would be 1,615.247 ms across 160 queries (10.095 ms/query). This is
not measured savings; later verification may have to read pages
that the omitted OR stage would have cached.

BenchmarkDeferredDebateSearch.php runs both policies live with
fast-memo on both frozen corpora, alternating order with 250 ms
spacing. Compare measured paired latency, actual calls, verified
argument sources and ordered result lists, debate membership,
top-one and negative controls. Report all changed cases; include
degraded pairs in completeness counts but not latency aggregates.
Inspect source changes rather than assuming a retrieval bug when
the live index or page revision changes between paired requests.
Run the standalone parser and search tests, including forced busy,
timeout, unavailable, stale/empty or weak semantic candidates,
disabled semantics, exact-title rescue and failed relaxed retrieval.
Require no unexpected argument changes or debate membership loss
and real latency improvement before considering the policy.
Neither the new option nor any live service configuration is
enabled by this branch. No cron edits, new indexes or direct
Elasticsearch calls. These CLI measurements are not HTTP latency.
