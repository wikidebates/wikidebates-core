# Native argument graph: staging foundation

This is a staging implementation, not a cutover. No renderer, API, runtime
hook, schema updater registration, new setting or cron entry is introduced.
The explicit maintenance command is read-only unless --write is supplied.
Nothing calls the writer on ordinary wiki requests. SMW remains unchanged.

## Physical contract

Two wiki-local tables follow the compact benchmark layout. Relation types:
1 pro, 2 con, 3 justification, 4 objection. Page kinds: 1 debate, 2 argument.
Position is one-based within a role. Duplicates are retained. The edge
stores the projected page target, not its displayed label; this is not
necessarily the exact literal field in the source. Literal/source audit
evidence remains a separate concern. Titles use local MediaWiki DB keys.
Missing, invalid, inaccessible, wrong-kind, unresolved and redirect
observations are not silently promoted to arguments. Direct observations
need no JSON trace; redirect chains retain their consulted identities.

The page row ties the candidate to a revision, title, touched timestamp,
public identity, projection format, expiry and template dependencies.
A present zero-edge candidate is different from absent coverage.
The staging writer serializes replacements with the source page lock
and revalidates the source/dependencies. An unchanged edge payload avoids
rewriting edges. Explicit reconciliation also hashes the actual stored rows and repairs missing
or changed rows when a current candidate is available.
No automatic reparse is attempted on cache misses.

## Required before any consumer can read this index

- Use the existing native projection on trusted current anonymous parser
  outputs; extend the bounded audit/backfill with a proven negative-source
  classification and safe extraction on cache misses. Ambiguous projections
  currently remain unavailable.
- Replace conservative target classification with a jointly certified
  resolution model, including intermediate redirect identity and visibility.
  Consulted target identities (including missing destinations and intermediate
  redirects) are now rechecked in batches before staging, but literal target
  kind is still only a candidate, and this is not an atomic global fence.
- Handle save, move (both names and redirects), delete, restore, revision
  visibility, import/merge, template/dependency changes and recovery from
  interrupted workers. Explicit reconciliation clears proven excluded source
  rows and orphan edges. Old candidate rows after an unavailable refresh are
  not authoritative; event-driven cleanup/invalidation remains to implement.
- Establish a database-consistent coverage barrier before trusting an
  empty reverse query. Validating only returned parents misses absent new
  parents. Deferred work alone cannot guarantee this. Design the barrier
  and concurrent reads/writes before enabling any native reader; fall back
  to SMW while the graph is incomplete. Do not silently drop uncertain rows.
- Port the benchmark's deduplicated recursive CTE plus deterministic PHP
  BFS, including cycle guards, root selection and path tie comparisons.
- Preserve the existing page-owned HTML cache contract. Review descendant
  render freshness separately: existing regression tests explicitly
  prohibit reintroducing indiscriminate dependent-page semantic purges.
- Validate on MediaWiki 1.43/PHP 8.4 with MariaDB and concurrent edits.
  Audit all consumers, compare contemporaneous graphs and SMW queries,
  measure end-to-end rendering/save costs and only then plan the cutover.

This first increment ships MySQL/MariaDB and SQLite staging DDL. Other
database adapters and schema-updater integration are deliberately deferred.
No copy of the production wiki is required; CI uses synthetic fixtures.


## Explicit audit and reconciliation

`maintenance/AuditArgumentGraph.php` uses keyset batches of at most 100
IDs. It merges the inventory of namespace-zero pages with existing state and
edge source IDs, so a deleted or moved-out page or an orphan edge does not
vanish from the audit. It records counts only, never titles or source text.
It commits between batches; writes, when explicitly requested, commit per
source to avoid retaining a batch of page locks.

Options: --after, --through, --limit and --pause-ms (default 250). The start
record contains the upper bound; progress records contain the resume cursor.
The default audit works even if neither staging table exists. --write requires
both preinstalled tables and only touches those tables. No schema update,
private reparse, page edit or SMW update is initiated. No automatic deployment
or production run is intended by this draft.

A full traversal of the bounded inventory is **not** a global certification:
new sources can appear, pages can change or move between batches, a cache can
expire and a template or target can change after an observation. Results always
report authoritative=false and coverage_certified=false. Cache absence, absent
state, unverified kind and missing source are distinct. An unavailable
projection must never be treated as an empty graph. A current public but
unavailable source retains any old candidate rows for diagnosis.

## Proposed runtime coverage gate (not implemented)

Before using native parents, establish a consistent primary-DB read boundary
for both source completeness and traversal. A left anti-join from current
main-namespace pages to their certified state is a candidate baseline:
check current revision, title, visibility, content model, projection format
and expiry. In particular, a new page without state must block certification.
A simple anti-join cannot alone check template or redirect dependencies or
prove a nonargument classification. Measure its cost before using it on a
render path.

The faster alternative is a durable dirty marker plus an initial coverage seal.
For this alternative, every mutation that can affect the graph must invalidate
the seal in the same committed write boundary; an after-commit job is suitable
for repair but cannot be the only freshness barrier. Confirm actual MW 1.43
hook timing for save, move, delete, restore, revision visibility and import.
A missed hook, failed worker, template change or expired candidate must leave
the reader on the existing SMW path. A revision-only watermark is insufficient
for moves, suppression, missing targets and dependency changes. Do not select
an approach solely on the earlier traversal benchmark; measure the entire
certified-read path and concurrent edit behavior first.


## Structural coverage benchmark

The diagnostic GraphCoverage class now starts from current main-namespace
nonredirect pages and checks that every one has a current, unexpired state
with matching page ID, revision, title, touched timestamp, language, kind and
projection format, a present public-metadata revision and an explicit
wikitext content model. A null content model is conservatively rejected
until its default can be certified. Extra state for deleted, moved-out or
redirect sources and edges without a source state have separate checks.
The three statements are not an atomic graph read. They return only
diagnostic gaps, never authority, and are not hooked into rendering.

The synthetic CI workload uses the real MediaWiki 1.43 schema, the measured
FR/EN source and edge counts, and arbitrary synthetic titles, history,
dependencies and non-source distribution. It checks insertions, revision
changes, moves, deletion visibility, content model, invalid state and expiry,
and times complete and incomplete scans. It also compares a trial covering
index in the disposable MariaDB database, not in the shipped schema. This
does not measure production latency, target/dependency validation, actual
nonargument classification, edge integrity, permission checks or a
complete certified read. No production copy is involved.

MW 1.43.12 PageUpdater.php schedules getAtomicSectionUpdate as a PRESEND
deferred update after the primary edit transaction. PageSaveComplete runs
inside that secondary update, after the derived data updates. It alone
cannot invalidate a coverage seal atomically with the original edit.
RevisionRecordInserted runs in RevisionStore during insertion, but is
not alone proof of complete coverage of all mutations (moves, visibility,
deletion, restore and dependency changes still matter). Avoid designing a
fast path whose validity rests on the post-commit save hook alone.


## Coverage decision and experimental change journal

CI run 47506524288, MariaDB 11.8, 30 measured repetitions per case:

| Median (ms) | FR | EN |
| --- | ---: | ---: |
| Full source anti-join | 66.8423 | 20.9847 |
| All three structural checks | 113.8292 | 36.3140 |
| Full source anti-join, trial covering index | 66.8486 | 21.0508 |
| All three checks, trial covering index | 117.4806 | 37.1606 |

These are synthetic same-scale measurements, not live render latency.
Do not add the covering index; keep exhaustive checks for audit/recovery.
A per-render full scan would remove the intended traversal benefit.

The experimental third table wk_argument_graph_change holds a single
generation control row (-1, empty title, zero page ID) and pending changed
identities keyed by namespace, title and page ID. A single global record
(-2, empty title, zero page ID) means complete revalidation. This is not a
second copy of the graph; it coalesces outstanding work. Repeated changes
advance the generation; renames record both names, and title reuse must
retain both page IDs. An acknowledgement uses the exact observed generation
and belongs in the same transaction as the successful repair. A failed
transaction leaves the pending entry intact. A short compare-and-set
checkpoint is possible only for the unchanged generation and empty queue;
a checkpoint also records an expiry and contract fingerprint.

The journal is dormant and not a production certificate. Its test fixture
invokes record() explicitly in the source transaction, using real MediaWiki
SQL and an independent MariaDB observer; this is NOT evidence that all
MediaWiki mutations currently call it. The source and graph reader must
eventually share a consistent primary snapshot, and checkpoint publication
must follow actual validation, not just a drained queue. An epoch alone does
not validate anonymous visibility, dependencies or dynamic parser inputs.
No new runtime hooks, schema updater registration or configuration are added.

Core hook audit (MediaWiki 1.43.12):
- RevisionFromEditComplete is inside PageUpdater's main atomic section for
  ordinary edits; PageMoveCompleting is explicitly pre-commit.
- ArticleRevisionVisibilitySet is called by RevDelRevisionList's
  doPostCommitUpdates, scheduled in RevDelList after the visibility changes.
  PageSaveComplete is also deferred. These cannot be the sole invalidation
  mechanism.
- Import, merge, deletion/undeletion, template changes, slot changes and
  alternative write paths require separate coverage proofs. In particular,
  a successful journal transaction test must not be mistaken for proof of
  hook coverage. A narrowly scoped database-side capture experiment may
  close the atomicity gaps, but requires verification of database privileges,
  maintenance compatibility and write costs. Do not install triggers or
  patch MediaWiki core in production in this draft.

Next: test actual mutation capture against MW operations and identify every
uncovered path; choose a mechanism compatible with the hosting privileges.
Keep a conservative global invalidation when the affected dependency set
cannot be established. For efficient repairs, reverse lookup of dependency
names and intermediate redirect names must be measured and implemented.


## Real MediaWiki mutation-capture experiment

GraphMutationCapture implements three handlers for RevisionFromEditComplete,
PageMoveCompleting and RevisionUndeleted. They use the actual revision or
move identity, never just a cached title lookup, and the same primary
database connection as the core transaction. All namespaces are included
because transclusions can originate outside the template namespace. A move
records old and new names, including the independent new redirect ID when
present. A restore retains both old and restored page identities if they
differ. The journal requires an active primary transaction.

The test explicitly registers these handlers in its disposable MediaWiki
instance, then exercises PageUpdater, MovePage, DeletePage, UndeletePage and
RevisionDeleter. It checks committed data and the invalidation generation
before running the normal deferred updates, with an independent MariaDB
connection where available. It intentionally includes negative controls:
real deletion and revision metadata suppression currently lack a capture
in these three handlers. A still-matching *synthetic* checkpoint after
either operation demonstrates why this implementation is not sufficient
for production. It is not a runtime reader or permission decision.

No production hook registration, SQL trigger, schema updater registration,
or new configuration is shipped by this increment. Import and history
merge, alternative mutation paths, dependencies and consistent reading
remain unproven. Do not remove the SMW fallback or activate a checkpoint
on the basis of these tests alone.


## Complementary MariaDB capture experiment

Run 47578189917 confirmed all eight hook-covered operations on SQLite,
including the two expected negative controls. Its MariaDB fixture stopped
during the first redirect-producing move with error 1020 in core's
ChangeTagsStore::updateTags pre-commit count update for mw-new-redirect.
The test's bare schema omitted initial software-tag definitions; the
fixture now pre-seeds the three redirect tags before the test transactions.
This is a test-only fix to validate, not a production MediaWiki patch.

A second disposable MariaDB run supplements the PHP hooks with two
test-only triggers: AFTER DELETE on page (record the old identity) and
AFTER UPDATE on revision (global revalidation if identity, visibility,
page association or content hash changes). The generation change and the
pending record use the same transaction as the core mutation. Tests verify
real deletion, hiding and restoring revision metadata, plus rollback of
a source deletion and of a visibility change. The original hook-only
negative controls remain intact. The helper is deliberately placed in
tests/, guarded by the randomly named disposable database and private
socket checks; there is no deployable trigger installer.

This experiment does not yet choose triggers for production. It still
does not establish coverage for all slot/content changes, import/merge,
dependency changes, alternate write paths or changing permissions.
A global invalidation for revision updates is conservative and may be
expensive to reconcile; scoped capture and costs must be measured.
TRIGGER privileges and behavior across upgrades/restores and replication
are deployment prerequisites, not assumptions. A trigger failure could
block the originating edit, so availability must also be assessed before
any decision to use this mechanism. No production schema or settings
change, no core modification, and no trigger installation on the hosting
server are part of this draft.


## Import and history mutation follow-up

Run 47578640356 passed the original SQLite and MariaDB hook-only fixtures,
the two-trigger MariaDB complement, and the rollback checks. The initial
software-tag fixture correction resolved the earlier rename failure.

Core inspection at MediaWiki 1.43.12 shows an additional gap:
ImportableOldRevisionImporter::import() calls insertRevisionOn() and only
then updates page_latest. RevisionRecordInserted is called after
RevisionStore's own atomic section and does not guarantee atomicity with
the subsequent page publication, notably in maintenance processes.
RevisionFromEditComplete is not called by this importer. A revision hook
alone is therefore insufficient. The experiment adds page INSERT and
UPDATE capture; UPDATE compares only the listed relevant identity,
current revision, touched, redirect, content model and language fields
(not link-update bookkeeping). It also adds revision DELETE capture to
cover committed partial history removal before the page row disappears.

For an existing revision's metadata or hash change without reassignment,
the complement now records the corresponding page identity when it can
be located, rather than always requesting global revalidation. Unknown
page identity or revision reassignment remains a global change.
ArticleMergeComplete is inside MergeHistory's atomic section and records
both current names/IDs; a missing source or destination falls back to a
global record. A real partial history merge and real no-updates imports
into new/existing pages are exercised. Hook-only import gaps are retained
as negative controls. The new tests also cover rollback of a current
revision deletion before page deletion.

There are now five disposable triggers in this experiment; none are
installed or registered in production. In particular, page_touched
changes during cache invalidation could create many extra journal
entries, and per-revision deletion/merge could serialize on the control
row. The overhead, batch behavior, lock ordering, privileges, and
alternative capture designs still need evaluation. Do not equate this
test coverage with full certification, particularly for direct
slot/content updates, permissions/configuration and dependencies.


## Capture redundancy and write-cost experiment

Run 47579002179 passed the real no-updates imports, partial history merge,
scoped visibility changes and partial revision deletion rollback on the
disposable fixtures. The remaining five-trigger design is deliberately
experimental. The three capture configurations now have functional tests:
hooks alone (with its explicit negative controls), SQL complement plus
hooks, and SQL alone. In SQL-only mode a history reassignment must record
the global marker; it need not also reproduce the hook's two local keys.

The MariaDB write-cost fixture measures baseline, hooks, SQL-only and hybrid
on fresh synthetic databases with the same core schema and workload. For
each mode it performs 80 real creations and 80 real edits (10 warmups each),
with save-call and post-deferred-update timings, pending queue sizes and
generation advances. This is not a full Wikidebates/SMW save benchmark.
It also times committed SQL batches of 1,000 touched timestamps,
link-update timestamps (negative control), and visibility changes, with
12 measured iterations after two warmups. This deliberately distinguishes
capture cost from the as-yet unimplemented reconciliation cost. The raw
bulk fixture has no slot content and is never read as wiki content.

A separate two-connection probe holds a write to one page open and observes
a concurrent update of a different page. With generation-row capture those
otherwise independent writes can contend; the probe reports readiness
before the first commit and validates both pending identities, not actual
site throughput. All modes include the same dormant journal table.
The benchmark does not establish optimal concurrency, lock ordering,
complete capture of slots/content or authorization changes, or the real
overhead on the hosting server. No trigger installer or runtime hook is
introduced. Use the results to decide whether redundant capture is useful,
and whether a less contended publication protocol is needed.


## Write results and decentralized journal trial

Run 47579585220 passed all three workflows and the SQL-only mutation
fixture. The latter covers the tested operations without redundant PHP
capture; this is not a proof of all mutation paths.

Median milliseconds, synthetic MediaWiki/MariaDB 11.8.10, PHP 8.4.28:

| Mode | Create including deferred | Edit including deferred | 1000 touched | 1000 links-updated | 1000 visibility |
| --- | ---: | ---: | ---: | ---: | ---: |
| Baseline | 8.3793 | 8.0115 | 1.5546 | 1.5486 | 1.4833 |
| Hooks | 8.6407 | 8.6727 | 1.5764 | 1.5610 | 1.5096 |
| SQL | 8.6495 | 8.1554 | 23.0351 | 4.3083 | 31.8216 |
| Hybrid | 9.1704 | 8.3839 | 23.1656 | 4.3044 | 31.8805 |

SQL-only and hybrid blocked a second independent page mutation during
the held-transaction contention probe. The hook-only bulk probe does not
exercise its control-row lock, so it is not evidence that hooked saves
avoid contention. Ordinary save costs exclude SMW and repair costs.

The next trial reuses the journal table in disposable tests, adding a
16-byte token for each dirty identity. The SQL capture updates only that
identity, not the global generation. A fresh UUID token prevents an old
worker from deleting a later observation, including after the row was
deleted/reinserted. The control generation becomes a repair epoch:
successful token-conditional acknowledgement must share the graph repair
transaction and advances the epoch, invalidating the old checkpoint.
A checkpoint CAS verifies the repair epoch and an empty pending queue
using locking current reads. A reader must use both the matching
checkpoint and NOT EXISTS pending in a single consistent primary
snapshot shared with graph rows. A matching checkpoint alone is unsafe.
Even an empty queue after repair does not authorize an old checkpoint.

The fixture tests rollback, visibility of the dirty veto in an independent
connection, repeatable-read snapshot consistency, stale acknowledgements,
ABA, repair epoch publication, and held transactions on different page
identities. The additional dirty-sql write mode measures the same workloads.
This is a test-only design, not a new installed table or runtime reader.
It still serializes short repair/publication transactions and same-identity
mutations, and a global dirty key can contend. The real repair protocol,
source/dependency validation, lock order, fail-closed read boundary,
non-SQL inputs and privilege/upgrade handling remain to be designed and
tested. The synthetic checkpoint function does not validate any graph.


## Decentralized journal decision and targeted staging

Run 47580344440 passed the decentralized token and transaction tests.
Median milliseconds (same-run synthetic comparison):

| Mode | Create including deferred | Edit including deferred | 1000 touched | 1000 visibility |
| --- | ---: | ---: | ---: | ---: |
| Baseline | 12.1001 | 12.2939 | 2.4334 | 2.3432 |
| Central SQL | 13.6583 | 12.3871 | 71.8278 | 94.4809 |
| Dirty SQL | 12.2383 | 13.4729 | 19.1001 | 46.8810 |

The dirty SQL mode also allowed the second independent page update to
complete before the first transaction committed. Select the decentralized
journal as the working design; do not treat these non-randomized synthetic
benchmarks as actual production throughput. The dirty token DDL and
triggers are still confined to the disposable test helper.

GraphRepairScope now identifies staged sources to revisit for a bounded
journal batch. It retains old IDs and consults current names/IDs to account
for rename, deletion and title reuse. It scans compact stored source
dependencies and direct/redirected target observations once per batch,
including missing names and intermediate redirect identities. It does not
use pagelinks or templatelinks as the authoritative reverse index. The scans
are background-only and bounded (100000 states and 250000 edge rows);
an invalid observation, unknown/global change or scan budget requires
full audit. No extra SQL dependency table is introduced. This is a
candidate scope; it cannot detect dependencies that were never observed.

The existing AuditArgumentGraph command accepts --pending (read-only by
default), --pending-limit (1..500 identities, default 100) and --limit
(maximum sources inspected, default 100 in this mode). Explicit --write
refreshes these candidates using the existing per-source transactional
staging service. It commits planning before inspection and each source
before proceeding; it does not hold a batch of locks during parsing.
It reports aggregate counts, a truncated-scope flag and any full-audit
requirement. This mode NEVER acknowledges journal entries or publishes a
checkpoint, even after a successful staging pass: the complete repair
protocol, capture of all inputs and authoritative source classification
are still missing. Repeated bounded runs may revisit the same entries.
No automatic maintenance job, new setting or production trigger is added.
Tests exercise real staged projections in both languages and synthetic
missing-template, intermediate-redirect, rename, name-reuse and corrupt
observation cases on the actual SQLite and MariaDB schemas.


## Native traversal of candidate rows

GraphTraversal implements a single indexed direct-neighbor statement and
one recursive CTE plus deterministic PHP BFS for complete candidate
walks in either direction. The recursive set contains only IDs and uses
UNION (distinct), so cycles do not generate unbounded path enumeration.
The outer query returns all resolved outgoing edges in the chosen
direction, including an endpoint not present in the recursive set.
Missing/invalid state, an invalid resolved edge, an incomplete closure,
or a row-budget overflow returns unavailable instead of partial paths.
SQL errors propagate. The diagnostic row budget is 100000 returned
rows, not a bound on SQL work. Runtime query time limits, the read
snapshot/permission boundary and fallback are separate future work.

Direct neighbors are distinct within each of the four roles, preserving
the fact that a parent can appear in both roles. Raw occurrence order
remains in the stored edges. The upward walk reports all reachable
debates and shortest distances, then chooses a shortest path for every
root at most three edges away; if none is nearby it chooses the nearest
root, breaking a distance tie by canonical title text (spaces rather
than DB-key underscores). BFS chooses equal-length paths by ascending
numeric neighbor ID. The output root order is numeric ID; neither this
order nor the equal-length path tie is claimed identical to SMW's
first-seen order. A debate subject has a zero-distance path to itself.
Cycle membership means a nonempty return path to the subject, not merely
a cycle somewhere in its ancestry. Unresolved target rows are retained
in storage and not traversed as resolved edges.

Tests run against both real MW database adapters, with an independent
repeated-edge-relaxation oracle for all bidirectional distances, direct
roles and cycle membership in a fixed-seed synthetic graph. Explicit
fixtures cover nearby/deep roots, canonical title ties, alternate paths,
duplicates, red links, missing state, invalid roles and row-budget
failure. These are diagnostics, not a live graph equivalence or
certification test. The result always has authoritative=false; an empty
result cannot authorize a negative parent lookup in the live renderer.
No SMW consumer is changed, and no new configuration or schema activation
is introduced.


## Explicit cold-projection staging

The cache-only default is unchanged. AuditArgumentGraph now accepts
--parse-missing with an explicit --limit of at most 500 pages (also in
--pending mode). When a current cached candidate is unavailable, the
staging reader uses the existing ArgumentMapProjection private parser
on the current anonymous public wikitext revision. It uses the same
source, transclusion and target checks as the cache-hit path, checks
cache safety/expiry and conservatively rejects exhausted core parser
limits. It reports the observation origin. Neither ParserCache nor
the compact WAN map cache is populated by the staging reader.

The detailed output inspector distinguishes no native call from
multiple native calls without changing ArgumentMapProjection::fromOutput
for its existing callers. Missing, nested and ambiguous projections
remain unavailable, not certified empty state. A genuine zero-edge
argument still has a candidate state. No-call pages are not yet
classified as authoritative negatives, and parser limits, dynamic
functions, permission/configuration changes, and input completeness
still require a separate validation contract.

The private parser intercepts argument/debate render functions and
nested argument maps, so no native semantic annotations or native
parent queries are produced by those callbacks. It never schedules a
LinksUpdate or explicitly writes SMW data. Other installed parser hooks
and parser functions can still execute normally; do not describe the
opt-in as an unconditional guarantee of zero side effects for arbitrary
extensions or wikitext. The existing map cache full-stack lifecycle tests
cover its native-only SMW contract; the new isolated staging tests run
without SMW and test actual current native projection expansion, graph
writes only when requested, cache nonpublication, dependency changes,
ambiguous/no-call outputs and hidden-source rejection in both languages.
No runtime integration or automatic parsing of the whole wiki is added.


## Negative source observations and repeated transclusions

Run 47582116855 failed on the repeated identical empty-argument template
fixture. Core MW 1.43.12 PPTemplateFrame_Hash::cachedExpand caches an
empty-argument template's expanded text. A second occurrence could reuse
that text without executing the private projection callback again.
The private native callbacks now mark their PPFrame volatile, which
propagates through ancestor frames and prevents that expansion-cache reuse.
This does not change ordinary native article callbacks or whole-page cache
TTL. Graph capture additionally refuses a cached candidate with multiple
recognizable direct native wrappers. That check is conservative, not a
general proof about nested/dynamic invocations in historical cache entries.

The new nonargument-candidate state (kind 0, distinct status) represents
an observed absence of a native render invocation in a fresh private
parse. It is not inferred from a missing cache entry or absent extension
data in a historical ParserOutput. It requires current public source,
valid expiry and cache options, core expansion-limit reports below their
limits, current transclusion observations and no obvious expected native
wrapper or legacy parser warning. It is still an observation, not proof
of complete parser inputs or a final classification of a live page.
The graph store retains an explicit negative state with no edges, including
the transclusion fingerprints; targeted planning revisits it if a missing
template is created or an existing dependency changes. Traversal rejects
kind 0 as a subject or resolved argument endpoint. The structural coverage
diagnostic accepts the distinct state only with the empty edge digest and
no outgoing rows. It never certifies global coverage.

Tests cover the original repeated identical transclusion failure, plain
and templated negative observations, creation of a missing wrapper,
transitions between negative and positive source kinds, and removal of
obsolete outgoing edges. The existing pinned SMW 7.4.1 map workflow also
runs the graph staging reader against its actual semantic store, checking
stored values before/after explicit staging, queue state and cache
nonpublication. This tests the specific native fixture; arbitrary parser
extensions and semantic syntax still require separate assessment. No new
production caller, schema update, trigger installation or configuration
is introduced.


## Decentralized repair batch integration

All eight workflows for b96400c passed, including the cold/negative
projection and real SMW fixtures. The decentralized token scheme now
has a single staging implementation in GraphChangeJournal and the
experimental schema includes the 16-byte token. The previous centralized
journal and its PHP capture handlers are retained only in tests as
historical controls for the comparative benchmarks. They are no longer
under src/. No migration from a production graph schema is necessary
because these tables have never been registered for production installation.

GraphStore separates candidate preparation from application. Every
explicit graph write (even unchanged-edge state refresh or exclusion)
locks and advances the repair epoch when the journal exists, atomically
invalidating the old checkpoint. This matters even when no dirty
source token is being acknowledged. The control lock is acquired before
source locks; mutations in the selected SQL-only scheme still do not
acquire the control lock. Missing control fails closed.

GraphRepairBatch plans a bounded set (1..100 identities/sources, default
25), prepares current candidates before writer locks, and requires a
fresh primary transaction for apply. The private batch object records
the observed epoch and exact tokens. Apply locks the control row,
rejects a changed epoch, rechecks and replaces every source using
GraphStore, then acknowledges the exact tokens. A failed source or
changed token aborts the entire cancellable atomic section, including
earlier graph writes and acknowledgements. Database errors propagate;
a future worker needs bounded deadlock/lock-timeout retry. New changes
outside the batch remain pending. Large/global/ambiguous scopes are not
silently narrowed and require other handling. No checkpoint is published.

The real FR/EN fixtures exercise red-link creation, staging of both
endpoints, independent MariaDB visibility, outer rollback and retry,
late-token conflict after earlier writes, intervening explicit graph
staging, scope bounds and ambiguous/global gaps. The MariaDB fixture
uses the disposable dirty-token triggers; SQLite uses its real edit
event to record tokens in the source transaction, not comprehensive
SQLite capture. The existing maintenance --pending remains diagnostic
and never acknowledges; only these tests apply a repair batch. This
is a candidate reconciliation protocol, not an authoritative reader.
Complete dependency/input and permissions coverage, initial/full
validation, repair of large scopes, expiry policy, SQL privilege and
trigger compatibility, and live consumer parity are still outstanding.


## Bounded multi-transaction repair of large local scopes

All eight workflows for 8f038a1 passed. A single atomic 25-source batch
is suitable for ordinary edits but not for a shared template with
thousands of dependents. GraphRepairBatch::runCampaign keeps the
complete original local scope and exact tokens in memory, prepares at
most 1..100 source candidates at a time (default 25), and commits each
bounded write transaction before preparing the next. No writer lock is
held across parsing or progress reporting. This method owns primary
commit boundaries and must start in a dedicated maintenance process
outside any caller transaction. A chunk budget (default 1000, max 10000)
bounds a campaign. The previous single-batch interface remains available.

Only the final transaction removes the originally observed tokens.
Intermediate chunks deliberately leave the entire dirty subset pending,
so they cannot open a read fence. The campaign carries forward its own
epoch observed inside each committed write transaction, not a later
unlocked epoch which could belong to another writer. It aborts early if
that epoch or any observed token has changed, and the final exact token
deletes remain the transactional guard. Newly queued unrelated entries
are not acknowledged. An unavailable source, chunk budget, competing
repair or interruption leaves all original tokens pending; previously
committed candidate repairs are not rolled back. A retry plans again
from durable journal/state, with no persisted cursor or unsafe assumption
that an old partial scope is still valid. Repeating work on interruption
is a deliberate tradeoff for avoiding a fourth table or resumable-plan
schema at this stage. Large scopes may still be expensive or starve under
frequent edits, and repair may leave earlier observations expired; no
checkpoint is published.

The real FR/EN fixtures now include a shared template used by seven
argument pages, with actual changed serialized relation lists and
three-source write chunks. They check a forced stop after one commit,
durable pending work, successful replan, a replaced token between
chunks, an intervening explicit graph writer, an unrelated new token
that remains pending, refusal of a caller-owned transaction, and the
global-scope fallback. SQLite and MariaDB use their existing test capture
schemes. Unknown/global changes remain reserved for complete validation;
the large local campaign does not silently acknowledge them. No
automatic job, live command for acknowledgement, trigger installation,
schema registration, runtime graph reader or production activation is
introduced.


## Read-only stored evidence audit

Run 47583920678 passed the real multi-transaction repair fixtures. The
new GraphStoredAudit background validator reads staged states and
ordered edge rows in batches (100 source IDs by default), verifies their
digests using GraphStore's exact normalization, and deduplicates all
observed source, transclusion and target names per batch before using
the existing anonymous-primary visibility guard. It verifies source
revision/touched/fingerprint, dependency IDs/revisions/fingerprints
including missing dependencies, and every stored target identity in
direct rows and redirect traces. Edge roles, positions, normalized raw
titles, terminal IDs and staged endpoint kinds are checked independently
of the digest. Unverified or nonterminating target resolutions are
reported as blockers, not silently counted as absent arguments. Invalid
unresolvable names and known missing targets remain distinct.

The explicit --verify-stored mode of AuditArgumentGraph is read-only,
does not force parsing, never acknowledges pending changes, does not
publish a checkpoint, and reports aggregate counts without page titles
or source content. It scans staged rows with bounded transactions and
uses the existing structural checks from current core page/revision
rows to detect unindexed sources, obsolete state and orphan edges. A
partial scan, expired observation, dirty queue at either endpoint, or
changed repair epoch prevents a clean observations-match report. That
status is deliberately NOT coverage_certified. The batch has bounds on
edge rows and distinct consulted names; exceeding them is a reported gap.
The audit does not prove that the extraction itself captured every parser
input, that a digest is authentic, that every source mutation is
captured, or that the selected SQL-only triggers are installable. It
does not reconstruct redirect paths from original content; it checks
their stored identities/terminal consistency. Reads across batches are
not one atomic snapshot. Global publication must bind a validated
capture/configuration contract and expiry to the journal CAS; live
authorization and cache invalidation remain separate work.

The real bilingual fixtures exercise clean positive and negative states,
red-link creation, a redirected target, stale revision visibility,
corrupt metadata and edge rows (including a recomputed invalid digest),
mismatched target kinds, expiry, unindexed source creation, unverified
targets, partial scan and changes during the scan. No production schema,
trigger, web caller or automatic maintenance is added.


## Exceptional immutable-input changes: quarantine, not local repair

Run 47584432213 passed the stored-evidence audit fixtures. Its revision
identity/fingerprint observations assume immutable revision contents.
MW 1.43.12 RevisionStore caches template slots and SqlBlobStore explicitly
caches immutable blobs by address even with READ_LATEST. Direct SQL
rewrites to slots/content/text can invalidate that assumption without
changing page_latest or page_touched. Re-parsing against an unchanged
revision ID after such an operation is not a sufficient safety measure.

A disposable MariaDB fixture now demonstrates the gap: reassign the
current main slot to another actual saved content row while keeping
the page/current revision identity. The original five triggers miss
the change and the stored-evidence audit may report observations-match.
A fixture-only old fence also continues to match. The fixture restores
the exact original content before installing an additional trial.

The extended quarantine triggers write the existing global dirty token
on exceptional current-slot insert/update/delete, current-revision
reinsertion or immutable metadata rewrite, content/text/model/role
UPDATE or DELETE, and restriction changes. They use the existing
16-byte token and source transaction; no new table is added. Normal
new revision, slot, content and blob insertion should not take the
global path. The current-slot predicate uses the revision primary key
and checks page_latest. The trial is conservative (historical or
unreferenced content deletion also triggers global quarantine).
Targeted repair refuses this marker: do NOT automatically clear it
after a cache-backed parse or assume source IDs prove new bytes. A
future recovery procedure needs a safe cache/content/configuration
boundary and full rebuild. Tests cover actual old capture failure,
commit/rollback, independent observer, exceptional mutation probes
and normal saves. These extra triggers are never installed outside
disposable tests. Their overhead and uncommon operation lock order
are not yet measured. Concurrent slot publication, external blob
stores, parser functions that consult non-template inputs, semantic
queries, time-based data, extensions and authorization changes remain
outside any claim of complete capture. In particular the trial is not
a recommendation to install sixteen additional triggers on production.


## Reviewed real relation-model contract (2026-12-06)

The operator's targeted input audit (121 names, 96 current public
wikitext sources, 25 still missing on en) contained the expected old
identities/hashes from the preceding export; the reported current source
bytes matched their SHA-256 digests. Seventeen existing
sources had a changed revision (16 fr, 1 en), but all twelve relation
model definitions (six per wiki) remained byte-identical. Their
transcluded bodies are direct native argument/debate parameter
forwarders and three-field page/label/warnings serializers. No #ask,
#if or other dynamic function occurs in those transcluded bodies.
Other observed templates mainly serialize bibliography, quotations and
related material; main-namespace dependencies and arbitrary content
can still have other effects. The previous export's literal and native
observations agreed on ordered (role, position, normalized target)
for all 25,466 pages with both observations (17,638 fr and 7,828 en).
This evidence is historical and not an atomic current inventory.

GraphLiteralEvidence recognizes the reviewed structural shape without
hard-coding site revision IDs or whole-source hashes. The explicit
--verify-model-contract mode works without graph tables and checks
current primary public definitions, rejecting unknown/redirected models,
changed relation forwarding, dynamic output, duplicate keys and
potentially ambiguous inclusion boundaries. Documentation-only changes
within the recognized shape are allowed. --verify-stored
--literal-evidence independently compares recognized literal relation
lists with actual stored typed rows, in addition to the existing
identity/digest audit. It rechecks the model observations at the end.
The literal witness uses the same native serialized-data decoder and
map field normalization, not the display-label fallback of the editor's
attachment helper. It preserves order and duplicates and does not infer
unknown lists to be empty. It is intentionally more restrictive than
the earlier inventory study and reports unsupported sources separately.
Nonliteral or unknown pages do NOT imply a negative observation.

This narrows the verification problem to the actual WikiDebates data
contract. It is NOT a proof of all parser inputs or of absence of
additional calls in other fields, and does not replace projection
capture, target resolution, source visibility checks or global
certification. No new configuration, schema or runtime hook is added.


The real stored-audit fixtures now use the reviewed model structures
and exercise the optional witness on both database adapters: deleting
a final red-link occurrence and recomputing its digest can leave the
ordinary evidence audit clean but must fail the literal comparison.
The tests also check current-model verification and changes during the
scan. The 12 actual supplied model bodies matched the structural
recognizer's grammar in an offline check of the operator archive;
the new PHP/MediaWiki CI runs remain the executable integration test.


## One-statement graph read fence (experimental)

The literal witness and both adapter fixtures passed workflow
47671995525. A standalone matchesFence() followed by traversal would
allow source mutations or a repair commit between the two statements.
The optional contract/time arguments of GraphTraversal::direct and
::walk now use the same validated EXISTS predicate as matchesFence,
in the direct lookup's WHERE clause and the recursive CTE's anchor
respectively. A closed gate returns unavailable with no graph payload;
it is not a successful empty inverse lookup. A matching gate leaves
the traversal result unchanged except for fence_matched=true. It never
sets authoritative=true. All publications remain synthetic tests.

The full bidirectional fixture compares fenced and unfenced direct and
recursive results for every synthetic node, and tests wrong/expired
contracts, absent versus isolated subjects, dirty tokens, rollback and
checkpoint invalidation on acknowledgement. The MariaDB fixture uses a
real second connection and disposable page trigger to distinguish an
uncommitted source update, a rolled-back update, an old repeatable-read
snapshot, and a fresh snapshot after commit. A statement is internally
consistent, not necessarily fresh: a future runtime caller must acquire
an appropriate primary snapshot and respect source revision/permissions
and output cache invalidation. Do not turn fence_matched into an
authorization or a production readiness flag.

The existing cardinality benchmark includes 30 repeated reads of a
synthetic isolated argument with/without this fence, for direct and
recursive lookup, after warmup. These measure fixed overhead with full
table cardinalities, not total HTTP latency or large connected graph
performance. No per-request full coverage scan is introduced.

The unresolved publication problem is distinct: the current repair
epoch deliberately invalidates the old checkpoint for every staged
write. An eventual incremental certification protocol must retain a
verified baseline only when all changes since it are covered by the
capture contract and the complete affected scope has been validated.
It must not renew old expiry or silently clear global quarantine.
Initial/full verification, deployment/configuration binding, source
freshness, unresolved/dynamic input classification, and a safe
incremental renewal protocol still need to be established. No new
production caller, schema, parameter, trigger installer or automatic
job is introduced.


## First bounded incremental checkpoint experiment

Run 47672286681 stopped on SQLite because the raw query result's
fetchRow() is an array rather than the object returned by the query
builder. matchesFence now normalizes the raw row; this regression
prevented the MariaDB read-fence benchmark from running.

Historical only (test-only entry retired; the ordinary repair and identical renewal tests remain, and the reviewed editorial carry-forward still uses its own guards).

GraphRepairBatch::applyWithExperimentalRenewal is test-only. It reads
an existing matching, unexpired experimental baseline under the
control lock before the first graph write. It deliberately supports
only a complete single batch of at most 25 positive FR/EN sources,
main-namespace changes and no observed transclusion fanout. It applies
the same normal candidate writes, then checks the actual current six
model definitions and independently audits the new stored identities,
edge rows and literal witnesses for every affected source. An
unsupported/dynamic/negative/excluded source, missing baseline,
expired or mismatched contract does not renew anything. The usual
candidate reconciliation still commits if its exact-token checks
succeed. A superseded token or source failure still aborts the whole
transaction.

After all exact acknowledgements, publication uses the existing locked
checkpoint CAS, and requires no remaining pending identities. The new
deadline is the minimum of the original deadline and the new local
observations' expiry: repeated repairs cannot extend the original
validation lifetime. A newly queued unrelated change can prevent
renewal; the remaining work is kept and a later normal drain does
not issue a new baseline. The normal stage/repair/campaign paths
continue to invalidate the checkpoint and never renew it. No extra
table, setting, automatic worker or live reader is introduced.

The actual bilingual integration fixture tests red-link creation,
repeated repair, exact preservation of expiry, visibility on a second
MariaDB connection, rollback of the complete graph/acknowledgement/
checkpoint transaction, newly pending identities, wrong/expired
contracts, unsupported literal witnesses and shared-template changes.
The baseline is still synthetic, even when the fixture's initial
stored audit matches. The experiment is conditional on complete
capture, correct initial coverage, and a complete affected scope;
none is established merely by a matching checkpoint. In particular
the scope planner still scans stored dependency/edge observations;
the local evidence audit avoids a whole-wiki content revalidation
but this is not yet a measured incremental runtime speedup.


## Measured read-fence overhead and recursive join-plan trial

Workflow 47672592578 passed the one-statement read fence and bounded
incremental-renewal tests on SQLite and MariaDB, with both wiki languages
for renewal. The synthetic cardinality fixture reported these MariaDB
median times (30 repetitions, milliseconds):

| Operation | FR without / with fence | EN without / with fence |
| --- | ---: | ---: |
| Isolated direct read | 0.0816 / 0.1253 | 0.0589 / 0.0848 |
| Isolated recursive walk | 3.6171 / 3.6784 | 1.2843 / 1.3218 |

The fixed gate overhead is small (0.0259–0.0613 ms), but the absolute
recursive time scales suspiciously with total table cardinality, even
for an isolated source. This suggests an optimizer-selected broad edge
scan rather than indexed frontier probes; the measured runs did not
record EXPLAIN, so the cause is not yet demonstrated.

The draft MariaDB walk now explicitly puts reachable IDs first in its
recursive term (STRAIGHT_JOIN), uses the existing child-parent reverse
index upward and the existing primary key downward (FORCE INDEX), and
drops the redundant child-is-not-null range predicate for upward
traversal only. SQLite retains its previous query. The outer edge join
uses the same direction-specific index. Neither the recursive UNION,
row budget, gate, returned edges, invalid-edge detection nor PHP BFS
changes. No additional index or persistent configuration is added.

The old SQL plan remains available only through the diagnostic
legacyPlan argument for direct paired comparison. explainWalk obtains
EXPLAIN from the exact query generator. The real adapter traversal
fixture checks both versions against the existing independent oracle
and compares their entire payload, including gated reads. The
cardinality fixture now measures isolated and four-node chain traversals
in both directions with/without the fence, alternates legacy and
frontier-first variants across 30 measured pairs after four warmup
pairs, and saves each EXPLAIN alongside median/p95/max. These synthetic
fixtures are not full-wiki performance evidence. Keep or revise this
draft optimization according to the actual query plans and timings;
do not assume that forcing an index is universally beneficial on
large connected components. No new runtime caller, publication or
production activation is introduced.


## Read-fence trial results and incremental baseline retention

Workflow 47673096803 passed all graph fixtures on SQLite and MariaDB.
In the paired MariaDB trial, the English synthetic isolated upward
gated walk fell from 2.6510 to 0.3358 ms median, and its four-node
upward chain from 5.8447 to 0.4429 ms. EXPLAIN shows a full outer edge
scan (estimated 8,923 rows) for the old plan and an indexed lookup for
the new one. The French optimizer already chose indexed joins in the
paired trial (gated chain 0.3573 vs 0.3473 ms). Retain the frontier-first
plan; larger connected components still need measurement.

Previously any remaining ordinary dirty token after a fully audited
local batch destroyed the baseline, so two overlapping ordinary edits
could unnecessarily require a new global audit. The experimental
renewal now carries the bounded baseline through multiple separately
validated batches. The same checkpoint field represents a retained
baseline, not a readable graph, whenever the journal is nonempty.
The read predicate is unchanged: EVERY fenced read must still see an
empty dirty journal in the same SQL statement. Exact-token deletion,
repair epoch and the original minimum expiry are unchanged. Only the
explicit experimental renewal path can retain a baseline; normal
staging or unverified reconciliation clears it.

Initial checkpoint publication still requires an empty queue. The
continuation method uses a locking pending observation and rejects
a global/negative namespace marker even if other tokens coexist. A
superseded token aborts the repair; unsupported scope, evidence failure,
expiry or contract mismatch cannot carry a baseline. No first baseline
is created by a local repair. A retained deadline may only shorten.
This is conditional on complete initial coverage and mutation capture;
no actual production certificate is introduced.

The renewal fixture adds a real unrelated argument creation after
planning, a two-identity queue processed one identity at a time,
non-renewing repair as a negative control, and late global quarantine
alongside an ordinary token. It checks the dirty veto after commit and
on a separate MariaDB connection, and exact original expiry. The
25-source bound, positive literal witness requirement, and refusal
of shared-template scopes remain deliberate. No extra table, parameter,
runtime reader or automatic worker is added.


## Initial validation evidence: independently check redirect paths

Workflow 47674164589 passed the graph staging workflow with the
incremental baseline retention tests on both adapters and languages.
The previous stored audit checked the public identities of every
redirect observation, the terminal kind, and the edge digest, but
did not establish that the redirect source actually pointed to the
next recorded title. A forged terminal with a valid current identity
or a genuinely missing title could therefore appear coherent, even
with the literal initial-target witness.

GraphStoredAudit now reads the main-slot content of each observed
public redirect revision, checks the actual normalized local
destination against the next recorded hop, and memoizes the result
per revision within each bounded batch. This uses core's wikitext
redirect recognition, not a reparse, redirect-table lookup or cached
title redirect. It inherits the immutable-input/capture precondition:
exceptional in-place content mutation must still quarantine the graph.
The same audit runs during local incremental renewal. The number of
redirect revisions checked (summed over batches, not globally unique)
is reported. Missing terminals are supported; uncertain/nonterminating
resolutions continue to block validation.

The literal audit also reports the number of sources without agreement
and the kind breakdown for those with an observed but non-agreeing
witness. A structurally clean audit does NOT make these sources
verified. In particular a nonargument candidate remains an observation
from private parsing, not an independent proof of absence. Sources
whose witness could not even be attempted are included in the total
without agreement, but not the breakdown. These counts help target
the remaining validation work rather than silently treating unknown
literal inputs as covered.

The tests use a genuine redirect to a real argument, then replace its
stored terminal with an actually missing title and recompute the
edge hash. All original literal fields remain the same. The new
path witness must reject this corruption; a genuine redirect to a
missing title must pass. These changes do not publish a baseline,
add schema/configuration, or enable any runtime consumer.

Before initial publication a full protocol must still bind the
actual capture implementation, deployment/configuration and anonymous
permission policy to the audited evidence and the repair epoch.
Unsupported positive and negative parser inputs must be explicitly
accounted for, exceptional immutable-input changes must remain
quarantined, and no competing write or pending token may be missed
between the scan and the final locked publication. Do not equate
observations-match with coverage_certified.


## Repeatable-read rename/revision race experiment

Run 47674456091 passed the independent redirect-path audit and all
renewal fixtures on both SQL adapters in both languages.

A revision trigger resolves the affected page ID to a namespace/title
with a SELECT in the originating transaction. Under repeatable-read a
long-lived snapshot can predate a rename; using its name as the sole
repair key would be unsafe. The dirty identity already includes the
stable page ID. The scope planner reads both the journal names and the
current core page rows by ID and by name, then matches stored source,
dependency, direct target and redirect observations against the union.

Extend the disposable MariaDB dirty-journal fixture with an explicit
repeatable-read snapshot on one connection, a committed page-table
rename on a second connection, and fixture-only exact acknowledgement
of BOTH move tokens before the first transaction changes revision
visibility and commits. This isolates a late revision token after the
rename has already been reconciled, rather than accidentally relying
on outstanding move tokens. The test records the actual captured title
and verifies that the stable ID recovers a current-name-only dependency
and a resolved parent. A forced stale-name input exercises the planner
even if the server uses a current read in its trigger. An additional
rollback probe covers actual revision deletion. The paired adapter
scope test also covers simultaneous reuse of the old title.

The rename here is a direct SQL interleaving on synthetic page/revision
rows, not another end-to-end MovePage test; the existing real operation
fixture separately covers MovePage and RevisionDeleter. The synthetic
checkpoint publications in this race test are not validation of the
graph data. No trigger change is proposed until the observed behavior
requires one. In particular do not introduce a page-row locking lookup
inside a revision trigger merely to obtain a fresher name: that could
change the edit lock order and increase deadlock risk. No production
schema, configuration, consumer or worker is added.


## Rename-race diagnostic and scope-planning benchmark

Workflow 47674734646 passed SQLite but the MariaDB dirty-journal race
stopped at "Late revision mutation closes newly published baseline".
This is not a successful concurrency proof. The first fixture did not
record the affected-row count, the actual revision state or the token
at the failed boundary. The revised test explicitly seeds public
revision metadata, first checks a rollback-only revision mutation
without a rename, then measures the actual late mutation, writer
token and fresh autocommit observer before and after commit. All
original safety assertions remain; a missing capture is a failure, not
an accepted outcome. Do not select a trigger fix before establishing
which boundary failed.

The existing FR/EN cardinality fixture now also measures the actual
GraphRepairScope::plan implementation, including the SQL reads and
PHP validation of the complete stored observation set. Cases cover
one unreferenced identity, one ordinary source, 25 simultaneous
sources, a previously missing destination, an intermediate redirect
and a shared template affecting the whole synthetic inventory. Every
measured call must return the independently computed complete source
ID set. Report median/p95/max, number of identities, affected sources,
scanned states/edges/traces and PHP peak-memory increase for one
additional isolated measurement. MariaDB uses 30 measured repetitions
after four warmups; SQLite uses its small fixture. The extra two
edge rows are removed before the later read-fence measurements.

These are scope-planning costs, not parsing/reindexing times or a
production latency claim. The existing synthetic cardinalities match
the historical export but there are only two dependency observations
per state, one synthetic redirect trace, and no real wiki content.
The shared-template case is a worst-case fanout on these inputs.
No new index, schema, runtime optimization or fourth table is chosen
before these measurements. Actual dependency distributions and the
cost of applying the affected repairs still need measurement.


## Scope cost measured; distinguish failed SQL from missed capture

Workflow 47675049840 ran all twelve 30-repetition MariaDB planning
benchmarks before the late revision race failed. The complete bounded
planner gives these median costs in milliseconds:

| Scenario | FR | EN |
| --- | ---: | ---: |
| Unreferenced identity | 183.9078 | 60.7565 |
| Ordinary source | 188.8709 | 60.9878 |
| 25 identities | 184.9660 | 61.3905 |
| Missing target | 184.2517 | 61.1442 |
| Intermediate redirect | 188.2495 | 61.0451 |
| Shared template | 196.4402 | 63.5140 |

Ordinary incremental planning increases PHP peak memory by about
10.15 MB / 3.34 MB, respectively. All measured source sets matched
their independent expected sets. This is synthetic cardinality
evidence with two dependencies per source; actual dependency
distributions, parsing and applying repairs are not measured here.
The almost fixed scan cost supports batching ordinary identities in
maintenance instead of adding a fourth table or scanning per edit.
Actual production measurements still need to inform any optimization.

The ordinary pre-rename revision-visibility probe succeeded, with a
dirty token inside the writer and unchanged state on the independent
observer. The late UPDATE instead reported affected_rows=-1, with
unchanged revision and no token. The result is a failed SQL statement,
not evidence of an uncaptured committed mutation. The test did not
capture mysqli errno before further queries overwrote its diagnostics.

The revised race fixture records SQL success, affected rows, errno,
SQLSTATE and message immediately (including strict-reporting
exceptions). Only recognized transient engine conflicts (1020, 1205,
1213) permit a complete transaction rollback and fresh transaction
retry. Unknown SQL errors and no-op updates still fail. If a
recognized conflict occurs, the independent observer must see
unchanged metadata and an empty journal, rollback must preserve
the baseline, and the fresh retry MUST actually change the revision,
create a token, veto the gate on commit and recover the same scope.
The explicit stale-name planner test is retained independently.

This is not a production retry policy, a trigger fix or an assertion
that these conflicts are acceptable for normal editing. Record the
actual SQL error and retry outcome before choosing any change to the
capture or lock order. No publication or deployment is introduced.


## Shared contract with cycle prevention (#310)

References: PR #310 comments 7460337703 and 7460603584; PR #308
comment 7460604120. Keep #310 frozen on its tested literal guard,
transaction integration and localized user-visible errors. #308 owns
complete graph extraction, invalidation, dependency resolution and the
shared reachability/read-proof boundary. No second edit hook, cycle
guard, schema or configuration switch is introduced here.

The FR offline direction benchmark used the stable repaired snapshot:
24,097 arguments, 24,078 distinct resolved directed edges and 100
unresolved/missing occurrences. On 2,000 deliberately large-child
proposals, adaptive bidirectional search reduced median expansions
from 589 to 5; 1,933 safe pairs accepted, 58 cycles found, 9 unverified.
This is operation-count evidence, not SQL latency. A reverse lookup
must prove incoming coverage, not just validate rows it found.

The proposed shared reachability result must distinguish a proved path,
a complete negative result and an unavailable/incomplete result.
Even a clean experimental checkpoint and a complete negative result on
resolved staged IDs are not a cycle verdict today. Before the consumer
can rely on negative reachability:
- establish initial complete source, dependency, parser/configuration,
  permission, capture and expiry coverage; prove equivalence (or a
  conservative superset) to the literal guard, including red links,
  intermediate aliases, ambiguous/hidden/nonliteral sources and
  pending or exceptional changes;
- evaluate a prospective operation against its actual post-mutation
  relation and name-resolution overlay (old/new names, retained or
  replaced redirect, missing title activation, namespace transitions,
  actual selected archive/current revision, visibility, import
  publication; historical-only changes are distinct);
- bind the final check to the original native transaction and prevent
  a conflicting incoming-edge phantom or stale proof from allowing a
  cycle before commit; maintain the graph atomically or durably veto
  its authority as part of the same transaction;
- compare indexed adaptive traversal against an independent exhaustive
  oracle, measure representative large components, and preserve the
  existing conservative literal fallback when the native result is
  unavailable. Never interpret budget exhaustion as absence of a path;
- test reciprocal edits, outside-source incoming phantoms, move,
  restore and import interleavings on both languages and target
  MariaDB settings, including rollback, exact mutation and recovery.

MW 1.43 TitleMove and PageUndelete preflight status vetoes precede their
atomic sections; later notifications are not ordinary veto boundaries.
ImportableOldRevisionImporter writes revisions/current pointers
without MultiContentSave. A post-commit dirty token protects readers but
does not prevent a cycle in the just-committed mutation. #310 owns the
future user-facing checks at those native boundaries; do not broaden
its runtime hooks as part of this staging trial.

Workflow 47675408533 confirmed the late revision race error: MariaDB
1020 on the journal, followed by complete rollback, successful retry
and repair scope [1,2,3]. #310 independently reproduced 1020 with
innodb_snapshot_isolation ON. This demonstrates safe rejection in the
tested race, not a graceful production retry mechanism.

### Test-only write-fence trial

The decentralized journal intentionally avoids a common control lock
for ordinary source writes. Locking only its control row cannot
exclude a newly inserted dirty identity; nor does a nonlocking fenced
read from an old repeatable-read snapshot guarantee freshness.
The new disposable MariaDB fixture tries a conservative alternative
without a fourth table: compare the proof's repair epoch with a
current locking read of the checkpoint, then lock both non-control
primary-key ranges (namespace < -1 and namespace >= 0), including
empty gaps, until rollback/commit. Under REPEATABLE-READ with InnoDB,
a covered ordinary or global mutation must insert a token in those
ranges, and a repair must acquire the control lock. The proof holder
must use the same transaction that publishes its mutation.

The trial checks both innodb_snapshot_isolation settings, asynchronous
ordinary page mutation and global restriction-change insertion waiting
on empty journal gaps, reciprocal synthetic proposals against the
same original snapshot, exact current-revision publication and dirty
veto, refusal of the second old proof while dirty, refusal of an old
proof after fixture reconciliation/republication, and rollback.
The tiny synthetic fixture uses a direct reverse edge lookup, then
the existing GraphTraversal::walk for the repaired graph. It does not
duplicate the literal guard or implement native operation overlays.
The fixture publication is not a real validation certificate.

This deliberately broad lock is a correctness experiment, NOT an
installation recommendation. It temporarily blocks even unrelated
captured writes and can introduce lock-order conflicts with core
page/revision locks. We must measure that cost, including simultaneous
contenders, and consider a narrower or synchronous mutation protocol
before choosing any production write fence. A dirty queue must remain
a veto rather than a blanket reason to reject otherwise legitimate
edits: fallback and native transaction integration are essential.
Do not declare #308 ready for #310 on the basis of this experiment
alone. No runtime code, production triggers, configuration, merges
or deployment are added by this step.


## Shared adaptive reachability: resolved-graph experiment

Run 47675882293 passed all eight workflows for 7d30a0e. The trial
write fence blocked both ordinary and exceptional dirty insertions
while held; stale proofs were rejected as dirty/changed with
innodb_snapshot_isolation OFF and as snapshot-conflict with ON.
This is the broad-lock correctness experiment, not yet a choice of
production locking or a proof of live coverage.

GraphTraversal::reachability now reuses the existing indexed direct
neighbor read and its typed-state/edge validation. It starts by
observing both endpoint states and one experimental checkpoint epoch,
then searches in both directions. Each expansion observes the same
checkpoint, contract and time in its SQL statement, and checks the
same repair epoch. A caller can require the epoch of an earlier
observation for a multi-pair study. The existing direct/walk payloads
remain unchanged. No transaction boundary or write lock is added.

Choose the smaller pending frontier (ties: less work already done,
then upward). Intersection establishes a path on the staged graph;
exhausting a complete frontier establishes disjointness in that
observed resolved graph. A direction that exceeds its separate
expansion or raw row budget is blocked, but the other can still
finish. An overflow query reads one extra sentinel row and discards
its partial adjacency. Both blocked, missing/invalid state, contract
or epoch change, expiry or dirty fence give unavailable without a
reachable field. SQL errors propagate. The budgets are experimental,
not an edit refusal policy. Metrics include expanded pages, SQL
result rows (including empty-neighbor and overflow sentinel rows)
and query count.

All determinate results remain explicitly authoritative=false. An old
RR snapshot can still return an internally consistent old graph;
the epoch is an observation to bind a later transaction proof, not
that proof itself. Unresolved name activation, literal-guard parity,
initial coverage, prospective overlays and the originating write
boundary remain independent requirements. In particular no caller
may treat a candidate false as a safe new attachment today.

The adapter fixture compares 96 endpoint pairs and 288 bounded
searches to the existing independent repeated-relaxation oracle.
It covers missing endpoints, self paths, a complete other direction
after budget exhaustion, dirty queue, expired/wrong contract,
superseded epoch and old vs fresh RR observations. The MariaDB
cardinality fixture also measures the actual adaptive method against
the full downward CTE on a synthetic 601-node star and a short chain.
This measures SQL/PHP cost, not the real graph or HTTP latency;
multiple indexed queries may cost more than a CTE on long thin paths.
Keep the CTE for full traversals/breadcrumbs, and choose a reachability
strategy only after representative measurements. No new index,
configuration, table, runtime cycle guard or deployment.


## Forced private projection for verification and rebuild preparation

Workflow 47676514666 passed the adaptive reachability fixtures on
SQLite and MariaDB: per adapter 96 exact and 288 bounded comparisons,
including 94 unavailable bounded results, with no incorrect
determinate result. On the synthetic 601-node star, median gated
full-down vs adaptive milliseconds were 2.5147/0.2598 (FR) and
2.5999/0.2625 (EN) for disjoint endpoints, and 2.4555/0.2637
(FR), 2.6401/0.2701 (EN) for an actual leaf. The four-node chain
favored the CTE (0.1968/0.5554 FR; 0.1972/0.5706 EN). These are
SQL/PHP experiments at representative table cardinalities, not a
real-graph or HTTP benchmark. Preserve both algorithms.

The cache-first candidate inspector previously accepted a usable
ParserCache hit even with parseMissing enabled. That is useful for
low-cost staging but cannot independently test a structurally
consistent cache-derived omission. GraphCandidate::inspect and the
existing GraphStore prepare/inspect boundary now allow an explicit
private projection even if ParserCache would have supplied a
candidate. The default and parseMissing fallback are unchanged.
No ParserCache lookup/deletion/publication is performed by this
explicit private path; other installed parser hooks can still run.

AuditArgumentGraph --fresh-projection uses this mode, with the
existing explicit 1..500 page bound, resume cursor, report totals
and optional candidate write. It is mutually exclusive with
--parse-missing and does not change --verify-stored or model-only
audits. The default remains read-only. Report headers distinguish
forced projection from fallback. Neither targeted nor inventory
mode acknowledges dirty entries or publishes a checkpoint.

The bilingual adapter fixture seeds a real current ParserCache
entry with actual source/dependency metadata but missing native
relations, stages it, and shows that a cache-first audit agrees
with the wrong SQL rows. The forced projection recovers the actual
ordered relations and detects the mismatch without changing either
store. An explicit fresh write repairs only staged SQL. Also seed
a false cached positive on an ordinary article and recover its
actual private negative classification. This exercises the
existing real MW parser and graph comparison rather than building
another extractor. These are deliberately injected cache errors,
not evidence that current production ParserCache is corrupted.

This mode bypasses only ParserCache, not revision/slot/blob,
template-content, WAN or process caches. It is NOT sufficient
recovery from arbitrary in-place immutable-input changes. The
global quarantine marker must remain until an independently
established content/cache boundary, exhaustive rebuild, validation
and mutation fence are available. No change to public rendering,
SMW integration, graph authority, schema or runtime configuration.


## Combined stored and fresh projection audit

The stored observation verifier checks the identities of listed
dependencies, not that the list is exhaustive. Even literal agreement
on the two relation fields does not establish a complete dependency
inventory or classify an arbitrary ordinary source.

Reuse the existing GraphStore candidate comparison on the already
loaded source and ordered edge rows in GraphStoredAudit. Explicit
fresh verification reconstructs every observed source with
GraphCandidate's forced private mode, including negative no-call
states. Compare all recorded state fields except expiry and edge
digest (both expiries must still be valid, and the digest is checked
against the actual ordered rows and reconstructed rows). A missing or
unavailable reconstruction is an issue, never an agreement.
Dependency-list differences are conservatively discrepancies, even
if they might reflect a different but equivalent observation order.

The combined audit keeps the original epoch, dirty-at-start/end,
structural coverage, actual redirect path, and optional independent
literal/model evidence checks. The minimum expiry includes the
matching fresh observations, without extending stored expiry. Return
fresh result counts, reasons for unavailable reconstruction, matches
by kind, and all scanned sources without fresh agreement (including
ones that could not be attempted). If fresh verification was requested,
any lack of agreement prevents an observations-match result. A
partial scan cannot be treated as an exhaustive one. This remains a
read-only diagnostic, not an authority certificate.

AuditArgumentGraph --verify-stored --fresh-projection --literal-evidence
--limit 100000 permits a single bounded full-wiki diagnostic if it fits
the limit. The explicit fresh verification bound is 1..100000 and
batches contain at most 10 sources to avoid holding one transaction
through a long parse campaign. This is separate from the existing
1..500 page inventory/targeted projection limit; no new option or
LocalSettings parameter. The existing pause/progress reporting is
retained. A concurrent mutation may invalidate the entire report;
no automatic acknowledgement, expiry extension or publication.

The paired FR/EN adapter fixtures deliberately omit a dependency
from an otherwise coherent source, falsely classify a plain page as
an empty argument, and remove an edge while recomputing its digest.
The earlier audit misses the first two; the combined fresh audit
must find them and preserve the literal mismatch for the last.
Test incomplete and dirty scans, graph changes between batches and
read-only behavior. A fresh match on a nonargument source is an
additional parser observation, NOT independent proof of absence of
all native calls or of literal save-guard equivalence.

Forced private mode bypasses ParserCache, not lower-level content
caches. Real permission/configuration/capture equivalence, recovery
from immutable content changes, and a final native write fence remain
necessary before a graph may authorize an edit. No new schema,
installation, runtime reader, worker, cycle guard or deployment.


## Actual capture metadata comparison (experimental contract)

Run 47677180319 failed in the combined-audit test with a missing
RelationRows import, after the earlier fresh-projection and traversal
fixtures. Correct the missing import; the other combined-audit
assertions still require a complete passing run.

Before any initial checkpoint, presence of the journal tables and
matching staged rows alone cannot establish that the database is
running the capture implementation we tested. Extract the existing
five complement and sixteen quarantine SQL trigger definitions into
GraphSqlCapture, without changing their intended SQL behavior.
The older centralized generation variant remains a benchmark mode.
Disposable installers use the shared definitions and check every
CREATE result; no production installer or trigger registration.

GraphSqlCapture::inspect compares actual MariaDB information_schema
metadata with the expected decentralized capture definitions:
name, table, event, AFTER timing, ROW orientation and complete
body (only surrounding whitespace and CRLF normalized). It also
checks InnoDB for the covered tables and all three graph tables,
rejects other visible triggers on those tables, and reports a
digest of observed metadata including execution order, definer,
SQL mode, character sets/collations, server version and selected
database. No raw body, definer or database name is emitted. A digest
change is evidence requiring investigation, not a certificate.
This check deliberately accepts only the existing unprefixed
same-database table mapping and MariaDB; it does not guess aliases
or rename/qualify trigger targets.

AuditArgumentGraph --verify-capture-contract exposes that read-only
diagnostic as a standalone maintenance mode. It neither creates
tables/triggers nor acknowledges tokens. Missing metadata (including
insufficient privilege) cannot count as a matching expected trigger.
A match does NOT prove that other triggers are all visible, execution
context is approved, privileges and storage schema are adequate,
all inputs are covered, or DDL and configuration remain unchanged.
Actual metadata must eventually be bound to the reviewed deployment,
permission/parser contract and final publication boundary.

The existing bilingual disposable quarantine test checks absent,
partial and complete installation, a dropped trigger, an ineffective
body under the same name/timing, an additional trigger on a covered
table, and restoration, before exercising actual transactional
quarantine and ordinary saves. The metadata digest must change for
the wrong body, and capture_certified always remains false. No
fourth table, new runtime parameter, production DDL or #310 change.


## Context-bound full evidence observation

Workflow 47677763916 completed the SQLite and MariaDB test steps,
including the corrected combined stored/fresh/literal audit and
capture metadata comparisons.

GraphValidationContext collects a bounded, explicit observation of
the execution environment: selected non-secret core configuration
values covering titles, namespaces, parsing, anonymous permissions,
expiry and language; registered component manifests and versions;
ordered handler descriptions for registered hooks; PHP/MW versions,
native language configuration and the Wikidebates PHP source trees
on disk. Only aggregate digests, counts and missing-setting names
are emitted. Unsupported config objects and unreadable manifests
or relevant source files prevent a complete runtime observation.
No serialization of arbitrary PHP objects or credentials. The
capture metadata observation is then bound to the runtime digest.

The existing --verify-capture-contract mode includes the runtime
observation. Combine it with --verify-stored --fresh-projection
--literal-evidence --limit 100000 for a single bounded audit: capture
and runtime observations bracket the complete scan, model identity
hash, original repair epoch, dirty queue and minimum expiry.
A context unavailable at entry or changed at exit cannot report
observations-match. No new CLI flag, runtime setting, state table
or publication. This may conservatively reject equivalent configs
that differ in array order or lazily registered hook descriptions.

The bilingual tests exercise actual runtime fingerprints on both
adapters, parser setting and anonymous permission changes without
page writes, and the complete MariaDB context-bound audit before
and after a configuration change or removal of a capture trigger
between batches. Both changes may leave the journal stable.
Fixture-only installation/removal remains in the disposable helpers.

This is NOT a complete reviewed deployment contract. Hook
descriptions do not identify their captured state or implementation;
manifest/version hashes do not identify every extension/core/vendor
file. On-disk code hashes do not establish active OPcache bytes or
other workers' settings. Arbitrary custom permission providers,
external content, interwiki/message changes, distributed caches and
extension configuration remain to be reviewed. Comparing endpoints
does not exclude a transient DDL/configuration change restored
during the scan. A future publication must require an operational
boundary excluding such changes and a final transactional proof.
Nothing in this step authorizes negative reachability or restarts
#310. No live trigger, reader, worker, merge or deployment.


## Detached graph-only observation export

Run 47678259601 passed the context-bound audit fixtures in both
languages on both adapters, including a setting change and a missing
trigger during a scan.

For the next real-data experiments, avoid installing graph tables or
triggers in the source wiki and avoid copying a MediaWiki database.
AuditArgumentGraph --export-candidates /absolute/private/new.jsonl
--limit N explicitly exports public candidate observations directly
from the existing GraphStore preparation boundary. It uses cache-only
mode by default; --fresh-projection requests private parsing and other
installed parser hooks can run. The new mode has a 1..100000 explicit
inventory limit, existing keyset range and pause options, with batches
of at most ten fresh projections or 100 cache observations. It never
reads stored graph state or writes graph tables, acknowledges changes
or certifies coverage. Unavailable/excluded source identities and text
are not exported; status/origin counts distinguish them. The file
contains actual candidate titles, dependency and resolution observations
and projected target fields, not complete page wikitext or labels.
It must be kept in a private directory outside the webroot. A completed
keyset range is NOT a global consistent snapshot.

The exact staging payload is shared through GraphStore::snapshotRows,
retaining duplicates, red links, redirect paths, nonargument states,
dependency inventories and observed expiries. A versioned header,
bounded records and completion footer with counts and a stream SHA-256
permit transfer-integrity verification. Only aggregate information is
emitted on maintenance stdout. Existing files are never overwritten.

The standalone PHP 8.4 maintenance/LoadArgumentGraphSnapshot.php
accepts an absolute input and a NEW absolute SQLite filename. It does
not bootstrap MediaWiki or use any SQL credentials. It uses the actual
three SQLite graph DDL files, parameterized row insertion, range/order,
shape, count and digest checks, and one transaction. Both output files
are created with mode 0600. Missing footer, trailing record, corrupted
stream or wrong edge digest fails; failed loads remove only their new
destination. The isolated file has no core content tables and has
an unvalidated journal control row with no checkpoint. Expiry,
unresolved relations and partial ranges are not silently repaired.
The checksum is for accidental transfer corruption, not authentication
against a malicious file producer. An offline file is for diagnosis
only and must never be copied into an existing wiki database.

Paired fixtures export real MW parser candidates on both adapters and
round-trip the exact edge rows into a private graph-only file. Compare
counts, exclusions, dependency totals and original repair epoch; test
interruption, changed bytes, existing paths and partial ranges. This
is the export/import preparation for measurements on real graph
topology. It does not yet execute the adaptive traversal or MariaDB
benchmarks on an exported graph. No production export, install, DDL,
checkpoint or new LocalSettings parameter is performed by this step.


## Actual adapter benchmark of detached observations

All eight workflows for 24fe75c passed. Run 47678964620 confirmed
round-trip export/import and private-file integrity in both languages
on both adapters.

The new tests/argumentGraphSnapshotBenchmark.php accepts an absolute
verified JSONL stream and 1..2000 pairs per stratum (default 2000).
It uses the existing disposable MW database harness, with SQLite by
default or the already guarded private MariaDB socket. It imports the
verified graph-only rows into the measured adapter without fabricating
core pages or revisions. Original titles, dependencies, resolution
observations and expiry values remain unchanged. The trial uses an
explicit artificial checkpoint only in the throwaway measurement
database to time the actual fenced traversal SQL. No certificate is
created in the detached SQLite file or the source wiki.

Sample distinct argument endpoint pairs with a fixed seed: uniform,
large-child (rank an independently sampled maximum 256 nonleaf
arguments by exhaustive closure size, keep the largest quartile up
to 64), and known-path (up to 500 positive pairs). These strata may
overlap and can contain fewer pairs on a small/sparse export. Use
the imported raw resolved ID edge set as an independent exhaustive
stack-traversal oracle, including missing endpoint IDs. Compare full
down/up CTE and adaptive results; every determinate result must
match the oracle. Unavailable results are counted, never relabeled
negative. Rotate method order across pairs; report per-stratum
median/p95/max for all and determinate calls, returned/expanded
nodes, availability reasons, closure sizes, dependency distribution
and dangling or wrong-kind occurrences. These are measurements of
observed rows, not cycle safety, live page coverage, HTTP timing or
SMW parity. The fixture runs the benchmark as a subprocess in a
separate disposable database, with actual positive/negative pairs.

A detached maintenance command must not implicitly use incompatible
active extension code. The export path explicitly loads its own
graph classes and checks on-disk hashes of the four direct runtime
dependencies (ArgumentMapProjection, AutoParentLink, TemplateSyntax,
AnonymousCacheSafety) before opening the export file. The check is
conservative and does not attest all parser dependencies or loaded
OPcache bytes. As of the current review, main has a different
ArgumentMapProjection (missing the staging diagnostic and volatile
frame handling) and TemplateSyntax (additional escaped table syntax).
Do NOT run the export assuming an unchanged main checkout suffices.
First inspect the actual installed revision and file hashes; if
different, prepare and test a separate CLI-only bootstrap with the
reviewed parser version. No change to public LocalSettings, checkout
or registered web extension is authorized by this experiment. Start
with a limited observation, not an unreviewed full-wiki fresh parse.

Example benchmark invocation on an isolated MW 1.43.12 installation
with vendor and PDO SQLite (no wiki LocalSettings are loaded):

    MW_INSTALL_PATH=/absolute/isolated/mediawiki php tests/argumentGraphSnapshotBenchmark.php /absolute/private/observations.jsonl 2000

For MariaDB use the same explicitly disposable socket and opt-in
environment variables as the CI harness. Never point that harness
at the hosting database. No new runtime configuration or table,
no activation of the index and no changes to #310.


## First real-data observations and parser-limit diagnosis

All eight workflows for 7ec29a3 passed, including the actual adapter
benchmark round-trip in run 47679840119. The private overlay on the
hosting server kept installed commit 1946aff plus the graph diff;
it did not replace the live checkout or install SQL capture.

The cache-only inventory on 2026-12-06 exhausted its bounded ranges:
FR 29,207 scanned, 4,889 redirects, 17,088 candidates / 24,318
nonredirect pages (70.27%), 21,533 occurrences, 40,962 dependency
observations; EN 8,655 scanned, 409 redirects, 8,079 candidates /
8,246 nonredirect pages (97.97%), 9,410 occurrences, 19,265 dependency
observations. Duration 145/56 seconds. 7,230/167 nonredirect pages
were unavailable. All four stream hashes and all 25,329 ordered
edge digests matched. 45/50 distinct dependency names, with no
conflicting recorded dependency identities within either cache
export. Of 21,435/9,337 resolved occurrences, 4,549/176 terminate at
3,786/141 distinct IDs with no exported state. Do not treat these
missing states as isolated pages or reverse lookup absence as
a complete result. The observed graph is not exhaustive.

On the first 100 pages of each wiki, 83/71 cache candidates and
86/76 fresh candidates were observed. On all 154 common pages,
all state fields except expiry and every ordered edge and
dependency were identical. Fresh mode recovered 3/5 additional
pages and 14/19 additional occurrences, but refused 5/4 pages
with parser-limit. No negative no-call state was exported from
these samples. The sample does not prove literal equivalence
on the entire wiki. The FR minimum cached expiry was 2026-12-07
00:00:01 UTC (101 states expiring within one day of export).

Do not relax the parser resource guard on the strength of the
aggregate refusal. GraphCandidate now returns fixed diagnostic
codes for the same existing rejection rule, distinguishing missing
or malformed report, negative counter, positive use with zero
limit, at or over a positive limit. GraphStore forwards those
codes on unavailable preparation and GraphSnapshot aggregates
counts in an optional parser_limits footer field. Multiple metrics
can fail on one page. No titles or raw report content added and
no change to candidate acceptance, parser budgets, or graph schema.
The existing cold projection tests exercise every report condition
and an injected exhausted ParserCache entry through the actual
export, confirming that it is still refused with zero source rows.

Next collect a fresh bounded inventory and investigate any actual
limit refusals. The cache-only graphs are useful observations but
incomplete benchmarks; no certification, installation, public
reader, or #310 change. The hosting PDOException did not invalidate
the streams; the standalone loader is not required on that host.


## Hosting follow-up: complete observed inventory and mandatory private reports

The full bounded fresh export on 2026-12-06 reported 24,303 FR
and 8,242 EN candidates. The followup.tar.gz logs (four complete
streams, common plan SHA-256
3489d3bc9ef1a9e0d732634ec32bf1a53be91cf6a548cfb3fb5d1ef6370fe3b1)
confirm that EnableParserLimitReporting was disabled on both
wikis. The 15 FR and 4 EN gaps are exactly the missing-report
case. With reports enabled in the separate CLI configuration,
all 19 become negative nonargument-candidate observations,
with zero edges, still-current identities, and stable compatible
models. Ten sample positive sources retain identical revision,
kind, ordered edge digest, dependency count and literal witness
when reporting is enabled. Thus the combined observation
inventory accounts for 24,318 / 8,246 nonredirect sources
within the earlier bounds. This is coverage of observed IDs
across campaigns, not a simultaneous database snapshot or
certificate. Negative pages lack an independent literal witness.

The discovery that all five counters were absent even on
positive pages exposes a stricter requirement for certification:
GraphCandidate now requires complete resource reports for ALL
private projections (positive and negative), not only negative
ones. Preserve cache-only staging compatibility and the old
resource-limit checks. Do not silently relax the requirement
when the site disables limit reporting. For the isolated CLI
maintenance process set the existing core
$wgEnableParserLimitReporting = true before MediaWiki initializes
its parser services. Do not edit the live LocalSettings for this
experiment, invent another setting, raise expansion limits or
duplicate the internal MW ParserFactory wiring. The ordinary
argument-map renderer is unchanged.

Experimental incremental carry-forward likewise requires freshly
reconstructed prepared candidates, with the new optional
forcePrivate argument forwarded by GraphRepairBatch::prepare.
Preparation occurs outside writer locks. An ordinary cache-only
repair still stages/acknowledges but clears rather than renews
the experimental checkpoint. The normal campaign behavior
remains unchanged. The actual-output fixture removes the five
reports to exercise the strict positive acceptance boundary,
and the renewal fixture seeds a real current cache-only
candidate and tests that it cannot carry the checkpoint.
The prior eight CI workflows for 253f615 succeeded; these new
assertions still require CI validation.

All 35 FR cycle source records from the reported follow-up
match prior source revisions, full ordered edge digests and
internal relations; all have independent literal agreement and
still-current observations. The 48 internal occurrences (20
justifications, 28 objections) reference matching destination
revision IDs. Reconstructing the directed graph yields exactly
one strongly connected component of size 35. Removing one of
the following directed edges individually makes that observed
component acyclic: 2676 -> 31595, 31595 -> 31598, 31598 -> 16633,
16633 -> 28839. Each occurs once; these four alternatives follow
from exhaustive individual-edge removal in the reported graph,
not editorial judgment. No source was changed. Do not assume
this is a globally simultaneous current view or automatically
delete a valid justification or objection. Review the four
relations editorially and re-audit after any approved correction.

No live graph installation, no authority publication and no
change to #310 in this step.


## Actual topology SQLite queries and multi-stream adapter trial

On the provided fresh.tar.gz (SHA-256
2e0dbbc3a829a33d90ed1f015e3cd1c8ce9b757a06fca84266bc2f552635c8f2),
rechecked all eleven stream digests and each ordered edge digest.
The follow-up log identifies 15/4 ordinary pages without complete
row payloads; do not fabricate these states for the benchmark.
No resolved edge terminates at an absent/wrong-kind state. An
in-memory SQLite trial of the equivalent fenced SQL, with Python
row/edge and closure validation and independent stack oracle, ran
three methods per pair, 4,500 pairs per language. All 26,980
determinate results agree; 20 FR adaptive searches hit the bound,
zero EN. No false negative or positive. Sampling used Python seed
308, not the PHP randomizer; uniform/large-child/known-path
strata can overlap. These are local in-process timings, not PHP,
MediaWiki adapter, MariaDB or HTTP measurements. Artificial
measurement fence, original observation rows unmodified.

Median/p95 milliseconds (all calls), full down / full up / adaptive:

FR uniform: .01144/.19229, .02801/1.70495, .03187/.12798.
FR large child: .40298/10.90104, .03821/1.78617, .10032/.94592.
FR known path: .02961/1.68141, .04276/2.76193, .02807/.26498.
EN uniform: .01042/.12165, .02652/.17282, .02818/.11087.
EN large child: .11510/2.46322, .02939/.17561, .08194/.34351.
EN known path: .02784/.53089, .03865/.34828, .02200/.11331.

The cheapest method is workload-dependent; retain both full
directions and bounded adaptive search. In particular a cheap
single-statement inverse traversal can beat many individually
small round trips. Do not select production behavior from these
SQLite results alone.

The supplied exports are eleven independent streams, not one
file, and hosting failed the PDO SQLite import. Extract the existing
GraphSnapshot transfer validation into visit/visitSeries. The
standalone SQLite loader and direct adapter benchmark now share
one validator; callback rows are only provisional until the final
footer and complete series are checked. Series accepts 1..32
explicit paths in order, same language and contiguous exhausted
ranges for multiple files, total at most 100,000 inspected pages.
No fabricated missing states or implicit checkpoint. The actual
adapter benchmark now inserts the rows directly in bounded batches
and verifies the whole series before an artificial benchmark fence.
No intermediate SQLite import required by this reader. The test
harness still requires PDO SQLite; do not run it on hosting.

In the existing explicitly disposable MariaDB test harness ONLY,
try the actual three DDL definitions with TEMPORARY and InnoDB,
same indexes and traversal methods, same input series and oracle.
The independent connection checks no permanent graph tables exist.
The new paired fixture requires identical graph work and availability
to the ordinary-table trial, and verifies rejected incomplete,
reversed and overlapping input ranges. Whether the exact queries
with several references to one temporary table work under MariaDB
must be demonstrated by CI, not presumed. Temporary-table timings
might differ from ordinary InnoDB tables. No hosting temporary
tables or production connection permitted by this test, no export
upload to GitHub. Need a reviewed separate session-only runner or
an isolated MariaDB instance for actual real-topology timings.
No new runtime settings, permanent schema, checkpoint or #310 change.


## Hosting session-only benchmark (no permanent graph installation)

Workflow 47686382833 passed the direct multi-stream reader, all
four real-adapter fixtures and both temporary-table MariaDB 11.8
trials. In each language the actual temporary-table queries had
identical oracle outcomes and graph work to ordinary-table queries;
an independent connection observed no permanent graph tables.

Factor the measurement body into GraphSnapshotBenchmark, reused
by the disposable harness and BenchmarkArgumentGraph.php. The
ordinary-table DDL remains in the disposable test entry point
only. The new maintenance command requires --temporary-only,
absolute ordered input paths, and an explicit bounded workload
(500 pairs per stratum by default). It declares DB_NONE; its
execution uses a new standalone MW DatabaseFactory connection,
not the load-balanced primary handle, no source parser, no
source table queries or credentials printed. The supplied private
CLI bootstrap still runs ordinary MediaWiki initialization.

Accept only the simple single-server MariaDB configuration,
nonpersistent connection, exact configured database, disabled
binary logging and a new random 96-bit table-name prefix; verify
the actual table mapping and absence of matching permanent
tables. Reject unsupported configuration rather than guess a
server or switch connection settings. CREATE TEMPORARY TABLE only,
from the existing three graph schemas with InnoDB and the same
indexes, no permanent fallback. All row insertion and artificial
measurement checkpoints are bound to those unique identifiers.
Session statement and lock timeouts of five seconds, bounded
900-second loop budget, optional import and pair-batch pauses.
Keep observation expiry fields, verify original stream digests
and range continuity and expected language before measuring.
Check session identity again before closing, rollback any pending
transaction and close on all paths. A fresh independent connection
checks for persistent generated names after successful completion.
No new tables or settings on the source wiki, no graph cache,
no authority or cycle decision. Temporary storage and queries
still impose load on the server and require CREATE TEMPORARY
TABLES privilege. The temporary-table optimizer/cache costs may
differ from persistent InnoDB table costs.

Bilingual fixture calls the exact hosting entry point also in
the populated isolated wiki with its ordinary graph tables
already present, verifies permanent graph row digest and counts
unchanged after successful, corrupted-stream and wrong-language
trials. Do not upload the hosting streams to GitHub. Start with
a bounded local run only after CI passes; no #310 change or
merge/deployment.


Review the exact MW 1.43 result wrapper contract: raw query
fetchRow returns an array; fetchObject returns an object. Use
fetchObject and check false for the standalone metadata checks.
The populated MariaDB fixture additionally runs the actual
maintenance script with a private generated test configuration,
DB_NONE initialization, --temporary-only and two input ranges.
This tests command-line argument binding and the real entry
point, not only the shared benchmark class.


## Actual hosting MariaDB results and the next capture risk

All eight workflows for 68f3633 passed (native graph run
47687243173). The supplied benchmark.tar.gz reports successful
session-only measurements on MariaDB 11.8.9 Debian, zero
permanent benchmark tables on both wikis. The input ranges
comprise eight FR streams (24,303 states, 26,789 occurrences,
52,355 dependencies, digest
94fd93f957a1e15b719f295012fc18cbce8457f94ef4a93db1a7fc2eb77bf576)
and three EN streams (8,242 states, 9,609 occurrences,
19,569 dependencies, digest
d13983bd824e12d544c6229b931b788120bed613f4f97e220777e0b4768a6dab).
No resolved occurrence had an absent/wrong-kind endpoint.
Load times 27,642 / 9,685 ms include the 50-ms batch pauses.
The 15/4 ordinary pages diagnosed in the separate follow-up are
not in these streams; do not treat them as present in this trial.

Three methods x 1,500 pairs per wiki, 9,000 comparisons. All
8,996 determinate results matched the imported-ID oracle;
four FR large-child adaptive calls exceeded the search budget,
no EN unavailable calls. Both full CTE directions always returned
a determinate observation. Samples are seeded (308), with 500
uniform, 500 large-child and 500 known-path pairs per wiki;
not a representative HTTP or edit workload. FR uniform has
zero positive paths; EN one. Large-child strata have 4/7 paths.
Known-path strata contain 500 each.

Median / p95 milliseconds, full down, full up, adaptive:
FR uniform .2762/.4272, .3098/2.7680, .6569/1.8273.
FR large child .6260/13.0595, .3111/3.0803, 1.1911/10.7159.
FR known path .2988/3.8489, .3461/4.9583, .4331/4.4452.
EN uniform .2535/.4384, .3051/.5870, .6448/1.7187.
EN large child .5429/3.7894, .3185/.6159, 1.3713/7.7403.
EN known path .2909/.7140, .3252/.7874, .4285/1.1178.

Prefer single-statement full traversal as the starting point
for production consumers once validated. For large-child cycle
checks reverse traversal is a particularly promising choice.
Adaptive search remains bounded diagnostic/fallback material,
not a justified default. No extra traversal table, index,
configuration or new algorithm on the strength of these results.
Timings include PHP and adapter queries, not live permissions,
source parsing, final transaction fence or SMW comparison.
Temporary InnoDB tables and artificial checkpoint remain
non-authoritative.

Return to the correctness boundary rather than more traversal
tuning. The previous quarantine predicates for slots and
immutable revision metadata depended on page_latest seen in a
consistent SQL read. This is insufficient as a general contract:
a historically cached revision may be published later, and an
older RR transaction may still see it as historical after
publication. Treat actual slot UPDATE/DELETE and immutable
revision metadata UPDATE as global quarantine even when historical.
For ordinary append paths (slot/revision INSERT), replace the
snapshot-dependent EXISTS with a scalar current locking lookup
(LOCK IN SHARE MODE) of the actual page pointer; an orphan slot
is also quarantined. No extra triggers or tables (still 21).
Do not conflate ordinary rev_deleted updates with immutable
metadata changes. Historical destructive maintenance now
conservatively requires a full audit. This is a trial, not an
installer: current reads introduce locks in append paths, and
must be tested for normal saves, concurrency and lock-order costs.

The real MW fixture creates two revisions, tests historical
mutation rollback, then simulates a publication between an
older writer snapshot and a slot update/insert, under both
innodb_snapshot_isolation OFF and ON. A recognized transaction
conflict requires rollback and fresh retry, otherwise a committed
mutation must carry its quarantine token in the same transaction.
The test's page_latest flip and fixture queue clearing are
synthetic, not a certified restore or importer. A new
dirty-sql-full mode in the existing save/bulk-write trial
compares the complete experimental capture to the five-trigger
dirty-only variant; normal new pages and edits must never get
a global marker. CI results pending.

Remaining: insertion of previously absent historical immutable
inputs and later publication/cached history, lock ordering on
real concurrent MW saves/restore/import and all non-SQL inputs
remain separate obligations. Do not infer a production coverage
certificate or install these definitions yet. No source wiki
change or #310 modification.


## Selected 21-trigger contract: costs and actual MediaWiki mutation tests

Run 47688001671 for dceed94 succeeded. The bilingual late immutable
slot fixture reports eight successful eventual captures, including
two error-1020 failures on late INSERT with snapshot isolation ON
that required rollback and a fresh transaction. The old transaction
did not commit the uncaptured change. No claim of a production retry
mechanism. The other six first attempts succeeded and captured the
quarantine in their originating transaction.

Disposable MariaDB 11.8.10, PHP 8.4.28, 70 samples of each actual
save call per mode after warm-up; 12 samples per bulk SQL mutation.
Baseline / five dirty-only triggers / full 21-trigger set median ms:

* creation: 8.2501 / 8.6616 / 8.7868
* edit: 8.2332 / 8.6628 / 7.9660
* 1,000 touched updates: 1.5008 / 10.0666 / 10.1351
* 1,000 links-updated only: 1.5000 / 4.6422 / 4.6097
* 1,000 visibility updates: 1.4517 / 15.4386 / 17.6218

The full mode has no global quarantine on 160 normal creates/edits
including warm-up. These are separate runs and the apparent faster
edit median is not a causal speedup. No SMW or graph reconciliation.
Two different page-touched writes remained independent in the held
lock probe; this alone says nothing about append locks.

Reuse the actual MW mutation suite with the selected decentralized
journal and full SQL capture, rather than extrapolate from the legacy
central-generation/hook modes. Run both languages. Compare actual
committed source/visibility state and one-statement gate, retain exact
token acknowledgement only as a disposable fixture, and require the
repair epoch not to advance on source mutations. Record local/global
scope for ordinary creates/edits, moves with/without redirect,
retargeting, deletion, undeletion, visibility, import and merge.
History-only import has a verified extra revision but unchanged current
revision and clean gate. Selected archive restoration publishes exactly
the selected older revision, not the newest unselected archive entry;
a later history-only restoration must not alter current revision.
These are real MW 1.43 APIs, not a cycle guard or an initial validator.
Some destructive operations may require global quarantine; report
that cost instead of claiming ordinary targeted repair covers them.

Extend the existing disposable quarantine fixture with the page-first
revision/slot append and page_latest publication sequence on distinct
real fixture identities, under both MariaDB snapshot isolation modes.
Hold the first transaction through the second sequence, report whether
the second is blocked and where, verify journal changes are invisible
before commit and both rollbacks remove revisions/slots/tokens.
This is raw SQL using the selected triggers, not concurrent PageUpdater
requests. Actual conflicting saves, core lock ordering and restore/import
concurrency still require testing. No new runtime class, table, trigger
or setting; do not install or activate any graph on hosting.


## Actual full-capture mutation results and bounded deletion renewal

Run 47688580482 for 75a526c passed. The two real MediaWiki
dirty-sql-full mutation trials report identical FR/EN journal
scope. Local create/edit/template edit, retarget, delete, restore,
new/latest import, visibility hide/restore and selected restore
each produce one dirty identity; moves with/without redirect
produce three/two. Historical-only import produces zero; historical-
only restoration produces one. Partial history merge produces
three including the global marker. Ordinary deletion and
restoration do not trigger global quarantine. The four page-first
distinct-page append probes (both languages, snapshot isolation
OFF/ON) complete the second sequence while the first is held,
with no global marker, both transactions rolled back. This is
not yet a concurrent actual PageUpdater workload.

Capture scope is not the same as the ability to preserve an
already validated checkpoint. Previously the experimental renewal
rejected all excluded sources, even a physically deleted page.
Permit the narrow missing-source case in the existing local
batch (at most 25 prepared sources, no transclusion fanout or
nonmain changes). After applying all prepared writes under the
repair epoch, verify the page ID is still absent under a current
locking read, and check no source state, outgoing edge or
resolved incoming edge for that ID remains. Candidate parents
must still have freshly prepared projections and independent
literal evidence, including retained unresolved name observations.
No invented zero-edge state for a deleted page. For an
exclusion-only batch, preserve but do not extend the existing
deadline, and still check actual model definitions. Exact token
acknowledgement and final pending gate are unchanged. A missing
projection, nonpublic page or changed redirect is NOT sufficient
absence evidence; those exclusions remain unsupported for renewal.

Reuse the actual MW renewal fixture, with all 21 capture triggers
on MariaDB, manual exclusion tokens only for SQLite. Exercise
delete of a referenced argument, retained red link, rolled-back
repair and retry, actual restore and re-resolution, stale deletion
preparation after restoration, and deletion of an isolated
argument. Verify no dangling resolved edge, no current source
erased, exact deadline and committed gate. These remain synthetic
checkpoint tests, not initial certification or production
activation. New assertions await CI. Alias/redirect exclusions,
namespace transitions, hidden sources, broad transclusion and
global changes remain outside this narrow renewal contract.


## Bounded public redirect exclusions and real rename reconciliation

Deletion renewal (a2299ce) passed the two SQLite integration
fixtures; MariaDB was still in progress at the start of this
extension. No production certificate has been issued.

Ordinary moves, redirect retargeting and conversion of a literal
argument to a redirect can be a targeted scope (actual mutation
capture from 75a526c), but a page_is_redirect flag alone is not a
sufficient reason to retain even an experimental baseline. Extend
the existing missingSourcesMatch into excludedSourcesMatch. After
all staged writes and under the existing control and source locks,
use one current locking query for the bounded excluded IDs. Require
exact physical absence for missing-source; for redirect-source,
require an existing main-namespace public wikitext revision and
matching current anonymous identity, touched time and revision.
Reuse GraphStoredAudit::redirectDestination, the independent actual
revision witness previously used for intermediate hops. Only an
ordinary local main-namespace redirect without a fragment is a
supported exclusion. Do not trust the redirect table, a cached
Title destination or a fabricated trace. No new parser, table,
index or configuration. Continue to require no excluded source
state/outgoing rows or resolved incoming edge to an excluded ID;
the literal audit of remaining sources verifies name occurrences,
redirect hops and terminal kinds. All exact token, epoch and expiry
checks remain. Nonpublic, outside-main, malformed/unwitnessed
redirects and dynamic/unverified candidates cannot renew.

Actual MediaWiki renewal fixture: seed the existing software tags
before moves (as in the mutation capture fixture). Add an argument
with a parent referencing its current title and a missing future
title in different roles. Move with redirect, then without redirect,
retarget the resulting broken alias, convert the argument into a
second redirect, and convert it back while an older exclusion is
prepared. Verify actual IDs, raw literal names, all consulted hops,
missing terminal, graph vertex removal, stale repair rejection and
unchanged original deadline. Check an unreferenced non-main redirect
as a negative control of the exclusion witness itself. SQLite records
the move identities explicitly; the MariaDB test uses the complete
capture contract. This is a bounded carry-forward trial; no new
initial validator, automatic repair or #310 change. Broad template
fanout, visibility changes and namespace transitions remain separate
obligations. Await the actual test outcomes.


## Verified redirects and temporary nonpublic inputs

Run 47689356689 for dfdc788 passed all four actual FR/EN
SQLite/MariaDB renewal combinations, including deletion,
rename with/without redirect, future red name, redirect chain
retargeting, conversion and stale exclusions, and refusal of
non-main redirects. All eight workflows succeeded.

Do not weaken AnonymousCacheSafety or GraphCoverage by treating
a hidden revision as a missing vertex. Core allows hiding the
current revision's comment, and our existing contract treats
every nonzero visibility bit conservatively as not-public.
A present unreadable page may contain relations that cannot be
verified; a negative cycle result cannot use that as absence.
For experimental renewal only, defer a batch before ANY staged
write or token acknowledgement when a prepared source is
not-public or a target observation is not-public. Reuse
RelationRows::targetObservations, including intermediate and
terminal redirect names. Preserve the existing epoch, deadline
and exact pending tokens; the one-statement gate remains closed
for all readers. No invented checkpoint, no lifetime extension,
no public exposure of private staging rows, no new configuration.
A later public revision or restored visibility can be handled
by a fresh bounded plan if the previous baseline is still valid.
Ordinary explicit staging retains its existing behavior, and
may clear the baseline. This is not a permanent hidden-content
storage policy; private staging rows must never be directly
served. Long-lived unavailable sources still require a separately
reviewed visibility/coverage policy or safe fallback, not a
claim that the public graph is exhaustive.

The actual MW RevisionDeleter fixture hides/restores comment
metadata for a referenced argument and its parent. Test exact
pending tokens, unchanged repair epoch, original locked baseline,
closed walks in both directions and independent MariaDB reader,
restoration followed by fresh reconciliation, and a late hide
after preparing a public candidate. SQLite records the affected
identity explicitly, MariaDB uses the 21-trigger capture. These
are still experimental renewal assertions with synthetic initial
checkpoint, not certification or #310 activation. Await CI.

Next priority is the final validation/transaction boundary,
including complete runtime/capture contract, unknown literal
witnesses and broad fanout. Do not build more traversal algorithms
or relax safety exclusions to make a clean report.


## Final current audit boundary: shared journal locks, no publication

The context-bound full audit previously performed its final
structural, model and runtime observations as ordinary reads.
A result from such reads cannot authorize a later write or
publication, in particular if another writer creates a dirty key
or completes a repair between observation and publication.

Factor the current dirty-key range reads into
GraphChangeJournal::firstPendingLocked, shared by the existing
checkpoint/renewal primitives and the experimental
lockCleanEpoch. Use explicit ranges below -1 and at/above 0,
checking the global marker first; lock both ranges when empty.
lockCleanEpoch requires an originating transaction, actual
MariaDB repeatable-read isolation and the expected locked repair
epoch. Reject other isolation modes rather than assume gap-lock
semantics. Propagate DB conflicts to the outer transaction.
No new tables, triggers, settings or durable publication.

Only the existing context-bound stored audit takes this final
boundary, after every source reconstruction and committed batch,
before the final structural/model/runtime observations, in a fresh
atomic section. Release it before returning; a returned report
cannot authorize a subsequent checkpoint. Other diagnostic
audit modes remain nonlocking. Report final_boundary and the
separate elapsed final-boundary interval. The context-bound
command may briefly block source edits, so it remains an
experimental maintenance operation, not a request-time reader.
No parse is performed while holding the final journal locks.

The existing actual stored-audit fixture adds late committed
source mutation and late graph-writer negative controls after
the last source batch. It also exercises the exact MW adapter
locking helper against separate asynchronous SQL writers of
ordinary and global captured mutations under both MariaDB
snapshot isolation modes, with rollback, and rejects READ
COMMITTED. These are isolated tests; their results still
require CI. The earlier raw-SQL write-fence trial remains a
separate demonstration of stale cycle decisions and is not
a production save hook.

This is conditional evidence of a stable SQL boundary, not a
certificate. It does not exclude external DDL/configuration ABA,
stale processes/caches, uncaptured dynamic parser inputs, or
unwitnessed sources. The report still counts literal unknowns;
no positive or negative authority is granted by a matching
observation. A later publication would have to remain inside the
same verified transaction, under an independently established
complete input/capture contract, rather than importing a report.
No automatic installation, production changes, or #310 edits.


## Immutable input storage witness (context-bound audit only)

Run 47690565372 for 5767300 succeeded. Both actual-adapter
final-boundary fixtures blocked new ordinary and global journal
keys in both snapshot-isolation modes (eight probes), including
late source and graph-writer rejection. The small fixture final
interval was 9.452 ms FR / 8.660 ms EN; no extrapolation to
production inventory size or complete page-save latency.

A private parser bypasses ParserCache, not revision/slot/blob
caches. After an in-place immutable-input mutation, a global
dirty token alone does not prove that a later full audit reads
current bytes. GraphInputEvidence independently reads current
revision/slot/content metadata and the local text row on primary
for observed public source, dependency and target identities,
including actual redirect hops. Deduplicate revisions within
each batch. Require one main wikitext slot, tt: local address,
supported UTF-8 flags, exact decoded size and MW base36 content
SHA1. Compare the MW revision service against the same actual
slot metadata and decoded text. Bound transfer and inflation
to 4 MiB per blob and 1,000 distinct input revisions per batch.
Unsupported encodings, external/object stores, other models or
slots, absent rows and budgets do not count as agreement.
No raw blob, revision ID or title in aggregate storage counts.
No direct external-store fetch, purge or storage mutation in
the witness. SQL/storage errors must propagate.

The existing context-bound audit includes this check outside
its final locking interval, plus all six model definitions even
when unused. Failed input witnesses mark affected sources;
incomplete model storage prevents observations-match. Ordinary
diagnostic audits, repair and public rendering remain unchanged.
No new CLI switch, table or trigger. Counts are per-batch
observations, not a globally unique revision inventory.

Actual SQLite and MariaDB fixtures test clean inputs, same-length
raw source corruption with unchanged revision identity, compressed
local bytes, unsupported flags, corrupted transclusion and the
comparison boundary against a deliberately retained real revision.
This is a stale-record injection, not proof of stale hosting cache.
Verify context audit checks all six models. CI pending.

This is not proof of all dynamic parser dependencies or that
every template-cache path and arbitrary parser hook actually
used the checked bytes. Runtime/configuration/DDL exclusion,
external inputs, nonliteral sources, permissions, broad fanout
and final publication remain separate obligations. Still no
coverage certificate, installation, activation or #310 change.
Actual hosting storage representations must be observed before
assuming that this restricted witness covers them.


## Actual template-fetch witness and parsed byte comparison

All eight workflows for 0065100 succeeded (native graph run
47691209161), including the four actual local-storage fixtures.
The small final-lock intervals in that run were 8.154 ms FR and
8.040 ms EN. This is not a real-inventory lock benchmark.

MW 1.43.12 Parser::fetchTemplateAndTitle delegates to
ParserOptions::getTemplateCallback (normally statelessFetchTemplate)
and registers the returned dependencies in ParserOutput.
ParserOutput::addTemplate stores the last page/revision per name.
A complete-looking final list can thus conceal inconsistent
fetch observations; it also does not contain the bytes that were
actually returned to the parser. Add an optional ephemeral
GraphTemplateEvidence to GraphCandidate::inspect's explicit
private reconstruction. Only the existing context-bound stored
audit uses it by default. Wrap the exact core default callback,
delegate unchanged, and compare the distinct identities actually
returned with the validated ParserOutput dependency list. Reject
conflicts, missing or extra observations, unsupported callback
results (including text without a bound public revision),
unknown callbacks and exceeded bounds. Preserve actual missing
names without inventing a text hash. No public renderer change
and no new configuration, persistent storage, parser-cache data,
or alternative template evaluator.

Hash the source passed to the parser and the actual final
template text before core's DEL-byte replacement. Reuse
GraphInputEvidence's independent local SQL blob witness to
compare these hashes with actual decoded bytes, deduplicating
by consulted name in each audit batch. Two different hashes
for the same input cannot count as agreement. Report aggregate
traced-source and fetch counts, and fixed mismatch reason codes;
never output the hashes or text in the maintenance report.
Only matching fresh candidates contribute the traced hashes.
An unsuccessful fresh reconstruction already prevents agreement.
Storage-only diagnostics and ordinary private staging keep
their existing behavior. No certificate is issued.

The actual cold-projection test uses the real dynamic list
transclusion and compares traced and untraced candidate edges
and dependencies. It tests an omitted output dependency,
injected conflicting revision observation and unsupported
custom callback. The stored-audit fixture compares an actual
model fetch hash with SQL storage and injects mismatched and
conflicting hashes; the bound audit requires all source traces.
CI results pending. The witness is not a proof of arbitrary
parser-function, file, message, DB or network dependencies,
nor a complete independent verification of intermediate
template-redirect contents or hooks which bypass the callback.
No production install/activation or change to #310.


## Lexical inventory of dynamic syntax (no projection parse)

All eight workflows for 43dc69a succeeded, including the native graph
integration matrix and paired MariaDB/Redis benchmark.

MW 1.43.12 exposes registered function IDs, synonyms and tag names but
Parser::getFunctionHooks does not expose the original flags required
to wrap arbitrary function callbacks without changing their calling
convention. Do not reflect into private parser hook maps or alter
installed callbacks for a production proof.

Add a bounded, aggregate-only diagnostic to the existing maintenance
command, independent of graph tables:

    AuditArgumentGraph --inventory-syntax --limit 100000 --pause-ms 0

Read public current main and template namespace sources, with a
before/after public identity comparison and short primary batches.
Use the actual registered localized function aliases, variable names
and extension tags. Count pages with lexical markers, not calls or
occurrences. For a recognized single native wrapper with unique named
fields, distinguish direct relation fields from other fields. Report
the existing independent literal relation shape separately. Models may
forward other fields into relations, so attribution is only syntactic.
No invocation, expansion, new ParserCache output, source text, titles,
arbitrary unknown names or arguments are returned. The parser is
constructed for registry discovery; extension initialization may run.

Comments, documentation and unused branches may count. Dynamic names,
alternate namespaces and dependencies from arbitrary extensions may
be missed. Unclassified prefixes and broad brace/markup markers are
not proof of dynamic execution. A literal shape is not verified model
semantics, stored edge agreement or a negative witness for arbitrary
hooks. This report is not SQL byte evidence or a stable snapshot; it
does not certify any page. Other namespaces are not scanned in this
first diagnostic. The mode cannot be combined with any parse/write/
verification mode, creates no graph tables and changes no configuration.
The detached command rejects a mismatched direct runtime source
contract. CI tests pending; real FR/EN inventory not yet collected.
No merge/deployment or change to #310.


### Detached inventory against the installed main extension

The first lexical inventory commit d4953ce passed the native graph
workflow (47692884033). The follow-up e249868 adds real localized
registry assertions; its remaining CI was pending at this observation.

Compared with the draft, current main has the escaped table opener
fix in TemplateSyntax (blob 35b5181d7d49a48ee045d9cda19e0ed6aef17f9a)
and does not have the private projection volatility/output-inspection
changes in ArgumentMapProjection (blob 69a33fea0fe00350d6c2140a79bd1af359d574a7).
Those are the only differences in these two files; compact() is
identical. Permit the exact reviewed SHA-256 values for these two
files only in the standalone lexical inventory. All other direct
runtime files must still match, and unknown bytes fail closed.
Report actual source digests and accepted variants in the CLI
aggregate. Do not relax GraphSnapshot, context validation, staged
evidence or any future certificate contract. This is diagnostic
compatibility, not a deployment attestation or proof of parser
semantics. The real hosting versions still need to be observed.


### Real lexical inventory and exceptional-source review (2026-12-06)

All eight workflows for e249868 and 4d00558 passed, including
the native graph integration run 47693330815. The detached
inventory and bounded review collected in
wd-graph-syntax-review.F2oGZCPp.zip independently report:

| | FR | EN |
| --- | ---: | ---: |
| Main namespace pages | 29207 | 8655 |
| Main redirects | 4889 | 409 |
| Main nonredirect sources | 24318 | 8246 |
| Recognized literal relation shape | 24301 | 8242 |
| Unclassified root | 17 | 4 |
| Recognized root with unwitnessed relation shape | 0 | 0 |
| Template nonredirect sources | 68 | 39 |
| Template redirects | 7 | 8 |

Both inventories exhausted their reported bounds (39052 / 10437),
all 143 collected source SHA-256 digests match, all five installed
runtime source digests agree between languages, and all 12 model
identity/revision/digest observations match the corresponding
collected sources. Both six-model contracts are compatible. In
each wiki only the two expected direct native renderer wrappers
contain a literal #argument or #debate invocation in the collected
template namespace. The four relation serializers have no
conditional forwarding. No recognized main relation field contains
a detected function, magic variable or extension tag; the only
observed marker there is ordinary brace syntax.

The two FR unclassified native wrappers contain duplicate,
byte-identical nonrelation parameters: page 27964 revision 253591
has six introduction blocks, and page 34883 revision 263609 has
two interlanguage blocks. An offline removal of earlier identical
blocks leaves the last block and every other byte unchanged.
This removes five / one duplicates, 11130 / 139 bytes respectively,
and retains all 20 debate relation occurrences / the argument's
empty relation lists. Neither page has been edited. Preserve the
strict duplicate-parameter refusal rather than complicating the
literal witness. Tests now exercise these two structural cases
with synthetic contents before and after the proposed cleanup.
The other 15 FR / 4 EN unclassified sources are legacy/plain,
empty or auxiliary pages, including one English Debate wrapper
on FR and four old English text debates using Argument for /
Argument against / Objection markers rather than the native
Debate wrapper. The English aliases redirect to the local
serializers. They are NOT automatically certified negatives.
Their actual private parse and exact dependency identities
must still be checked. The earlier 15 / 4 no-native-call counts
match these cardinalities, not necessarily their identities or
revisions.

Do not build an arbitrary function-hook interceptor solely for
this corpus: prioritize the narrow, independently reviewed
literal source/model contract, real render/private parse parity
and explicit refusal for unknown sources. Other fields can
contain markup, magic variables and transclusions, and the
template namespace includes semantic queries and dynamic
auxiliary models. Lexical absence in a relation field does not
prove absence of arbitrary execution, dependency side effects
or mutation of ParserOutput; missing titles, other namespaces,
permissions, external inputs and runtime changes remain
separate obligations. The review was not a stable whole-wiki
transaction, SQL byte witness or final certificate. No source
changes, new tables/triggers/configuration, activation or #310
change.


### Hosting exception review and exact cleanup completed (2026-12-06)

All eight workflows for 6d767ac passed (native integration run
47698686585). The private review archive
wd-graph-exception-review.eSyPsIoK.zip (SHA-256
61b56a0df82c3b4d6dbe3e02a783cd8a1d7b907c78ac27052450cf6bd586060b)
reports 15 FR and 4 EN nonargument-observed sources, plus two FR
correction-verified sources. Both six-model contracts stayed
stable. The no-call evidence comes from actual private parses,
with matched template fetches and SQL byte comparisons. It remains
revision-specific; it is not an independent proof for arbitrary
negative pages, nor permission to reuse a historical no-call result.

The application archive wd-graph-exception-apply.8KywVJWu.zip
(SHA-256 b20f9be60580aaf0b4947a141ba974200da99de504e394b75ee10dd7161e0c5d)
has a zero exit status, the same review-plan SHA-256
90fe380285fe328eeb808a95663cf78f3ca397614d4e7347d28c7212d57ef446,
a fresh FR preflight, and exactly two saved and verified revisions:

| Source ID | Parent revision | New revision | Removed bytes | Preserved occurrences |
| --- | ---: | ---: | ---: | ---: |
| 27964 | 253591 | 289638 | 11130 | 20 |
| 34883 | 263609 | 289639 | 139 | 0 |

The saved SHA-256 digests match the planned postimages
cb765b2dfcf115e2c43ee8ba5c2b1b59b826c39bcf647c38b6bd542a32484d3c
and 95c8e77378e4b92bcf07a394c23a55e3a92acb235e0ecf411e07008dc139e7c3,
respectively. Both saved rows report matching native projection
and SQL storage. Do not reapply the corrections. No other source
edit is reported in this campaign. The current archive contains
a FR preflight only; the EN observations come from the separate
prior bilingual review archive.

Next, rehearse the existing positive literal, template-fetch and
SQL byte witnesses across the real main namespace before installing
the staging schema. Count and review any new/changed no-call source
rather than grandfathering it. Compare target terminal identities
and observed kinds across the completed inventory. Report failures
as unresolved, never absent edges. A bounded unlocked scan, even
with matching counts and stable models, is NOT a simultaneous
snapshot. This preflight does not certify coverage or activate
readers. The eventual final clean-epoch boundary, capture contract
and residual non-template runtime inputs remain obligations. No
new schema, settings, trigger, or change to #310 in this step.


### Complete real source-evidence rehearsal after cleanup (2026-12-06)

All eight workflows for 9b8cfb6 passed (native integration run
47701221598). The actual hosting archive
wd-graph-source-evidence.l65uhnit.zip has SHA-256
c9187c35f47b439535675a3c900becc85dd2912bb356ffd6ff9f6061ab451ec6
and exit status zero. Independently validate all four stream hashes,
strictly increasing unique page IDs, aggregates and terminal tuples.
Both 100-page pilots are identical to the corresponding full-run
records. The four reports use the same reviewed plan and nine runtime
file hashes, including the private projection and installed variant.
The two exact cleaned FR revision IDs and source digests match.

| Metric | FR | EN |
| --- | ---: | ---: |
| Main sources scanned | 29207 | 8655 |
| Literal agreement | 24303 | 8242 |
| Arguments | 24097 | 8213 |
| Debates | 206 | 29 |
| Reviewed no-call observations | 15 | 4 |
| Redirect observations | 4889 | 409 |
| Ordered relation occurrences | 26788 | 9609 |
| Argument resolutions | 26662 | 9536 |
| Missing resolutions | 126 | 72 |
| Invalid resolutions | 0 | 1 |
| Distinct terminal tuples per source, matching inventory | 26652 | 9527 |
| Distinct terminal tuples per source, revision mismatch | 3 | 0 |
| SQL input agreement observations | 108227 | 37765 |
| Template fetch calls | 52299 | 19579 |
| Individual unresolved sources | 0 | 0 |
| Full-run elapsed seconds | 1142.334 | 199.654 |

Both scans exhausted their bounds; start and end count and upper
bound agree, as do the model contracts at entry and exit. All 19
negative sources match their previously reviewed identities and
content digests; no new negative and no positive without a literal
witness. All reported SQL checks agree. The reported storage totals
count repeated observations, not distinct revisions. The three
FR cross-source disagreements are revision-only: parent IDs 1919
and 28860 saw target 33814 at revision 275702 but its inventory
record is 289751; parent 34441 saw target 6019 at 289729 but its
inventory record is 289487. These are compatible with concurrent
editing, not demonstrated graph corruption or missing relations.
No terminal kind or missing-in-inventory mismatch. The same kind
does not establish the same source revision. Terminal tuples are
deduplicated per source, so their counts differ from edge counts.
The EN invalid occurrence belongs to source 8733 revision 33459.
Retain it and the 198 missing-target occurrences in the relation
inventory; do not silently turn unresolved targets into child IDs.

Do not rerun this long unlocked scan just to obtain a zero-mismatch
report. The next limited diagnostic should reobserve those five
FR sources and the EN invalid occurrence, and inspect actual SQL
capture metadata before deciding how to test the staging schema.
Only a capture-backed coherent scan and final transactional
boundary can establish an initial SQL coverage gate. Deployment
and non-template parser/runtime inputs remain separate proof
obligations. No authority or production DDL has been issued.


## Explicit experimental installation campaign

`maintenance/RunArgumentGraphCampaign.php` is a dedicated CLI only. Use
a pinned private extension checkout and private wiki configuration, with
the actual MediaWiki 1.43 runtime. No web-request registration or
LocalSettings change. The default `--mode status` is metadata-only.
Every invocation requires `--language fr|en` and the same private
32-hex `--campaign-id` chosen before installation. Do not lose that
identifier. Do not run during a schema migration, deployment, backup
restore, independent graph writer or other DDL. Back up the wiki first.

The explicitly confirmed `--mode run --confirm install-experiment
--state /absolute/private/directory/fr.json` creates the three graph
tables and 21 triggers on a previously clean, unprefixed MariaDB
database. No page edits, SMW changes or runtime readers. The state
directory must have mode 0700, the state file mode 0600. The CLI
checks the language, selected database, engine, exact capture
definitions, isolation, disabled binlog, and absence of conflicting
tables/triggers. Metadata visibility and CREATE/DROP/TRIGGER grants
are external prerequisites; the previous hosting preflight checked
these. The tables carry an InnoDB ownership comment containing the
campaign identifier. Cooperating commands serialize with a server
named lock. DDL waits are bounded to five seconds per statement;
DDL commits implicitly, and capture starts as each trigger is created.
Only after all triggers match does reconstruction start.

The fresh projection runs in bounded ID batches; each source read
commits before the locked candidate write, with three attempts for
races. The state cursor advances after committed batches of 50. A
crash within a batch replays it. Resume with the identical command,
state and token; the saved cursor is bound to the database, schema,
capture and runtime digests. A complete installation without a
state file starts from zero. A partial installation must be rolled
back before retry. Use `--restart-scan` to explicitly reconstruct
again, including after a changed private runtime. The journal is
never truncated. A bounded targeted repair campaign uses fresh
projections and exact-token acknowledgements. A global or unsupported
repair scope stops without discarding its dirty records.

The final existing context-bound stored audit includes the independent
literal, fresh projection, template fetch and SQL storage checks and
the short locked clean-epoch boundary. If the journal changed, one
automatic drain/retry is allowed; otherwise any discrepancy stops.
Unwitnessed positive literal sources fail the campaign. Observed
nonargument sources are counted separately, not certified negatives.
Even a successful report is only experimental observations matching,
not a durable checkpoint or permission to activate a reader.
Continuous edits may prevent the long verification from finishing
with a clean journal. Resume after repair; do not disable capture
or block ordinary edits for the entire scan.

`--mode rollback --confirm rollback-experiment` requires the same
campaign identifier and language, not the state file. It removes
only the exact matching trigger subset, checks none remain, then
drops only the three owned experimental tables. Unknown objects or
altered trigger definitions stop rather than deleting another
installation. If interrupted, repeat the rollback command. An install
exception attempts this same guarded cleanup; process termination,
privilege changes, or DDL conflicts can prevent cleanup, so keep
the rollback command available. Failed reconstruction or validation
retains tables, triggers and cursor for diagnosis/resume. Do not
leave a stalled experiment unattended: evaluate save availability
and either resume or roll back. Trigger DDL and trigger execution can
affect normal writes even without readers; the experiment is not
risk-free. Native wiki pages and SMW storage are never intentionally
modified by the installer/rollback. Private parser hooks may run.

The MariaDB integration workflow now tests the actual installer,
ownership and conflicting-trigger refusal, named-lock exclusion,
a real MediaWiki edit, fresh exact-token repair, partial-install
refusal, idempotent rollback and preservation of the edited native
page. No production execution is part of CI. PR #310 remains untouched.


### Bilingual CLI launcher

The first installer CI (47709992889) linted all new PHP files and passed
the SQLite suite. The actual MariaDB installer failed before DDL on
raw result handling: MW 1.43 fetchRow() returns an array. Use
fetchObject() for object access, and use MW's tracked named-lock API
so connection loss cannot silently discard the cooperating lock.
DDL has explicit schema-change and no-retry flags.

The launcher `maintenance/runArgumentGraphCampaign.py` runs the two
wikis in one invocation, EN first as the smaller canary, after both
readiness checks and distinct database identities are confirmed.
Use the private detached checkout, PHP 8.4, and the actual installed
MediaWiki path. Supply the actual farm selectors: either separate
`--fr-config`/`--en-config` files, `--fr-wiki`/`--en-wiki`, or
`--fr-server`/`--en-server`. The latter also populates HTTP_HOST
in the private CLI process. Example (replace the path/selector
placeholders with the hosting values):

    python3 maintenance/runArgumentGraphCampaign.py \
        --mediawiki /absolute/farm \
        --directory /absolute/private/campaign \
        --php php8.4 --fr-wiki FR_DB --en-wiki EN_DB

Default mode is read-only readiness. This is included automatically
before explicit `--mode run --confirm install-experiment`; no separate
SSH intervention is necessary. `ArgumentGraphSettings.php` includes
the original settings unchanged, then replaces exactly one queued
Wikidebates manifest with the private checkout at MW_SETUP_CALLBACK
before extension registration. It refuses an existing custom setup
callback or an ambiguous/missing extension registration. Do not edit
the production LocalSettings or extension directory.

The launcher writes a private campaign plan and distinct stable tokens
before DDL, passes the preflight database fingerprints into every
mutating process, preserves per-wiki cursors, and archives structured
reports even on failure. Raw CLI logs, config paths, tokens and cursor
files remain outside the uploadable report ZIP. Treat them as private.
A failed EN campaign prevents starting FR. Resume with identical
arguments and directory; use `--restart-scan` only for an intentional
full rescan. Explicit `--mode rollback --confirm rollback-experiment`
uses the same directory and selectors. After a successful rollback use
a new campaign directory for any new installation. The existing
single-wiki CLI remains available for emergency independent rollback.
No reader, checkpoint, SMW property, config parameter or PR #310 change.


### Repair-only recovery after a completed reconstruction

Use the same private campaign directory and selectors with the explicit
`--mode reconcile --confirm reconcile-experiment` launcher mode. Both
completed FR/EN scan states, original database fingerprints, ownership,
schema and capture definitions must match. This does not reinstall
anything, reset cursors or repeat a full validation. It drains the
existing dirty journal with fresh targeted projections, retries only
the short locked boundary if new ordinary tokens arrive, reports
structural gaps and bounded unresolved relation occurrences by numeric
ID, then independently re-observes those affected sources outside the
lock. Unknown target kinds remain unresolved rather than becoming
negative edges. A blocked report is archived and the launcher exits
nonzero after both wikis have been processed. The runtime binding is
not silently changed. The previous scan is not a new certification:
even a clean short boundary cannot replace full independent literal,
fresh and storage evidence, and no checkpoint or reader is enabled.

This recovery mode specifically addresses the 2026-12-07 campaign:
the EN full audit matched; the FR full audits completed but the dirty
journal filled during both long passes. The short reconciliation
should identify remaining target/structural blockers before any
additional full validation, not attempt to infer completeness from
aggregate old reports.


The 2026-12-07 targeted probe identified the two original literal exceptions
and all three unverified target occurrences as the escaped table opener
problem already fixed on main. Reuse that exact TemplateSyntax version;
the literal witness also accepts a single exact trailing __NOINDEX__
directive, without accepting arbitrary trailing text or another template.
The explicit reconciliation-only launcher flags `--refresh-fr` and
`--refresh-en` accept up to 100 known page IDs. The maintenance command
records ordinary journal tokens for the current/previous identities,
uses the existing repair scope to refresh incoming relations, and
independently checks the requested sources. Already deleted test pages
without graph state or orphan edges are reported as excluded.
No source page is edited, no checkpoint is issued, and the original
runtime binding is not rewritten. A clean targeted report is not a
full-corpus audit or certification.


### Synchronization with main and the v3 title projection

The completed 2026-12-07 targeted reconciliation on b648136 observed
24,319 FR and 8,246 EN states, 26,788 FR and 9,609 EN edges, a clean
journal boundary in each wiki, no structural gaps or unresolved
targets, and independent agreement for every requested permanent
source. Five temporary test pages were excluded. These observations
were on the old v2 projection and were not a checkpoint.

Main's automatic displayed-title changes introduce the v3 projection.
Keep its raw target identity and explicit automatic-title origin,
while retaining the graph-specific multiple-call check and detailed
output inspection. The independent literal decoder now tracks title
origin in the same way. Graph relation rows still store ordered raw
target identities, not mutable display labels. No graph table or
capture DDL changes are needed. Do not silently relabel old v2 states
as v3: the format and runtime contracts must be validated on the
current deployment before any reader activation. Reuse the installed
tables and ordinary journal; a version transition must refresh and
verify the existing rows, not reinstall the schema.


### Verified single-pass migration of the existing installation

Use the original campaign directory and selectors with
`--mode migrate --confirm migrate-experiment`. No table or trigger DDL is
performed. The existing completed scan must belong to the same owned
database, capture and schema. An explicit runtime transition atomically
starts a new cursor, retaining the previous runtime digest; an interrupted
verified scan resumes only with the same current binding. EN is the canary:
FR is not started if EN stops or reports a blocker.

The v2-to-v3 transition does not just relabel old states. Each bounded
chunk of up to ten sources is freshly projected once with traced template
fetches, outside writer locks. The existing GraphStore write preserves
identical ordered edges. Before the chunk commits, the existing independent
stored audit checks source/target identities, redirect hops, literal
occurrences, SQL row bytes, and observed source/template storage, reusing
the prepared projection rather than parsing a second time. Unknown positive
literal evidence, unverified input storage and hidden sources stop the
chunk; no cursor is advanced for rejected work. Physical exclusions use
the existing locked deletion check and must leave no source rows.

Ordinary dirty tokens remain pending until the existing repair campaign has
verified its affected sources and acknowledged the exact tokens. The final
short reconciliation reports gaps and unresolved relations. The command
does not repeat two full fresh validation passes after migration. A
successful result is `experimental-migration-observed`, not a first
checkpoint: completeness of mutation capture, no-call evidence, and
compatibility with the actual web runtime remain separate obligations.
The migration is also not a scheduler; automatic renewal and reader
activation must be explicitly implemented and tested afterwards.


#### Cross-batch terminal check and explicit migration restart

The first production v3 migration stopped on `terminal-state-mismatch`:
a source can reference a target whose state will be refreshed in a later
batch. The strict stored audit remains unchanged by default. Only the
verified migration path defers checks of terminal graph states outside
the current batch. All current public identities, literal occurrences,
redirect hops, input bytes and actual edge rows are still checked per
batch. The verified dirty repair follows the same rule.

After migration and ordinary journal repair, check every resolved
argument and wrong-kind terminal from compact SQL rows, including the
last hop of redirects. This read-only scan runs in the same primary
snapshot before the existing clean-epoch lock. A new dirty token or
different epoch vetoes the observation. Missing, stale, expired,
malformed or wrong-kind terminal states and budget exhaustion block
migration success. There is no second parse of the corpus. Report
terminal counts, bounded numeric source IDs and scan duration.

If a corrected runtime must resume an unfinished verified migration,
use the explicit `--mode migrate --confirm migrate-experiment --restart-scan`
once. This resets only the bound cursor, never drops or reinstalls
tables, and refuses a different database, schema, capture or campaign.
Subsequent invocations omit `--restart-scan` to resume the same runtime.


#### Initialized runtime binding

Model inspection can lazily initialize namespace settings in the CLI
process. Record the runtime after model inspection and commit, check
stability, and compare that initialized digest again at reconciliation.
The 2026-12-07 EN diagnostic found a change confined to NamespaceAliases
and NamespacesWithSubpages; all other observed digest components stayed
identical. The old cold-bound completed migration can be resumed with a
reviewed exact digest pair using
`--resume-initialized-en COLD_SHA256:INITIALIZED_SHA256` in migrate mode.
This is mutually exclusive with restart. The PHP command verifies the
complete verified cursor, original owner/database/schema/capture, exact
current cold and initialized digests and settings-only initialization
change before saving a new binding. A repeat with the exact same bridge
is idempotent. No graph rows are relabelled and no cursor is reset.
The maintenance-only change preserves the graph and parser runtime
source hashes. An unrelated runtime change is not eligible for this
bridge; no checkpoint is granted by migration or the bridge.


#### Complete parser initialization before binding

The subsequent EN probe demonstrated that construction of a private
parser registered the five Interlanguage handlers for OutputPageParserOutput,
EditPage::showEditForm:fields, SkinTemplateOutputPageBeforeExec and
ContentAlterParserOutput. The dependent Interlanguage extension registers
these once in wfInterlanguageExtension, invoked by ParserFirstCallInit
in the MW 1.43 Parser constructor. FR did not change its runtime during
six sampled projections. Construct private parsers twice (without parsing
pages) after model inspection and require a stable complete fingerprint.
Keep every hook in the fingerprint. No projection or graph source file
changes, no manual hook registration and no disabled guard.

The same explicit reviewed pair recovery also supports the observed
model-initialized to parser-initialized transition, only if the saved
digest is exactly the observed pre-parser digest and the only changed
digest component during parser construction is hook_descriptions_sha256.
The supplied final digest must match exactly, as must the existing
installation and complete cursor. Prior initialization bridge retained.
Unexpected runtime drift after repair is reported structurally and still
blocks the migration.


### Bounded periodic staging maintenance (not reader activation)

The explicit launcher mode `--mode maintain --confirm maintain-experiment`
requires the original bilingual campaign, completed verified migration
and the exact initialized runtime, database, schema and capture digests.
It is intended for a private checkout scheduled by the operator. It
does not install the cron, change LocalSettings, reconstruct the corpus,
or issue or extend any checkpoint. An existing checkpoint is refused.
Do not run it during a deployment, schema change or independent graph
writer.

Each invocation gives ordinary dirty identities priority. If the queue is
empty, it selects up to 50 observations expiring within the next hour,
earliest expiry first, and records ordinary durable refresh tokens.
The verified repair worker uses ten-source transactions, exact token
acknowledgements, and fresh literal, template and SQL evidence. A template
change may still require a large fanout. No whole-corpus parse or terminal
coverage scan is done on idle passes. A pending or blocked journal is
never cleared as a shortcut. This is candidate maintenance, not a proof
of complete capture or of permanent graph freshness.

The optional `--repair-rounds` (1–100, default 3), `--renew-limit`
(0–100, default 50) and `--renew-before` (0–1209600 seconds, default 3600)
are available in maintain mode only. A round retains the existing
maximum scope/chunk bounds; it is not a wall-clock deadline. A second
launcher is excluded by the existing private lock. A blocked or failed
individual wiki does not prevent attempting the other after both
database preflights succeed. Status `pending` is retryable, `blocked`
or `stopped` needs review. Neither `idle` nor `processed` certifies
coverage. The last 48 paired reports and private logs are retained
under `maintenance-runs`, separate from migration history. To check
terminal coverage explicitly, use reconciliation with `--verified-repair`.
A changed runtime must be reviewed before reusing a migration binding.


### Compact checkpoint readiness and renewal sizing (read-only)

Use `--mode assess` with the original launcher directory and selectors.
The command requires the completed verified migration cursor, exact
initialized runtime, original owner, database, schema and trigger
metadata. It does NOT repair, acknowledge, reset, publish, or install
anything. The report counts all state expiries (including no-native-call
states), expired and due within 5 minutes, 1 hour, 6 hours and 24 hours.
The counts are cumulative, not disjoint. They size the periodic worker
without parsing the corpus. Both languages are assessed independently
after both database preflights. A blocked wiki makes the paired command
exit nonzero, but the other is still assessed.

On a clean journal, the compact structural and terminal checks run in
the same RR primary snapshot, before the short current clean-epoch lock.
A new token or changed repair epoch vetoes the observation. The
prospective deadline is at most the earliest source expiry and
`--assess-seconds` (1–3600, default 300) from observation start.
The context is rechecked after releasing the SQL locks. A returned
`observed-clean` report is only a historical observation: it does not
grant a production certificate, and a later publication must repeat the
atomic boundary with a reviewed production capture/runtime contract.
The existing migration report and deployment review remain mandatory.
No source/renderer/manifest/schema bytes change in this maintenance-only
step, so the existing v3 private runtime binding can be reused.


### Renewal sizing and atomic checkpoint publication primitive

The real FR/EN observations of 2026-12-07 have a clustered expiry on
2027-01-06: use a configurable early-renewal window rather than waiting
for the last hour. The existing per-pass limit of 100 is unchanged.
The window can now be up to 14 days; default remains one hour.
Assessment counts include 7-day and 14-day cumulative windows. Worker
reports include elapsed repair and total pass times and pending counts
before and after (separate observations, not a transactional seal).
A proposed starting cadence is 15 minutes with a 7-day horizon and
100 renewal identities per wiki per pass; this is a capacity estimate
only, subject to measured repair throughput and ordinary edit priority.
Do not install an automatic task during deployments or until explicitly
authorized. No TTL is artificially extended.

`ArgumentGraphCheckpointAssessment::publishReviewed` reuses the full
compact assessment, checks the expected epoch, and writes the bounded
checkpoint in the SAME transaction as the short clean-epoch locks.
It cannot overwrite a foreign or inconsistent checkpoint. Tests use
a real disposable MariaDB installation and verify the committed control
row in an independent session. No CLI path invokes it. Production use
still requires a reviewed runtime transition, a caller that can manage
owned checkpoints safely (the experimental installation currently
refuses published checkpoints), complete deployment/permission/capture
review and cache/fallback coordination. This helper cannot by itself
grant reader authority, and historical assessment reports never grant it.


## Versioned maintenance compatibility (opt-in)

The legacy reviewed descriptor remains exact-runtime only. A separately
reviewed descriptor may additionally contain `maintenance_compatibility_sha256`,
from the stable initialized CLI preflight, while retaining the original
`maintenance_runtime_sha256` for provenance. Both PHP and the bilingual launcher
require the compatibility observation when this field is present. The additional
field changes the maintenance/reader contract; it must not be copied into an
existing production review without a coordinated, independently approved handoff.

The first compatibility profile excludes only a well-formed ordinary
`CacheEpoch` setting. It does not exclude other settings, PHP files, extension
manifests, hook registrations, permissions, native configuration, schema or SQL
capture. The full runtime digest remains available and is still used to detect
changes during a single maintenance pass. Cache/reader visibility and generation
checks are not relaxed. Do not downgrade CacheEpoch to resurrect old HTML.

Once both database identities and readiness have been checked, a runtime-only
preflight mismatch for one wiki no longer prevents a compatible wiki from
renewing its own reviewed seal. The launcher reports the affected wiki as
`runtime-mismatch` and exits unsuccessfully; it never repairs or acknowledges
tokens for that wiki. Wrong database identity, incomplete readiness, and
malformed review descriptors still stop the entire operation. Existing seals
on a skipped wiki are not extended by the launcher.

This profile is a foundation, not a general deployment transfer procedure.
Changes to the hashed PHP or manifest bytes still require an independent
review. Deployment locking, staged transition and rollback of private review
files must be coordinated with the farm deployment process before activation.


The reviewed launcher in the canonical production farm automatically reexecutes
under the existing shared farm deployment lock. It requires the updated Farm
lock helper and reloads the launcher after acquisition. A deployment that
already holds the exclusive lock may run maintenance under its inherited
descriptor. The launcher passes the deployment and campaign descriptors to
PHP subprocesses, so terminating the Python launcher does not deliberately
release a lock while a PHP child still runs. Other paths (including disposable
CI checkouts) retain the existing campaign lock behavior. Lock contention is
a bounded skipped run, not a reason to revoke a valid certificate; operators
must still keep deployments short and resume maintenance afterward. Direct
PHP invocation and noncooperating deploy commands are not covered by this
launcher integration.


### Explicit reviewed deployment handoff

For the same completed installation, the normal reviewed launcher accepts an
optional `--fr-previous-review` and/or `--en-previous-review` with the immutable
private predecessor descriptor(s). The current `--fr-review`/`--en-review`
must already contain the independently approved target reviews, and configured
web reader authority must match the target. A changed web deployment requires
a new reader review. No change of campaign, database, schema, SQL capture or
producer provenance is allowed; a handoff cannot promote maintenance-only
authority to a web-reader domain. This is not a means of approving changed
projection code. A release with incompatible projections needs independent
validation before the target descriptor can be supplied.

The production launcher acquires the exclusive deployment lock for handoffs.
Existing campaign and database locks remain mandatory. After normal verified
repair and compact assessment, the exact old seal may be replaced in the same
MariaDB transaction, advancing the graph generation. If already transferred,
retry renews the target without advancing solely for the retry. If unsealed,
ordinary clean publication resumes. An unrelated seal, dirty journal, expired
source or inconsistent installation cannot be adopted. Failure after binding
revokes only the expected old or new seal; no dirty token is discarded.
Rollback uses the independently approved original descriptor as target and
the newer descriptor as predecessor, with the original compatible runtime
restored and the reader configuration matching. It never restores SQL rows
or old cache generations from a historical report.

The two wikis are separate transactions. Retain both private reviews until
the corresponding production handoffs and HTTP checks succeed. The launcher
does not edit LocalSettings, switch Git refs, or reload PHP-FPM. The Farm
deployment workflow must orchestrate these operations and retain a durable
recovery intent before any changes to production configuration.


### Durable handoff intent and cron recovery

A coordinated release may stage an intent before changing active private
review files. Use the existing bilingual reviewed launcher with
`--stage-review-handoff --confirm stage-reviewed-graph-handoff`, a positive
checkpoint lifetime, both original active review paths, and an independently
approved `--fr-next-review` and/or `--en-next-review` in separate private files.
This validates the original campaign and active runtime, then atomically
persists `review-handoff.json` in its private directory. It does not repair
or publish any graph rows. Repeating an identical preparation is harmless.

After staging, the normal cron invocation needs no new arguments. It
recognizes only the old or the new descriptor recorded at the unchanged
active path, chooses the opposite approved descriptor as predecessor and
uses the exclusive Farm deployment lock. A different active review is
refused. The PHP command still checks the exact target runtime, installation
and configured reader authority. If a deployment was interrupted or reverted,
ordinary maintenance can renew whichever recorded endpoint matches the live
configuration and runtime, without recreating historical graph rows.

Keep the intent until the coordinated deployment has checked the HTTP
workers and cache behavior. Then use `--complete-review-handoff --confirm
complete-reviewed-graph-handoff` with the usual positive reviewed maintenance
options. Both wikis must renew successfully, and affected active reviews
must all be on the same recorded side. The intent is archived privately only
after success. Explicit predecessor options cannot be combined with a
pending intent. Explicit revocation remains available for the active exact
contract. No runtime or web approval is manufactured by this mechanism.

The initial installation of this launcher is a one-time bootstrap: the old
launcher does not understand these intents. Do not rely on this recovery
mechanism when rolling back to code predating the feature.


### Narrow static ResourceLoader compatibility

Before the first production activation, the compatibility profile is extended
to version 2 (separate hash domain). The full runtime hash still binds every
original manifest byte. Only the Core manifest's static file lists inside
existing ordinary ResourceLoader modules may differ: literal relative JS,
CSS or LESS paths, no callbacks, custom classes, data files or unknown module
fields. Module identity, field presence, dependencies, messages, hooks,
autoloading, permissions, other settings and all other extension manifests
remain bound. All PHP source hashes remain exact. A new module or new server
behavior is not inferred safe from its name. This avoids a repeat approval
for an ordinary static asset-list adjustment while preserving conservative
review for anything else. The initial production review must bind the actual
v2 observation; the earlier experimental v1 digest is not accepted as v2.


### Select an already approved shared descriptor

With the optional Farm shared-settings helper installed and verified on
both HTTP and CLI runtimes, the deployment can use the existing reviewed
launcher with `--select-review-handoff forward --confirm
select-reviewed-graph-handoff` (or `reverse` after restoring the old
compatible deployment), its normal positive checkpoint lifetime, and the
same active review paths. Stage the intent first. Hold the exclusive Farm
lock across checkout, configuration and worker verification. Explicitly
select only after the actual approved target code, permissions and web
workers have been verified; the CLI preflight alone does not attest
PHP-FPM. Do not retain an incompatible reader seal through an unreviewed
projection or permission change.

The command checks both database identities, target runtime observations,
and the active shared descriptor's path and content digests before writing
anything. The selected direction is persisted before atomic replacement
of the recorded private files. Fresh PHP preflights check the selected
configuration before ordinary verified SQL repair and publication. If
interrupted, regular cron may finish the expressly selected direction only
when both target runtimes and affected shared review sources match; it
does not infer an approval or a new direction from a deployment hash.
A different target runtime or source defers selection. Existing independent
renewal of compatible active reviews remains available.

After the coordinated HTTP checks, complete the same intent. A pending
selection cannot be completed in the opposite direction. No Git checkout,
PHP-FPM reload or production LocalSettings migration is performed by this
command. The initial bootstrap and deployment-specific worker verification
remain external obligations.


### One-time bootstrap of the new maintenance protocol

The pre-upgrade launcher cannot stage a new durable intent. Revoke the
exact old reader/maintenance seals using that launcher under the exclusive
Farm lock **before** changing the runtime, retain the original private
descriptors, and install the shared review settings helper without changing
the active descriptors. After the candidate is installed and the actual
runtime/HTTP workers and independently approved new reviews are verified,
the new launcher accepts `--bootstrap-review-handoff --confirm
bootstrap-reviewed-graph-handoff` with the ordinary positive maintenance
options, original active paths and separate approved next-review paths.
It refuses a new bootstrap if an affected old checkpoint is still published.
It validates both installations against the actual schema/capture and
approved target runtime and the active shared review source, even though
the obsolete active runtime no longer matches.

The direction and intent are persisted together before private file
replacement; the normal cron can recover the same selection after a crash.
The normal stage mode still requires the active runtime to match; neither
mode issues an approval or accepts an unrelated schema. All selection
preflights additionally compare exact schema/capture and a consistent
control row before replacing private files. Ordinary non-handoff cron
does not perform these extra schema observations. Before rolling back to
code predating this protocol, explicitly restore the original descriptors
and verify the old code/runtime and reader source; the old launcher cannot
read a new intent. Do not infer safety from the absence of a seal alone.


### Explicit deployment acceptance hold

A coordinated release may need to prevent ordinary cron from reopening a
selected review before HTTP acceptance has succeeded. Under the exclusive
Farm lock, the deployment coordinator can atomically persist
`deployment-review-hold.json` in the same private campaign directory as
`review-handoff.json`. Its complete schema is
`{"version":1,"id":"<32 lowercase hexadecimal characters>"}`.
Use the existing private state writer (0700 directory, regular 0600 file),
a fresh random ID and a durable release record. Never replace an unrelated
hold or unlink it on timeout.

With the hold present, positive `maintain-reviewed` calls without an
explicit matching `--deployment-hold-id` return 75 before PHP graph
maintenance or descriptor selection. This applies even when a pending
forward or reverse handoff would otherwise be automatically recovered.
A matching override requires the exclusive Farm deployment lock in
production. Invalid, stale or mismatched hold IDs never authorize a pass.
Malformed private state fails closed. Revocation with zero seconds remains
available, including for a malformed hold.

The coordinator must retain the hold across checkout and any interruption.
It still needs the ordinary independent review descriptors, installation,
runtime and SQL certificate checks; the hold is not a new approval.
Before changing incompatible code, revoke the existing exact-owned seal.
Use the normal reviewed stage/select/complete protocol with the recorded
hold ID for positive maintenance. If HTTP acceptance fails, revoke the
selected exact-owned seal and leave the hold in place. After successful
HTTP checks and completed handoff, the coordinator may atomically archive
its release receipt and remove the exact hold under the same exclusive
lock. Ordinary cron then resumes without changing its command.

The hold alone does not revoke a live certificate, run a deployment,
or prove what PHP-FPM serves. It must not be used across a checkout that
predates this hold protocol. An unrelated direct Git or PHP maintenance
command is outside the cooperating orchestration. This primitive is
opt-in; existing cron behavior is unchanged when no hold exists.


### Maintenance compatibility profile v3 (anonymous hook identity)

MediaWiki 1.43's human-readable closure descriptions contain process-local
object IDs. The runtime observation now preserves all hook names and ordered
handler descriptions, replacing an anonymous closure token only after matching
it to the actual registered object in the same HookContainer. The object ID
is never included in the replacement digest. Source file bytes and location,
static/binding scope, safe by-value captured data and supported extra
arguments are bound. The observation never executes callbacks or creates
hook services for this purpose. The read-only adapter is explicitly scoped
to MediaWiki 1.43's cold and normalized registration structures.

Unsupported closure state (objects, references, mutable static locals,
unreadable/ambiguous source, or an unknown registration) makes the runtime
incomplete. The private CLI exposes the hook fingerprint profile and a
sanitized unavailable count; it does not print private source or capture
values. Defining files are conservatively bound in full, including imports
and local helpers. This is diagnostic evidence, not proof of arbitrary
runtime behavior or of PHP-FPM's loaded OPcache bytes.

Existing v1/v2 approved digests cannot authorize v3. Prepare independent
FR and EN target reviews and use the coordinated Farm release transition.
If the old process-local IDs cannot reproduce the previous approval, use
only the explicitly approved revocation-only predecessor bootstrap with
the old exact-owned checkpoint revoked and the target installation and
runtime verified. Never regenerate a review solely from an observation or
restart the completed SQL migration to accommodate the new profile.

## Reviewed expiry-only renewal (cache longevity)

The reviewed maintenance pass may revalidate a due projection without
advancing the repair generation, but only on the already live, clean,
matching reviewed contract. It prepares at most ten fresh private
projections at a time; under the control and both dirty-range locks it
requires a still-live prior expiry, identical complete state (except
expiry), identical actual ordered edge rows, current source/dependency/
target identities, and the same independent post-write audit without
terminal deferral. It updates only `wagp_valid_until`. No synthetic dirty
identity, acknowledgement, graph edge rewrite or new certificate is
permitted on this path. All ordinary mutations, exclusions, disagreements,
expired baselines and unproven observations retain the existing journal
repair path. Real edits take priority. A refused chunk rolls back entirely;
a database/runtime error is not silently treated as a successful no-op.
The ordinary checkpoint assessment still runs before renewal of authority.
This does not change the global epoch behavior of actual repairs. See #398.

## Reviewed complete reverse cache witnesses

The existing graph-render cache v2 proof is still valid only in its exact
certified generation (and only in the same reviewed runtime/reader contract).
Successful complete parent-navigation reads may record a v3 proof containing
a canonical digest of the entire reverse closure, including all incoming
resolved edges and a positive witness of zero incoming edges. The query uses
the existing `wage_child_parent` index, checks current staged/core identities
and is bounded to 2,000 nodes and 10,000 rows. Failure to obtain a complete
digest keeps the existing v2 behavior. Combined or unsupported readers,
including recent portals, remain generation-bound unless every graph read
has a complete reverse witness. V2 entries are never promoted on replay.

Ordinary same-generation hits keep the original admission queries. For an
older v3 proof, only a strictly newer clean certificate of the same contract
can trigger a fresh digest comparison; a different digest or an incomplete
closure refuses the hit. New parents outside the original closure, including
the first parent of an orphan, cannot be missed. Current outer identity,
current node identities and anonymous permissions, and the final live fence
are checked exactly as before. No old proof or cached bytes are rewritten,
no TTL is shortened, and no new table, job or configuration is required.
Consequently repeated reads of a still-valid old-generation proof repeat the
bounded comparison; a shared result cache is deliberately not introduced.
Runtime changes still require the existing coordinated release/reader review.

The disposable FR/EN fixtures exercise actual ParserCache, Vector and Minerva
HTML, direct and HTML-derived reading fragments, independent edits, dirty
and expired certificates, changed relations, permission denial, contract
mismatch and first-parent invalidation. The native graph workflow includes
the targeted CLI regression; the ordinary Farm HTTP suite also runs the
separate targeted mutation sequence before its existing full regression.
