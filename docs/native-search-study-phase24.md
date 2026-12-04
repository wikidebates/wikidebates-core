# Phase 24 — current semantic verification and strict debate prefix rescue

Phase 23 installed the debate export cron at minutes 5,15,25,35,45,55.
Both manifest targets converged, with 18 FR and one EN revision-only
changes; all 235 debates remained indexed. The logs show the live
daemon published both snapshots and its instance ID did not change.
No additional model or cron changes are needed. The 87 Python tests
passed. At the end of the refresh the service counters contained 505 FR
and 472 EN successful calls with zero busy, timeout or transport errors.
These counters include prior benchmarks, not only public traffic.

Before adding a more invasive revision-loading optimization, address
the observed missing short debate prefixes (e.g. basic inco, free wi,
polyam). Keep current primary revision and public visibility checks.
The small existing WAN-cached category/alias catalogue is already
used by autocomplete; it is only candidate evidence, not proof of
current page type or access. Extract its existing verified retrieval
loop as GroupedCompletion::appendDebates, preserving partial results
and all checks for the original autocomplete caller.

The optional V2-only prefix rescue runs after the selected deferred
hybrid search if the lexical result is complete and the debate group
is empty. Reuse the existing short literal completion eligibility:
one to three alphabetic tokens, each at least two characters, a
single token at least four, no final question mark or advanced
syntax. DebateCompletion retains its exact title, contiguous word
sequence and final-word-prefix rules. No fuzzy expansion or rank
changes to a nonempty group. Use the existing request-local read and
classification caches. Limit catalogue candidates to the existing
40 ranked entries and displayed debates to the normal result limit.
A catalogue failure preserves the original public result and is
recorded in an opt-in CLI profile. No new CirrusSearch or socket call.
The optional flag defaults to false and is not wired into the web
panel. No changes to the duplicate detector or semantic ranking.

BenchmarkDebatePrefix.php alternates reference and prefix modes,
both using fast-memo and deferred debate relaxation, for 80 frozen
queries per language, with 250 ms spacing. It records full result and
verified source arrays, statuses, actual calls, recovered queries and
catalogue-stage latency, and received/verified semantic occurrences
for both modes. Compare those verification counts to phase 22 to
assess index freshness, allowing for concurrent page changes. No
unverified raw candidates or arbitrary visitor queries are logged.

Require all 160 healthy pairs, no unexpected changes to existing
nonempty debate results, argument results/sources, other verified
sources, statuses or CirrusSearch/socket call counts, no new
negative-control hits, and useful recovered titles with acceptable
latency. Inspect every recovered case. The recovered queries are
not an independent relevance sample. A title/alias prefix alone
cannot guarantee relevance for arbitrary inputs. Timing is in warmed
CLI, not browser HTTP. Do not equate complete on-disk convergence
with immediate freshness after a concurrent edit. Run the existing
standalone parser and search suites including the new prefix tests.
