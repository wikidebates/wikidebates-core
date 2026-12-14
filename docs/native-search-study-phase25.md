# Phase 25 — release candidate and integration gate

Phase 24 passed all standalone tests and 160 live pairs. With current
debate snapshots, all 4,680 debate and 3,120 argument candidate
occurrences verified in each mode. The service instance was unchanged;
314 additional successful socket calls (including two preflights), no
busy, timeout, transport or internal errors. Both scheduled exports
had converged before and after the benchmark. The debate cron log
confirmed a successful no-change export.

Strict prefix rescue recovered five previously empty debate lists
(one FR and four EN), all directly matching the typed title prefix.
Existing nonempty lists, argument results and sources, other verified
sources and statuses were unchanged. All 16 negative controls stayed
empty. There were 39 catalogue attempts, no additional CirrusSearch
or E5 calls. Mean grouped PHP latency was 76.658 ms without rescue
and 77.662 ms with rescue; pooled nearest-rank p95 was 113.846 and
116.402 ms. These are warmed CLI measurements, not HTTP latency.
The corpus is small and reused, so this is not universal relevance
or latency evidence.

The selected V2 web panel now uses fast-memo classification, the
existing reference debate ranking, V2 argument ranking, deferred
debate OR retrieval and strict prefix rescue. Its feature flags
remain disabled by default. Keep the original argument retrieval,
current primary revision/content and permission checks, one shared
E5 encoder, the 150 ms PHP transport deadline and 80 ms daemon wait
already active on the server. No category-only classification, new
index format, cross-request classification cache or body embeddings.

The validated operational configuration is still external to this
branch: existing argument exports every ten minutes, debate exports
at minute 5 modulo 10, shared export lock, same daemon and socket.
Do not replace working cron commands merely because this code lands.

Integration: advance the existing Core draft PR with the complete
tested branch history. Preserve concurrent main changes, including
bibliography tests. Check mergeability and run the entire Core PHP,
JS and semantic Python suites, plus the real disposable SQLite
HTTP/Vector and Minerva browser tests with flags off and on. Minerva
must pin the selected Core candidate, not an earlier experiment.
Do not merge failing or untested changes. A SQLite browser pass
does not exercise the real CirrusSearch grouped full-search panel.
Real-site HTTP checks with flags enabled, native fallback and
performance remain a separate controlled deployment gate.

The release can land with flags off after CI. Then test the actual
deployed Core and both skin versions together; retain rollback by
disabling the native search flags rather than interrupting the
duplicate-detection service. Check the real full-search panel,
autocomplete labels/navigation, normal search/advanced search
behavior, prefix witnesses, negative controls and HTTP latency.
No production feature activation in phase 25.
