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
observer never times out or kills a writing process; one-shot mode does not retry it.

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
origins are not attested by timing. No second cron is installed. The separate recurring-window experiment is described below.

## Finish an actual rename before the first article visit

Production on 2026-12-09: the original affected page eventually returned
a healthy reviewed graph with 55 public nodes in 4.93 ms, pending=0 and
matching current revision/title/touched. Both its normal HTML and saved
page API returned HTTP 200 without the unavailable marker. A subsequent
capitalization-only move reproduced the temporary unavailable message.
This is evidence of recovery, not an outage duration measurement.

The original one-shot watcher can miss an edit between windows. The
optional service mode retains a private, bounded directory metadata
watermark under the existing campaign state directory. It only advances
that watermark after an idle SQL observation. Changes during observation,
lock contention, failed repairs and changes near the end of a window
are therefore not deliberately discarded. The normal minute runner is
still authoritative. For the next controlled test use the two existing
queue directories and the following installed command:

```sh
python3 extensions/Wikidebates/maintenance/watchArgumentGraphJournal.py \
	--hint-fr "$FR_QUEUE_DIRECTORY" --hint-en "$EN_QUEUE_DIRECTORY" \
	--seconds 60 --interval-ms 250 --service --wake
```

The bounded observer probes only wikis with changed markers. Each wiki
has a separate retry timer and confirmation in the existing paired cursor.
Repeated dirty results back off to eight seconds. New edits are coalesced
and shorten a pending retry to at most one second. A successful runner
exit always requires SQL confirmation. The writer is never
interrupted at the end of the observation window. The existing passive
cron proof lock still excludes optional invocations. Idle observation
does not keep PHP processes or a shared deployment lock alive.

The observer holds a private liveness lock in each queue's existing
`locks/` subdirectory while it is active. The web move and parent-title
rewrite already schedule a PRESEND cache invalidation after commit.
In reviewed native mode this callback now also checks whether an
observer is active. If so, it briefly observes the current SQL fence
and the actual current public parent traversal for the moved title,
page ID and revision. It never writes graph rows, runs a shell, extends a
certificate or serves stale data. It does not sleep when the observer
is absent, and it stops on global quarantine or an incompatible clean
graph. There is a three-second shared waiting budget per response
(plus actual database I/O); ordinary page views are unchanged. An
optional `WikidebatesGraphMove` debug log records aggregate readiness and
elapsed time, without page titles, IDs or content.

This is a best-effort completion barrier, not a strict immediate-read
guarantee under a deployment, concurrent edits, worker failure or an
expensive repair. The first page view independently validates the
current graph. No cron is installed by the candidate. Validate the
actual web PRESEND transaction boundary and first Vector/Minerva article
response on disposable FR/EN MariaDB, then measure real production
commit-to-readiness with the private runner before scheduling service
windows. A fixture-only checkpoint is not a production authorization.
The additional PHP source changes require the ordinary reviewed
coordinated runtime deployment.

To inspect retained completed paired report timings (no raw
contents, titles, contracts or private log output):

```sh
python3 extensions/Wikidebates/maintenance/ObserveArgumentGraphRecovery.py \
	--directory "$HOME/wd-graph-experiment-7e7eba0/state/maintenance-runs"
```

## Isolate committed edits from cache preparation activity

The original recurring service observes both cache-preparation record
directories. Removing prepared records, replacing stale queue entries and
saving sweep cursors can change those directories without an editorial
mutation. In a bounded service window this can spend all twelve SQL probes
before a genuine rename arrives. This is a reproducible scheduling
limitation, not yet proof that it explains a particular production failure.

The recurring service now observes a separate private, empty
`locks/graph-mutation-hint` in each existing per-wiki queue. Only the
post-commit edit, restore and move hooks in reviewed native mode replace
this marker; ordinary cache acknowledgements, scans, cursors and render
workers do not. It contains no title, page ID, token or authority. The
existing queue publication and generation fencing are unchanged. Marker
failure is logged without preventing normal queue publication.

The watcher validates the same private queue directories, including their
locks directories, and the marker's regular-file mode, owner, link count
and empty size. It compares metadata only; the journal still has to report
dirty before the existing reviewed runner may be invoked. A separate
`journal-observer-edit-cursor.json` prevents reuse of a watermark from the
old directory-metadata observer. The first new service window probes once
even when markers are absent. One-shot queue-directory observation remains
unchanged. No cron, wake budget, database trigger, review or cache admission
rule is changed.

Mutations not captured by those hooks, including late dependent touches or
a marker-publication failure, continue to be handled by the ordinary
minute runner. The change removes false wake hints from cache filling;
it does not guarantee immediate graph readiness for every edit.
Validate actual FR/EN service windows and move/confirmation latency after
the normal coordinated deployment. No production timings have been
established for this candidate.

## Editorial first-view continuation after a move

The three-second PRESEND wait remains the fast path, not a correctness barrier.
For an interactive successful argument move and its committed parent-label
rewrite, the editor's session retains the exact wiki, title, page and revision.
A matching normal article GET checks the current reviewed primary fence before
parsing. A dirty fence or a failed actual root-navigation render yields a private,
non-cacheable 503 continuation, not the argument with missing parents. The browser
rechecks the saved GET every two seconds for at most 120 seconds; afterward it
shows a retry link without replaying the write. Only a successful actual article
with the matching navigation stamp and a still-current epoch consumes the session
target. The one post-mutation view uses a fresh render; ordinary ParserCache
behavior is unchanged. Later revisions
or replacements supersede the target. No worker is started by HTTP and no graph
or cache policy is relaxed. Unrelated pages, ordinary readers, API and historical
views are unchanged. The session keeps at most eight pending targets.

A pending continuation can re-notify the same private observer if its exact
current revision is authorized and a fresh primary observation finds ordinary
pending work. At most three distinct observed tokens per continuation, within
the existing retry deadline, can replace the existing empty mutation hint.
Anonymous and unrelated requests, quarantine, expired seals without pending work,
and repeated tokens cannot do so. No journal row, cache record or repair worker
is written/started by the GET. This is a scheduling hint only; the worker's
independent locks, authorization, repair and publication are unchanged.

## Settle the SQL journal after an editorial wake

The recurring production observer also performs two short follow-up
SQL checks after a genuine changed editorial marker has reached a clean
journal, during a four-second settling interval. The durable marker watermark is not
advanced until those checks also confirm clean SQL. If settling is interrupted,
its original marker remains due in the next window. If an ordinary pending
mutation arrives without replacing the marker, the same authorized runner is
woken again. No marker is consumed for a failed or quarantined wiki.
The minute cron remains the fallback for interrupted windows.

## Direct parent argument continuations

The first-view gate also tracks real, readable direct parent arguments found
by the existing bounded literal relation scan. A customized or missing label
or an unselected parent does not remove its dependency on the rename. After
confirmation, committed parent revisions replace their earlier view targets;
unchanged related parents and the moved child are rearmed as one operation.
Up to 200 parents and the child share the same nonce and three pending-token
notification budget. Unused parent targets expire after the retry window; no
ordinary anonymous read, unrelated page, debate root (which has no argument
navigation stamp), historical view, or additional editorial save is introduced.
The parent must still produce its own exact current navigation stamp before its
article is released. The underlying SQL fence and cache policy are unchanged.

## Common native editorial mutation continuation (#403)

The native PageSaveComplete path now reuses the bounded post-commit readiness
observer and exact first-view continuation for an actual ordinary argument
save, undo or rollback (including direct API edit/rollback from the same
registered session). The saved public identity and current revision are
rechecked before remembering the target; unrelated pages, redirects, debate
roots, CLI and specialized move/attachment flows retain their own paths.
There is no new graph authority or repair in a request. Unused targets expire;
the actual first article must still carry its matching current graph stamp.

The same wakeup helper is used by save/restore preparation notifications and
by native move, delete, revision visibility, history merge and successful
import completion hooks, including mutations with no preparation record.
The existing private observer, not the HTTP process, repairs and publishes.
The new HTTP regression covers a real API save and native undo form POST,
verifies the exact committed revisions, exercises a deliberately unavailable
observer with a private retry, then invokes independently reviewed repair
and verifies actual Vector/Minerva article output. The original security and
cache rules remain unchanged.

This is the first shared-path candidate, not proof of global availability:
related-page continuity after arbitrary edits/deletions, authenticated
rollback and API/robot concurrency, and unaffected-subgraph availability
need independent tests and additional design. Do not equate a private
retry response or a wakeup notification with completed graph repair.

The subsequent candidate also compares the actual old and new public literal
relation fields for a direct native save. It remembers the canonical existing
children on either side of a changed role, with the same session token budget
as the source. It never uses the old graph as read authority. A limit of 32
additional candidate titles bounds this optional editorial acceleration; it
cannot reject the edit or change graph coverage. Unrecognized or hidden source
is not read as authority. A genuine HTTP fixture replaces one direct child,
then undoes the replacement, checking both unchanged child revisions and
actual parent-banner presence/absence after independently verified repair.
Transitive and dynamic relations, deletion-related pages and non-editor
availability are deliberately not claimed by this bounded continuation.

## Overlap only the read-only preflight on an editorial wake (#403)

The companion currently runs two independent PHP installation/runtime
preflights before starting either wiki's maintenance. Earlier production
receipts showed a second preflight median of 272 ms in 12 FR-dirty/EN-idle
passes; these are not browser or commit-to-readiness timings. The candidate
uses at most two concurrent read-only preflights when the existing reviewed
wake priority is FR or EN, under the same deployment and launcher locks.
Both preflights finish before writing. With stable distinct installations,
an ordinary editorial wake maintains only the selected healthy wiki.
The regular cron still processes both. Recovery, deployment holds and
explicit observation actions keep their independent selection rules.

## Neutral edits and capture upgrades

An existing article retains its transaction-bound neutral token until
ordinary maintenance reconciles observation metadata. The current body
and the committed parents remain readable throughout. A subsequent edit
replaces that token. Creation and move continuations are unchanged.

The optional CLI mode `upgrade-relation-capture` requires the existing
review, expected database, stable relation binding, touch-aware capture
and `--confirm=upgrade-reviewed-relation-capture`. Run separately per wiki
under the existing deployment and campaign exclusion. Verify the journal,
epoch, checkpoint, index and both HTTP skins before and after. Only the
four recognized prior triggers are replaced. Each replacement is atomic
and independently checked. Resume through the same command after interruption.
Do not roll back to code unaware of the new trigger bodies while installed.
Content/slot removal still requires quarantine because the store cannot
prove that no current or reusable historical revision refers to the bytes.

Private successful preflight receipts include preflight_mode and
preflight_wall_ms, separately from the individual phase_elapsed_ms values.
Do not sum overlapping phase times to estimate elapsed wall time. Compare
paired wake samples, memory/CPU pressure and actual save-to-first-view
before deciding to deliver this change. Thread/barrier tests validate
scheduling and failure joins, not production throughput or latency.
The candidate is not a deployment authorization or a reason to redeliver
an otherwise healthy release solely for a timing experiment.

## Diagnose blocked and incomplete maintenance receipts

The existing private timing observer has an optional `--details` mode.
Unlike the original completed-pair distributions, it retains separate
counts for blocked/stopped summaries, unreadable reports, revocations,
missing or incomplete per-wiki events, and successful peers of failed
passes. A native checkpoint refusal emits a terminal maintained event
before exiting nonzero; its allowed reason and available phase timings
are retained even when the companion calls that child stopped. The
output separates initially clean, dirty and unknown cohorts, including
the number of available values for every metric. It does not expose
arbitrary strings or raw reports. Known preflight wall times are separate
from per-wiki slot times; they must not be added as overlapping phases.

This is a read-only diagnostic over at most 48 existing private receipt
directories, with a bounded inventory and file sizes. The legacy output
remains the default. Old receipts do not attest exact release pins or
cron/wakeup origin, and the diagnostic does not establish a current
checkpoint or commit-to-first-view duration. The common authorized
observation adapter must use its fixed private directory, owner identity,
resource limits and deployment binding; never forward a client path.
There is no new scheduled collector, authority, writer or production
endpoint.

The details mode distinguishes known native scope refusal codes from unknown
codes. For `coverage-or-expiry`, it counts the six native failing predicates
separately, with clear/failed/unknown sample counts and allowlisted terminal
coverage states. Multiple checks can fail together; no page IDs, titles or
raw coverage samples are exposed. These are reported causes, not a proof
of the duration of a reader outage.
