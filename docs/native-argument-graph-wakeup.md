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

## Lower-cost queue hint experiment

The first production 45-second SQL-polling observation stopped early on
`deployment-busy` after 31.380 seconds and four attempted batches. Child
CPU time was 942.122 ms (about 3% of one core over that partial window);
maximum RSS of a single child was 69608 KiB. No repair was launched.
This is one interrupted observation, not an idle cost guarantee.
The subsequent queue-hint observation completed in 42.064 s with zero
SQL probe batches, zero child CPU and 0.073 s total user/system CPU
(about 0.17% of one core in that window).

Prefer the existing per-wiki private cache preparation directories as
optional wakeup hints. Direct edits already atomically replace queue
records after commit. In reviewed native mode a real argument move now
also queues its current revision after commit, even when its revision ID
is unchanged. This schedules ordinary future preparation; it does not
purge or certify the graph.

The preferred alternative accepts the two exact existing private
per-wiki directories (not the common root):

```sh
python3 extensions/Wikidebates/maintenance/watchArgumentGraphJournal.py \
	--hint-fr "$FR_QUEUE_DIRECTORY" --hint-en "$EN_QUEUE_DIRECTORY" \
	--seconds 45 --interval-ms 1000
```

Only directory metadata (device, inode, modification and change time) is
inspected between signals; queue contents and page IDs are not read.
A change starts one bounded read-only SQL probe pair under the ordinary
shared deployment lock. No PHP child or deployment lock is needed for an
unchanged directory. A missing, noncanonical, public or replaced directory
is not accepted as a healthy observation. Observation remains the default.
Queue cleanup and preparation can also change directory
metadata; the SQL journal, not the hint, distinguishes real dirty work.
A change can be missed before/after a watch window, on an unconfigured
queue, or for operations that do not publish a preparation record.
The existing minute cron remains necessary.

The small source change in Hooks.php and ArgumentRename.php requires the
ordinary reviewed runtime deployment handoff if accepted; the earlier
SQL-only observer had no web runtime change. Test the actual FR/EN queue
publication after committed moves with and without redirects before
adopting this alternative. No recurring watcher is installed.

## Explicit, bounded wakeup experiment

The installed script accepts `--wake` only from the actual deployed
checkout, with both queue hints and the compatible Farm passive-proof
exclusion guard. SQL-only polling is observation-only. It discovers
exactly the existing private minute runner through
the Farm's established cron inspection helper and checks its path/content
again before execution. A private observer lock prevents duplicate
watchers. Only after a changed directory is confirmed dirty in SQL does
the observer try the separate `journal-wakeup-exclusion.lock`. The
Farm's `--verify-cron` holds this lock throughout its proof; a competing
wake returns `wake-paused`. An ordinary minute renewal never takes it.
The waiting shell inherits the guard until the original runner exits;
idle observers do not hold it. One dirty hint can start **at most one** extra invocation of
that runner; all existing installation locks, runtime review, handoff,
incremental repair, publication and permission guards remain in force.
A later edit or failed repair is left to the original minute cron. The
observer never times out, kills or retries a writing process.

A shell exit code is not proof of recovery; inspect ordinary private
reports and the actual reader. A dirty state in the other wiki or a
concurrent mutation can still delay publication. No graph table, trigger, setting, cache admission policy or launcher
protocol is modified; the optional queue hint uses the existing post-commit
queue path as described above.

Do not schedule recurring wakeups yet. First deploy the compatible Farm
proof guard and the coordinated Core revision. Verify that the existing
private minute runner waits for its maintenance process (no detached
writer), then test one explicit wake with an operator-approved ordinary
edit, outside any passive verification. For that controlled test, append
`--wake` to the queue-hint observation command above. Check real reader
recovery rather than treating shell exit as certification. The verifier
excludes compatible optional wakes, but still requires the operator not
to start manual maintenance during its proof. Outside a proof, receipt
origins are not attested by timing. No second cron is installed.

To inspect retained completed paired report timings (no raw
contents, titles, contracts or private log output):

```sh
python3 extensions/Wikidebates/maintenance/ObserveArgumentGraphRecovery.py \
	--directory "$HOME/wd-graph-experiment-7e7eba0/state/maintenance-runs"
```
