# Phase 23 — scheduled debate inventory refresh

Phase 22 completed 160 healthy pairs. The deferred policy saved 64
of 98 relaxed debate searches; mean grouped latency fell from 85.606
to 77.064 ms (-9.98%), pooled nearest-rank p95 from 132.281 to
117.098 ms. All ordered argument results and sources matched; debate
membership matched, two debate lists reordered (one top-one change).
All 16 negative controls stayed empty. The same daemon returned
314 successful calls, including two preflights, with no error or busy
increase. Select deferred for the opt-in V2 web panel only; its flags
remain off by default. Keep the explicit reference policy for CLI
comparisons and V1. This is not a universal relevance guarantee.

The reference and deferred captures each verified 2,137/2,340 FR and
2,229/2,340 EN debate rows, versus all 1,560 argument rows per wiki.
These are occurrences, not distinct pages. Stale revision IDs are a
plausible cause, not proven by these counters.

The existing exporter ExportNativeSearchDebates.php reads the category
seed and current public literal revisions, including the three metadata
fields. The live daemon already watches state/debates/{wiki}.json and
publishes complete snapshots incrementally. Do not start a second E5
model, change ranking, restart the daemon or modify the argument export.

export_debates.py wraps the existing exporter, manifest decoder, mass
removal guard and atomic publisher. It requires existing snapshots.
Both exports are prepared and validated before either is published.
The publications are atomic per wiki, not a cross-wiki transaction.
The shared state/export.lock prevents overlap with argument exports.
An overlapping invocation exits 75. A failed export is not an empty
inventory. Identical decoded targets are not republished, even while
the daemon is still reconciling, so unchanged exports do not reset
its progress. Revision-only changes retain the same vector text;
the daemon reuses the corresponding vectors.

Run the standalone Python tests, --preview, --publish, then --check.
The last mode compares validated manifest entries with the persisted
snapshot revision/title/enriched text, without a PHP export or model
load. A matching snapshot is evidence of on-disk convergence; combine
with the daemon health and log, not an absolute proof of every
in-memory candidate or wiki revision at that instant. Verify with a
fresh search capture after rollout. Use an offset ten-minute cron
(5,15,25,35,45,55) only after successful convergence; retain the
existing argument cron and launcher. On a failure leave the prior
valid snapshot and inspect the log. The export can still be delayed
by concurrent edits, category link updates, locks or reconciliation.

Tests use temporary snapshots and a fake PHP export. The live export,
convergence and cron need to be verified on the server. No web flags
or production cron are modified by this repository branch.
