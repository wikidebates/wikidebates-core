# Phase 18 — temporary real-model wait comparison

Phase 17 passed 80 unit tests and 432 synthetic calls. Across the two
synthetic service times and three client counts, 0, 40 and 80 ms waits
completed 84/144, 120/144 and 138/144 requests, respectively, with no
timeouts. With four simultaneous clients the 80 ms wait completed
24/24 calls at 25 ms simulated work and 18/24 at 35 ms work. Serial
latency was unchanged within measurement variation.

Select 80 ms for a temporary comparison against the live 0 ms pilot.
Reuse the phase 16 profiles: 120 measured calls and four preflight calls
per configuration. Keep the existing PHP 150 ms deadline and shadow
cache. No ranking changes, new model, cache activation or cron edit.

The controller verifies the exact original checkout, socket peer UID
and command, metrics instance and process start time, complete argument
and debate indexes, and restart cron. It takes the existing launch
lock only after gracefully stopping the original. If the cron wins
that race it aborts, rather than stopping the new instance. The
candidate inherits that lock via an independent GNU timeout supervisor
(maximum 240 s, TERM followed by KILL after 30 s if necessary). The
runner attempts to restore the original in its finally block and the
unchanged cron remains a fallback. The candidate runs on the real
private state and the normal export cron continues. There are brief
semantic-service interruptions at the two switches. Do not execute
during a maintenance operation or run concurrent experiments.

Compare matching profiles and actions, successful latencies, busy
rates, errors, memory and CPU. Verify snapshots and metrics instances;
if index counts change, disclose the mismatch. Require both serial
profiles to succeed without unexpected degradation, and fewer busy
responses under contention without new timeouts. This limited,
repetitive test cannot demonstrate a production success rate or
long-term memory stability, nor does it test controlled simultaneous
reconciliation or end-to-end HTTP. Retain the current production
configuration until the comparison is assessed. No automatic decision
to enable the new option is made.
