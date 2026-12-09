# Bounded optional wakeup for reviewed argument-graph maintenance

The minute cron and its original private reviewed runner remain the recovery
mechanism. This CLI observer is not a second repair implementation, a graph
reader authorization, or a new certificate publisher.

Production measurements on 2026-12-09: 37 initially clean retained reports
per language, one dirty completed pass per language. Maintenance plus compact
assessment for those two dirty samples took approximately 827 ms (FR) and
508 ms (EN), excluding the scheduler, launcher and runtime bootstrap.
Ten idle lookups per language gave median 0.113 ms (FR) and 0.198 ms (EN).
Ten other retained report pairs were excluded, not classified as failures.
The small disposable MariaDB tests are not production latency guarantees.

## Observe first, without starting maintenance

From the deployed Farm, using the original private directories and settings:

```sh
python3 extensions/Wikidebates/maintenance/watchArgumentGraphJournal.py \
	--seconds 45 --interval-ms 1000
```

This command observes once, for a bounded window. It does not install a cron
or authorize a write. Each batch starts two read-only CLI probes using the
original campaign selectors, at most 12 seconds under a shared deployment
lock (plus bounded child cleanup). Only the two probe processes can be
terminated. A shared lock that cannot be acquired is not retried. The
existing launcher lock and deployment handoff/hold files also veto probing;
a busy ordinary launcher can be retried within the observation window.
Both probes must return idle to report an idle batch. Observed quarantine,
invalid output and errors do not initiate an extra maintenance pass.

The output includes actual child CPU time and maximum child RSS (not the
sum or total simultaneous process memory). Compare this idle cost on the
real host before choosing a cadence; the earlier SQL timings alone do not
measure PHP bootstrap or CPU/memory consumption.

## Explicit, bounded wakeup experiment

The installed script accepts `--wake` only from the actual deployed
checkout. It discovers exactly the existing private minute runner through
the Farm's established cron inspection helper and checks its path/content
again before execution. A private observer lock prevents duplicate
watchers. One dirty hint can start **at most one** extra invocation of
that runner; all existing installation locks, runtime review, handoff,
incremental repair, publication and permission guards remain in force.
A later edit or failed repair is left to the original minute cron. The
observer never times out, kills or retries a writing process.

A shell exit code is not proof of recovery; inspect ordinary private
reports and the actual reader. A dirty state in the other wiki or a
concurrent mutation can still delay publication. No graph table, trigger,
web PHP hook, setting, cache policy or launcher protocol is modified.

Do not schedule recurring wakeups yet. First review exact CI evidence,
observe real idle process cost, and test the single explicit wakeup with
operator-approved ordinary editing. An additional cron observer must be
distinguished from ordinary renewal receipts before enabling it: the
existing passive minute-cron verification must remain meaningful, including
after deployment. No second cron is installed by these tools.

To inspect the retained completed ordinary report timings (no raw
contents, titles, contracts or private log output):

```sh
python3 extensions/Wikidebates/maintenance/ObserveArgumentGraphRecovery.py \
	--directory "$HOME/wd-graph-experiment-7e7eba0/state/maintenance-runs"
```
