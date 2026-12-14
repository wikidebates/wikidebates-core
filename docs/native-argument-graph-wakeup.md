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

This is one bounded service window, not a cron installer. It makes at
most 12 SQL probe attempts and four optional runner invocations per
window. It rechecks dirty work after a runner returns zero; it does not
infer a clean graph from the shell exit code. The writer is never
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
woken again. The existing per-window twelve-probe/four-wake ceilings, deployment
and launcher locks, quarantine behavior and confirmed idle watermark remain in
force. Follow-up checks are skipped once eight probes have been spent, leaving
capacity for new editorial markers; an entirely idle window still uses no PHP.
No HTTP request needs to cause this follow-up. This mitigates late indirect
SQL mutations; it does not guarantee service while the observer is absent,
blocked by deployment, or after a window has exhausted its budget.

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

## Diagnostic foundation for localized parent-navigation availability (#403)

The current read fence rejects every query for any pending journal row. It
is unsafe to remove this predicate merely because a subject revision and
its previously known ancestors are unchanged: a new incoming edge can
reach that subject via an entirely different source.

For the next isolated experiment, compute a conservative impact set before
applying a complete transition. Seed each possibly changed source, plus
every proposed resolved child, and walk the OLD graph downwards. Old
children remain reachable even after a proposed removal. Every new path
has its last new edge's child seeded; the suffix uses old edges. Therefore
a newly added bridge, role change, cycle or replacement cannot escape
this bound merely because it was not present in the old reverse traversal.
The model exhaustively exercises all 512 three-vertex graphs and eight
replacement adjacency lists per source, plus a two-source bridge and
budget/error cases. The disposable real-projection test uses the actual
repair scope planner and a formerly missing child that now exists, with
an independent argument outside the candidate set.

This is deliberately maintenance-only and not a certificate. No reader,
cache stamp, journal writer, schema, runtime hook or current fence changes.
The diagnostic requires the original unexpired checkpoint for its exact
contract and epoch, even though the dirty journal vetoes normal reads.
After a repair revokes that baseline, the diagnostic refuses to classify
the graph as the original certified state. That check does not itself
prove the safety of a future partially repaired or renewed baseline.
A future scoped authority needs independent complete coverage of all dirty
sources (including dependencies, identities and exceptional capture), an
atomically bound token set and repair epoch, current public identities and
permissions, and cache admission/version checks. Unknown or over-budget
input must fall back to the existing global closure. A global quarantine
cannot be classified as local. The current planner scans all stored
dependencies and target traces; an indexed, independently checked reverse
dependency witness is required before considering use on a GET path.

### Disposable reverse-dependency index

The experimental lookup now normalizes stored source identities, all
transclusion observations (including missing names), all redirect-chain
observations, direct targets and resolved child IDs into a deduplicated
shadow table. Independent name and ID indexes allow lookup by the old
and current identities without repeating the full dependency scan.
The existing scan remains unchanged and is the parity reference.

Only isolated tests create the shadow table. A full, independent row-set
audit checks missing and unexpected observations, not just cardinality;
the experiment intentionally replaces one required redirect observation
with a bogus row while preserving the total count. Malformed baseline
inputs invalidate the audit even if the table still contains old rows.
The tests compare exact source IDs AND reasons and include a thousand-scale
set of unrelated stored sources. Returned match counts measure rows
returned by the indexed queries, not physical DB I/O or production latency.

No runtime caller, new production schema, certification or permission
change is introduced. A future index must be updated atomically with every
graph change, bind complete audited coverage to a reviewed epoch, and
refuse stale or partially populated generations. A row audit performed
earlier cannot authorize a subsequent lookup by itself. Actual performance,
query plans, resource budgets and a migration/rollback policy require
separate testing before enabling a production index.

### Exact dirty-set boundary

The diagnostic impact witness now retains its original contract, repair
epoch, deadline and the entire bounded set of dirty identities and tokens.
The lab-only scoped predicate compares both the total dirty-row count and
the exact identity/token match count in the same SQL statement that
selects a graph row. An added token, removed token, replacement token with
unchanged cardinality, global quarantine, changed epoch or deadline
closes this candidate read. Subjects inside the impact set always close.
The production predicate remains unchanged.

The new disposable tests exercise SQLite and MariaDB, rollback and
independent MariaDB observation, and actual FR/EN projected arguments.
This is a candidate SQL boundary, not a local certification mechanism:
the impact witness is not signed or published, the predicate cannot
detect an incomplete or forged impact set, and separate old RR snapshots
are not current reads. No production query or cache stamp consumes it.
Future work must bind an independently complete, atomically maintained
dependency index and impact witness to publication, and separately
verify all current public identities, permissions and expiry.

### Atomic shadow-index maintenance in the real bounded repair transaction

The lab now exercises the real GraphRepairBatch writer with an explicit
experimental outer atomic section. Its synchronizer receives exactly the
prepared source IDs and the old/new repair epochs after all normal graph
writes and exact token acknowledgements, before the owning commit. It
derives replacement rows from current locked states and edges for only
those IDs, removes obsolete index rows, inserts their replacements, and
advances a singleton shadow generation in the same transaction. The
normal apply and runCampaign paths are unchanged and do not call it.

The isolated test initializer creates the fixture generation under a
repair lock; it is deliberately not a scalable production backfill.
The increment is bounded to 100 sources and 5000 matched/normalized
rows; a stale, missing or over-budget generation refuses and rolls back
the indexed repair. A normal graph writer that does not maintain the
shadow index advances the actual epoch and makes the old generation
unusable. A generation observation is not permission to read and cannot
detect arbitrary same-epoch corruption.

The FR/EN SQLite/MariaDB batch tests check real missing-to-resolved
relations, removal and restoration, actual redirect exclusion and conversion
back to an argument, exact full-row and generation-row-count parity, independent
MariaDB visibility of the graph/journal/index generation together,
rollback after a deliberately injected post-index-write error, late
token replacement and stale-generation refusal. No production table,
hook, reader, checkpoint or cache admission is changed. Multi-chunk
maintenance, direct stage/discard, expiry-only writes, recovery and an
online generation backfill still require a unified reviewed contract
before any production use.

### Direct writers and interrupted multi-chunk maintenance

The explicit lab synchronization argument now reaches the common
GraphStore replacement/exclusion transaction boundary, including the
direct prepared and cache-only staging APIs. Ordinary callers still
pass nothing. The same indexed chunk wrapper handles the bounded repair
and every committed campaign chunk, with acknowledgements only in the
final chunk. It never uses an index generation as a graph certificate.

Real FR/EN fixtures now exercise the direct prepared writer, partial
campaign commit and journal-based restart, failure after a second
chunk's index writes, and superseded tokens between committed indexed
chunks. Every committed chunk is independently compared with the
complete normalized dependency rows. Partial graph states remain
ineligible for old-baseline scoped reads; matching index generations
alone do not change that rule.

### Expiry-only and reviewed-baseline experiments

The optional lab synchronizer also covers the bounded experimental
carry-forward transaction, after graph writes and exact token
acknowledgements, without altering the existing certificate lifetime.
The actual expiry-only renewal path changes only the expiry column,
which is not part of the normalized dependency index, and preserves
the graph epoch. Its fixture now checks exact index parity without an
unnecessary index rebuild. Direct cache-only stage and explicit hidden
source exclusion are exercised separately in the MediaWiki fixture.

Any unindexed graph writer or other repair-epoch transition still makes
the lab generation stale. This is intentional fail-closed behavior,
not proof that all production writers are already integrated. There is
still no production table installation, publication or reader consumer.

### Bounded restartable backfill trial

The lab shadow index has a separate durable build-control row, and no
completed generation during fill or verification. Each short transaction
locks the real repair epoch, enumerates at most 100 distinct stored source
IDs by keyset (including edge-only sources), and writes only the bounded
normalized rows for those IDs. A second pass enumerates both the stored
graph and shadow index and compares exact per-chunk row sets, not just
counts. The final transaction creates the generation and removes the
build cursor atomically. Between chunks ordinary graph writers remain free
to advance the epoch; a changed epoch refuses the incomplete build rather
than adopting a cursor that might have skipped a new source behind it.
The incomplete build can be discarded in bounded committed deletes.
The completed generation cannot be implicitly discarded or replaced.

Disposable fixtures with more than 2000 stored sources test durable
cursor resumption, a concurrent epoch advance and insertion behind that
cursor, equal-cardinality corruption before verification, bounded discard
and restart, exact full audit after completion, and edge-only coverage.
The entire process remains non-authoritative. A continuous stream of
graph repairs can starve this conservative restart-on-epoch-change
approach. A scalable production migration still needs a reviewed
capture/dual-write or catch-up protocol and access/permission controls,
plus a measured lock/latency budget. This is not a production schema or
a proof against unauthorized same-epoch mutation of already verified
chunks. Normal maintenance and readers do not use these tables.

### Maintaining an incomplete backfill during indexed graph writes

The explicit lab synchronizer now also maintains a live build. During
fill, it replaces only the already visited source prefix and extends
the upper bound for new IDs. During verification, it replaces all
affected sources, reads back their exact row sets, adjusts the verified
prefix row count, and extends the bound without resetting the cursor.
The build epoch advances in the same graph transaction, including
acknowledgements; a nonparticipating writer still invalidates the build.
No completed generation is inserted by a repair transaction during
backfill. The final bounded verification step remains the only publisher.

Tests interleave synthetic source creation, deletion and dependency
replacement on both sides of both cursors, including IDs above the
original upper bound, plus real multi-chunk MediaWiki repairs during
fill and audit. Full exact row parity and generation counts are checked
after completion. This is conditional on complete participation of all
graph writers and protection of the private tables; it is not yet a
production migration. A corrupt cursor, undisclosed changed source,
unindexed epoch transition, or unexpected same-epoch mutation is not
made safe simply by the generation matching. Sustained write load and
measured latency/lock budgets still need review.

An injected exception after synchronization is also tested in both live
build phases: the inserted graph and index rows, graph epoch, build epoch,
cursor, upper bound and counters must roll back together. The diagnostic
completed-generation check refuses a contradictory active build row.

### Real scoped inverse-navigation observation (CLI experiment)

The scoped predicate now lives in a namespaced experimental helper; the
original maintenance test name aliases it. The stronger predicate checks
the exact dirty set, original checkpoint and deadline, matching complete
shadow-index generation, and absence of an active build in one SELECT.
The separate CLI-only traversal uses the actual recursive CTE and PHP
path policy. The separate current-navigation entry point reuses the
fresh primary autocommit guard, every current public node and anonymous
permission check, expiry checks, and final revalidation, with the
experimental condition at every graph-read boundary. An affected
ancestor in an alleged independent closure refuses the whole result.
It deliberately emits no ordinary fence marker, cache stamp, or cache
witness; it cannot grant production rendering authority. Existing
ordinary reader callers keep the unchanged global-fence path.

Real FR/EN fixtures exercise a nonempty independent parent component
while another missing target becomes a real argument. They compare
actual typed parents and paths with the clean baseline, verify that
affected subjects and contradictory closures fail, test stale index
generation, replacement dirty tokens, incorrect requested revision and
an existing MariaDB transaction. SQLite exercises the shared CTE and
MariaDB exercises the complete fresh-primary current-navigation path.

The witness is still supplied by the private diagnostic full planner;
it has not been published by a reviewed production writer. Matching
index generations alone do not authenticate the supplied scope, prove
complete source capture, or authorize reuse. A true production protocol
still needs independently bound coverage and generation, trusted
publication, lifecycle and resource limits, plus the cache/HTTP contract.
No production config, schema, cache or render caller has been enabled.

### Private scope publication and consuming SQL boundary (laboratory only)

The scoped diagnostic reader can now load a singleton from a disposable
private SQL table, without receiving an impact set from its caller.
The only fixture publisher constructor computes the real impact from
private current projections, the existing independent full dependency
planner, an exact shadow row-set audit, and equality of indexed and scan
scopes. Expensive preparation precedes a short epoch-locked publication
transaction; a superseded baseline, index generation or exact token set
refuses publication. The 30-second maximum lifetime begins at preparation,
never at a later publication. Each publication uses a new random identity
and a digest of its canonical bounded payload. Every consuming statement
checks that identity, digest and deadline in addition to the complete
dirty set, epoch, original checkpoint and index generation. Source writes
do not need a new shared control-row lock; tokens committed after the
publisher check invalidate the observation at consumption.

The real FR/EN fixtures exercise absence of publication, valid independent
navigation, affected subjects, altered payload, wrong identity, same-token
republishing, stale preparation after token replacement, corrupt stored
bytes and expiry. The published reader still returns no authority or
cache credentials. All tables exist only in tests/fixtures. The full audit
and scan on each preparation are conservative reference work, not a
production performance design. SQL table access by the trusted writer and
the reviewed capture contract are prerequisites; an unkeyed digest is
not authentication against arbitrary database writes. A stale primary
snapshot is not current. No HTTP, cache, migration or production worker
is enabled; integration with a maintained production generation, actual
worker scheduling, cache admission and exceptional recovery remain open.

The publication fixture additionally removes one necessary index row at the
same epoch and checks that the independent full audit prevents preparation.
It checks each forbidden cache marker separately and refuses the old
publication after the real repair commits and revokes its baseline.

### Shared private scope preparation and actual repair batch

The publication path now calls a lab-only complete-set entry point of
GraphRepairBatch. The real planner is executed once and the real bounded
preparation routine reconstructs each private traced candidate once.
Unlike ordinary subset repair, the scope entry point checks one extra
journal row and refuses an overflowing dirty set before preparing sources.
The publisher computes the old/new impact from those exact prepared
candidates, still checking independent full index parity and current
source/target observations. It returns the actual in-process repair batch
alongside its publication object. Only the canonical witness is persisted;
no candidates, source bytes or objects enter the SQL publication.

The FR/EN real repair fixture reuses the publisher's batch for the actual
index-synchronized transaction, its injected rollback and retry; it
does not invoke a second ordinary preparation for those writes. The
ordinary prepare and campaign paths remain unchanged. The independent
full index audit is still deliberately retained as a reference, so this
is not a measured production speed-up or proof of coverage. A batch that
has been superseded still fails its ordinary locked validation. The
published scope still expires or closes on the first repair epoch advance.

### Continued private scope during actual prepared repair chunks

A separate CLI-only campaign now iterates the exact prepared batch
rather than reconstructing each source again. Before any chunk writes,
the epoch lock and the exact current publication/dirty set must match.
The transaction updates the real graph, the shadow dependency index,
and the private scope row together. After a nonfinal chunk, a distinct
publication identity binds the new epoch, the original checkpoint
epoch and deadline, the unchanged entire impact, the unchanged dirty
tokens and the remaining prepared source IDs. The old publication
cannot survive the commit. The reader accepts this continued witness
only with its exact persisted identity and with the global checkpoint
explicitly absent (as ordinary graph writes require); no global
checkpoint is restored or carried forward. The same fresh-primary
current identity, visibility, permission and node expiry checks remain.
The final chunk removes the local publication and acknowledges the
original tokens; ordinary certification is still needed afterwards.

The conservative argument is conditional on the original complete
scope: every actual replaced edge starts at a prepared source, and
every old and proposed descendant lies inside the retained impact.
No prefix of that impact is released as repair progresses. A mutation
not in the exact original dirty set or an independent graph write
invalidates the entire continued observation. Expiry or token
supersession can retire the optional publication; a later lab chunk
refuses rather than treating an incomplete proof as authority.
The committed-progress callback adopts the next in-memory witness only
after successful primary commit. The experiment is not a persistent
resume or restart protocol; a lost process cannot reconstruct the old
baseline after a partial repair. No HTTP/cache credential or production
scheduler consumes the new path.

Real FR/EN fixtures now modify an already referenced argument, then
repair one prepared source per transaction, checking the complete
index, unchanged independent parent navigation, full exclusion set,
old publication invalidation, original lifetime, unchanged global
closure, and final local publication retirement after every commit.
SQLite uses the real CTE and MariaDB also the current-primary reader.

### Interruption and rollback of a continued scope

The real prepared-campaign fixture now tests a replacement token, an
additional dirty identity and an injected interruption immediately after
the first committed chunk. Exact journal equality closes the local
reader on either new token, including same-cardinality replacement. A
plain interruption leaves only the last committed scope, with its
original expiry; the original in-memory batch cannot start again from
the partially repaired baseline. Ordinary fresh indexed reconciliation
can repair the remaining journal without a scope publication or
persistent cursor, but does not publish a global certificate.

A separate explicit lab-only fault seam throws after the actual scope
row update or deletion of the second chunk, before its owning commit.
It tests rollback of graph rows/epoch, index, exact acknowledgements
and the publication together while retaining the first commit. This is
not an application hook or a production recovery protocol. The
disposable fixtures restore the ordinary clean graph through existing
repair before continuing, without granting HTTP/cache authority.

### Preserve the existing independently verified writer

The actual maintenance worker uses GraphRepairBatch::runCampaign with
private traced reconstruction, verified writes and terminal-state
deferral. Earlier graph-scope fixtures used synthetic models and did
not exercise that full write contract. The lab prepared campaign can
now explicitly use the same GraphStoredAudit::verifyPrepared path,
with its existing ten-source limit and the same terminal deferral.
The aggregate verification and exclusion counts are retained across
commits. A separate disposable fixture uses all six real reviewed
literal model shapes, two related and two independent arguments,
native revision mutation and an independently audited baseline.
It checks each actual verified chunk, the continued reader, exact
index parity and a fresh independent post-campaign audit.

This is still a diagnostic and not a production publisher. The
existing literal/storage/terminal write verification must never be
omitted in a real integration. In particular a future scope must
establish independent evidence for the proposed edges BEFORE granting
any reader authority, not solely after writing each chunk. The
fixture's synthetic checkpoint and lab publication are not such a
production proof. No ordinary worker or runtime reader is switched.

### Independent evidence before publishing a narrow literal scope

The strict lab publication preparation now verifies the actual traced
batch before calculating/publishing its scope. It requires the six
reviewed literal model definitions, current public source/dependency
and target identities, independent literal source projection and
full ordered edge equality with independently resolved public
redirects/missing names/literal terminals. A resolved terminal must
match either a prepared candidate or a current state in the original
reviewed baseline. The existing independent primary slot/content/blob
comparison validates the exact traced parser hashes, model hashes and
source/target bytes used in the literal reconstruction. No second
parser run or graph write occurs in this preflight. Bounds cover names,
sources, edges and accumulated source/target text.

Only the strict private producer adds the literal-storage-v1 marker
to the canonical publication. The marker is bound to the exact
persisted payload and retained in continued publications; the strict
campaign refuses unverified writes. This is still only a lab diagnostic,
not a new reader or cache authority. Nonliteral, excluded/nonargument
sources, unsupported redirects/storage and missing proof close this
optional route; ordinary reconciliation remains the fallback. The
existing capture and runtime/model contracts, completeness of the
baseline/index, exact journal and epoch rechecks remain prerequisites.
This is not a general independent evaluator of arbitrary wikitext.

The real bilingual fixture tests evidence before any publication,
retention across verified writes, refusal of a real positive projection
outside the literal contract, refusal of a deliberately altered parser
hash in a disposable copy of the traced batch, and successful recovery
with restored literal source. The actual publisher never accepts
caller-supplied candidates or hashes.

The strict publication lifetime is additionally capped by the earliest
prepared candidate and unchanged terminal expiry. A subject read cannot
consume an unbound strict witness. The real preflight fixture includes a
redirect to the edited argument and an independently observed missing
target, and compares both exact proposed edge records before publication.

### Explicit scoped trial in the actual maintenance loop

ArgumentGraphMaintenancePass accepts an explicit CLI-only laboratory
contract parameter, omitted by every normal production caller. Its
trial uses strict preverified publication and the actual independently
verified ten-source repair campaign, retaining the existing runtime and
installation guards before publication and after committed chunks. A
refused or superseded optional scope falls back to fresh ordinary
verified reconciliation; it does not swallow DB, invariant, verification
or runtime exceptions. An indexed fallback may synchronize a still
current completed or live-build generation in the owning transaction,
but cannot adopt a stale/missing generation. Known index audit/parity
refusals deliberately leave the old generation stale. Missing lab
tables do not block ordinary repair. No CLI option or production
scheduler enables this trial.

The diagnostic report measures preparation, publication, scoped repair
and fallback separately, with actual committed-source and verification
counts, never private tokens or source content. Counts may include
redoing earlier committed sources in a fresh fallback. Real FR/EN
fixtures call the actual periodic maintenance pass, test the strict
path, a replaced token between publication and repair, a supported
ordinary redirect exclusion outside the strict proof, and a stale
index. The normal idle pass emits no trial event. These are small lab
timings, not a production benchmark. The entire scope remains
nonauthoritative and unavailable to HTTP/cache callers.

The maintenance fixture also injects a runtime guard refusal before
publication: the exception propagates, no fallback masks it, and every
dirty token and the graph epoch remain unchanged. After the publication
tests, it removes only the disposable publication table and proves that
the actual verified ordinary worker remains independent of that schema.

### Versioned observation-only schema lifecycle

The first migration candidate uses three separate MariaDB v1 DDL files
under sql/mysql, for the already tested shadow-index, build and
generation tables. Their existing lab names are intentional: no reader
publication table is installed. ArgumentGraphDependencyObservationInstallation
uses the existing GraphInstallation named lock and validates the selected
database digest and existing owned graph/capture/contract before and
after each operation. Each new table has a separate versioned owner
comment. Exact columns, null/default/extra attributes, primary and
secondary indexes, InnoDB engine, and visible constraints/triggers and
partitions are checked. Partial matching installations can resume; a
foreign or changed table refuses all DDL/build/rollback. DDL is separate
and bounded by the existing short metadata lock timeout; it does not
alter the native graph schema, journal, capture or checkpoints.
Each bounded start/step/discard uses the existing backfill protocol;
audit is explicitly a full historical reference observation, not a seal.

The isolated actual MariaDB installation test checks foreign schema
refusal, idempotency, interruption after partial creation, a complete
keyset build and exact audit of real stored graph rows, conflicting
rollback refusal and guarded removal of only the observation tables,
while the original live checkpoint, epoch, capture and graph schema
remain unchanged. The production CLI and scheduler still have no entry
point to these actions. Before scheduling, they require a reviewed
runtime/installation binding, bounded observation maintenance and
measured performance. No reader authority follows from installing
these tables; this is not a production deployment.

The explicit private CLI entry is now `RunArgumentGraphCampaign.php
--mode dependency-observation` with the existing campaign ID,
language, expected database, completed state and private reviewed
maintenance descriptor, plus an action and its matching
`--confirm dependency-observation-<action>`. Only `step` accepts
`--dependency-observation-limit` (1-100). The existing initialized
runtime, reviewed installation provenance and configured reader
contract must match before and after the action. This mode does not
invoke the reconciliation/checkpoint cycle, revoke the existing seal,
or rewrite the migration cursor. Normal launcher/scheduler commands
are unchanged. Use only a newly reviewed deployment; never bypass the
runtime guard to migrate a different checkout.

An owned partial schema may be resumed only if every surviving table
is empty. A populated partial installation (including a generation
whose build table disappeared) requires explicit guarded rollback,
not recreation of an empty table beside stale generation metadata.
The installation fixture tests this distinction. The actions are still
a candidate for deployment, not permission to run on production now.

### Reviewed observation-only periodic maintenance

The explicit `--maintain-dependency-observation` flag is admitted only by
positive `maintain-reviewed` without a predecessor handoff, with the
distinct `--confirm maintain-reviewed-graph-observation` confirmation.
The existing runtime/installation/reader review remains mandatory.
No normal launcher or production scheduler supplies this flag.

The actual maintenance pass uses its ordinary verified ten-source
campaign, not the experimental scoped publisher, and updates only a
current owned observation index/build within the graph write
transaction. Missing/conflicting schema or an already stale generation
does not activate the index and does not prevent ordinary repair.
After editorial work, at most one 100-source backfill/audit chunk is
allowed for an explicitly started, still-current build, when no
pending journal work was observed. No full audit, auto-start, DDL or
cursor reset occurs in the periodic pass. Unexpected synchronization
or database failures still propagate through the existing guarded
maintenance failure path; they are not silently treated as success.
The old worker invocation remains a valid way to disable the optional
index writer, and an unindexed epoch advance invalidates its generation.

The actual installed MariaDB fixture exercises a verified repair during
fill, completion across bounded maintenance passes, a subsequent
indexed repair, disabling the observer, a stale generation and absent
schema. The usual independent checkpoint publisher is still required.
The report gives aggregate indexed/unindexed chunks, build status and
step time; no scope publication or reader authority is created.
