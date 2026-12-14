# Dependency observation v1 — separate first delivery (#403)

This PR extracts only the observation index, its bounded two-pass build,
independent row-set audit, owned MariaDB schema lifecycle, and optional
transactional maintenance from the longer laboratory PR #449. No scoped
publication, new graph reader, cache credential, or change to the
ordinary planner is included. Normal scheduler flags and runtime
readers remain unchanged. Other graph writers advance the existing
epoch and therefore make an unmaintained observation stale.

## Reviewed CLI

Use the existing private campaign launcher, named lock, reviewed
deployment and completed migration state. Actions are explicitly
selected by mode dependency-observation, action
status/install/start/step/discard/audit/compare/recheck/rollback, matching confirmation
dependency-observation-<action>, and the existing language, campaign ID,
expected database and reviewed maintenance descriptor. Only step has a
1–100 source limit. A completed generation cannot be silently rebuilt
or adopted. The separate schema contains no publication table.

The optional maintain-reviewed flag maintain-dependency-observation
requires positive reviewed maintenance without handoff and confirmation
maintain-reviewed-graph-observation. It uses the existing verified
ten-source writer, synchronizes a still-current generation/build in
the actual graph transaction, and runs at most one 100-source build or
audit step after editorial work. Full audit is explicit, never periodic.
The observation can be disabled by removing the optional flag and using
the ordinary confirmation. Neither mode creates a new reader contract.

Known pre-write budget/shape refusals of the optional shadow index
cancel only its nested transaction; the actual independently verified
repair commits with a newer epoch, which makes the observation stale.
Missing/stale generation or missing/conflicting schema does not prevent
ordinary verified repair. Unexpected SQL/transaction/graph errors,
invalid writer boundaries and post-write invariant failures are not
swallowed. The existing maintenance failure and revocation path applies.
No completed-generation marker is authoritative even when current.

## Before deployment

Run the full checks on current main, independently review the modified
runtime fingerprint and the installed contracts, and verify bounded
maintenance costs. Install only the owned optional schema on FR and EN
after the reviewed deployment is installed. Start the build explicitly,
enable the optional maintenance mode by the reviewed launcher, measure
and independently audit the result. Do not enable HTTP/cache use.
A failed or stale index can be discarded/rebuilt explicitly without
changing graph tables, triggers, or the ordinary certification.

## Separate bilingual observation companion

Use runArgumentGraphDependencyObservation.py for explicit actions and
observation maintenance. The native runArgumentGraphCampaign.py stays
byte-for-byte identical, so an ordinary reviewed deployment handoff
can resume on either side of the release. The companion reuses the
native campaign/review/lock/hold functions. It requires the deployed
checkout, both shared reader descriptors, original distinct databases,
and exact runtime/installation/configuration preflights before either
action. Both modes refuse pending handoff and deployment hold. Private
receipts use the usual formats and bounded maintenance retention.
Ordinary cron remains unchanged until a separate reviewed switch.

An explicit audit succeeds only for two ready, current observations with
`detail.status=matching`, equal nonnegative expected/actual row counts,
and zero missing/extra rows. A different or unavailable audit, incomplete
counts or a stale generation blocks the bilingual command. The private
report retains the four aggregate counters, not dependency content. This
is still a snapshot observation, not an authorization to serve readers.

After a successful independent audit, the explicit `compare` action
(`dependency-observation-compare` confirmation) samples stored identities at
both source-ID extremes and up to three distinct observed dependency roles.
At most eight cases including a combined batch compare exact source IDs AND
reason sets, not just counts, using the existing planner and index lookup
in the reviewed MariaDB repeatable-read snapshot. The case order alternates
which method runs first. The action stops between cases after five seconds;
each individual scan retains its existing row budget (not a hard timeout).
It checks the clean fence and current generation before and after the
snapshot. The report exposes only aggregate case counts, elapsed
microseconds and examined rows. It never writes a journal token, changes a
page or activates the index. This small deterministic sample is not
representative performance evidence or a proof of complete reader scope.

## Retain exact rows across reviewed deployment

Checkpoint revocation in the existing native handoff advances the graph
epoch even when no dependency changed. The explicit `recheck` action
(`dependency-observation-recheck` confirmation) is available after the
reviewed handoff has completed. It is not an implicit scheduler action.
Under the existing graph epoch lock it retires a stale completed marker
and starts the existing exact audit at zero over the union of graph and
index sources; or restarts a stale audit with no retained audit credit.
It does not delete or rewrite index rows, change graph data, or issue
any certificate. A current generation or current build is unchanged.
A stale partial fill, missing/conflicting control state or invalid count
refuses. Only completed exact bounded verification can publish the new
observation generation. If the rows really differ, the audit stops; an
explicit discard/rebuild is then required. Never restamp a stale marker
based solely on a successful deployment or an epoch difference. FR and
EN may have different states; each receipt must be checked separately.

## Automatic retained-row verification in opt-in maintenance

After a deployment advances the epoch, an otherwise idle observation pass
may start the existing exact retained-row audit, or restart a stale audit
from zero. It never starts an empty index or adopts a stale partial fill.
Editorial work has priority, and each pass still executes at most one
100-source step. A deterministic periodic audit mismatch parks its build
as `audit-failed`, preserving all rows and refusing reader authority. The
worker does not repeat that failed check each minute. After investigation,
explicit `recheck` can restart the parked audit from zero; discard/rollback
remain explicit. This is not a full-audit-free generation adoption or a
new source of planner authority.


## Separate stored capacity and exact audit memory

The maintained row ceiling is 300,000 per wiki, instead of 150,000.
This does not enlarge the 100-source, 5,000-row replacement/audit batch,
the 100,000-state or 250,000-edge reference budgets, or the 20,000-match
lookup budget. Full in-memory fixture initialization remains limited to
150,000 rows. No schema migration or index refill is required.

The explicit independent audit now uses one consistent read snapshot,
keyset batches over the union of graph and index sources (including
index-only orphan IDs), and exact expected/actual row-key comparison.
A dense multi-source batch is split before crediting any result; an
oversized individual source or an exhausted total budget refuses.
The audit binds the completed marker and its declared count to that
same snapshot. Normal repair does not run this full audit each time.
Measure audit elapsed time and peak memory on production-sized data
before claiming an operational speedup.

At completed-generation synchronization, re-read the exact replacement
rows before advancing the marker, as already done for a maintained
build. A failed post-write invariant rolls back the owning transaction.
At bounded audit completion, verify the physical index cardinality once
as well as the credited count. This catches insertion/deletion behind a
previously checked cursor when the total count differs. It does NOT
detect equal-count modification behind the cursor, nor make a completed
generation authoritative for a subsequent plan. A durable mutation seal,
independent initial proof and trusted planner/fallback are still required.


## Reviewed dependency-sealed planner

The optional seal is a separate private maintenance capability, not a
reader certificate. The existing three observation tables and native
editorial journal are retained. The explicit actions use the same
bilingual reviewed launcher, current deployed descriptors, existing
campaign lock and exact action confirmation:

- seal-install / dependency-observation-seal-install
- seal-audit / dependency-observation-seal-audit
- seal-rollback / dependency-observation-seal-rollback

Installation adds one owned singleton table and fifteen exact AFTER
INSERT/UPDATE/DELETE triggers on the graph page/edge and dependency
index/generation/build tables. It does not populate, reset, or replace
any dependency row. The page UPDATE trigger watches only the identity
and dependency projection columns, so identical lifetime renewal does
not invalidate the dependency proof. The native editorial trigger
inventory remains exact and its metadata digest excludes only these
separately recognized exact optional triggers with owned seal storage.
No ordinary maintenance invocation installs DDL.

Every watched DML advances a revision in the same InnoDB transaction.
An exact independent snapshot audit can stamp a unique current
generation, only after rechecking the graph epoch, revision and
generation row under the current locks. It binds the reviewed contract,
exact table/trigger metadata and InnoDB physical table identities.
The latter detect table replacement/TRUNCATE, which bypass row triggers.
If the existing reviewed database account cannot observe the physical
identities, installation refuses before DDL; do not broaden privileges
automatically. Runtime absence or mismatch of the proof selects the
ordinary scan. The model assumes trusted administration of the proof
row itself, reviewed DDL through the maintenance lock, and no hostile
database administrator forging metadata or disabling capture.

The actual GraphRepairBatch planner now consumes the reverse index only
when the proof is current, instead of running GraphRepairScope::plan
first. Every real ten-source chunk takes the existing epoch lock and
rechecks the exact planned witness before writes. The verified writer
checks its actual replacement rows, synchronizes the index and advances
the proof in that same transaction. If an index budget refusal occurs,
the proof is not carried. If a later chunk loses its proof, the refused
chunk writes/acknowledges nothing and the maintenance pass replans with
the ordinary scan using the remaining chunk budget. The exact journal
acknowledgement and independent verification remain unchanged.

On an idle/clean pass with a completed current generation but an
invalid seal, a fresh bounded-memory independent snapshot audit may
adopt the retained rows automatically. A deterministic audit mismatch
is parked for that exact content revision and binding, with epoch zero
(no authority); unchanged failures are not repeatedly audited every
minute. A completed retained-generation recovery may require one
additional exact snapshot audit because previous cursor credit alone
does not establish the mutation proof. No index refill is performed.
Automatic repair of damaged retained rows and stronger interruption
handling remain separate obligations; the ordinary verified scan is the
safe fallback meanwhile.

The private report distinguishes actual indexed plans, scan fallback,
guard refusals, lookup work, repair elapsed time and automatic seal audit.
No performance gain or production activation follows from a fixture
pass. Measure actual end-to-end repair and HTTP first-view latency on
both wikis. This does not activate the scoped HTML/API reader.

Roll back the optional seal explicitly before removing observation or
native graph tables, or reverting to a checkout predating recognition of
these optional triggers. Remove exact triggers first, then the owned
singleton; leave all graph/index rows intact. A partially interrupted
installation never adopts an old proof when adding missing triggers.
Any conflicting DDL requires explicit review rather than silently
replacing or dropping a foreign trigger. A production rollout needs a
reviewed schema migration/rollback and verification of existing
privileges, lock contention, physical identity visibility and audit
runtime. Do not install the optional schema from a draft checkout.


## Reviewed local navigation publication

The next delivery uses the exact audited planner witness rather than
repeating the exhaustive reference audit and planner before every local
publication. The previous unsealed payload remains CLI-only. Production
storage is optional and separately owned; the explicit reviewed
dependency-observation actions are scope-install and scope-rollback
(with their exact dependency-observation-... confirmations). Install
requires the dependency seal; remove the scope table before the seal or
native graph rollback. No ordinary web or maintenance request creates
this table.

The maintenance pass attempts local publication only with the exact
configured reader contract in WikidebatesNativeGraphScopedReadContract
(default false), owned publication storage, and the complete current
sealed plan. It prepares the actual complete dirty scope, independently
checks the literal inputs and calculates the conservative old/new
impact. It publishes only after the epoch lock, fresh sealed planner
guard and exact journal predicate agree. The existing verified writer
consumes those same private projections without replanning or
reparsing; intermediate publication bytes and the seal are updated in
the same transaction. The final chunk removes the publication. Loss
of the proof falls back to the existing verified repair in the same
pass. A stopped process cannot leave open-ended authority.

A sealed payload binds the exact mutation revision, generation and row
count, physical InnoDB table IDs, and exact capture definitions/creation
metadata. The consuming SQL also checks the singleton publication bytes
and complete dirty tokens. This detects equal-count DML changes and
TRUNCATE/recreate outside row triggers. Do not broaden database
privileges for this capability. Reviewed schema/deployment administration
must revoke reader authority before DDL and serialize under the existing
locks; hostile database administrators are outside the trust model.

The current HTML and saved-page ApiParse parent-navigation path tries
this separate proof only after its ordinary global walk is unavailable.
It uses a fresh primary autocommit connection and repeats the same guard
for the recursive traversal, every current identity/visibility batch,
and the final freshness check. Every reached page must be anonymously
readable AND readable by the actual authority. Affected subjects,
unsealed fixture publications, old revisions, previews and
transclusions remain outside the scope. Scoped parser output is
explicitly private/uncacheable and cannot become a shared neutral,
global-epoch, or reverse-cache proof. The move readiness barrier still
requires ordinary current global authority.

The new isolated MariaDB fixture exercises actual owned installation,
sealed producer and maintenance, current parser and ApiParse calls,
permission refusal, equal-count corruption and physical DDL, verified
multi-chunk continuation and final retirement, in FR and EN. This is
not an assertion of deployed HTTP availability. The separate Farm
Vector/Minerva HTTP campaign, actual proxy/cache admission, schema
migration and rollback review, reader configuration/runtime binding and
end-to-end production timings are mandatory before enabling this
configuration on either wiki.

## Direct adoption of retained controls after a reviewed deployment

Once the optional mutation seal is installed, an independent exact audit
can recertify retained rows even if the old generation epoch is stale or
an earlier retained audit has already credited some cursor batches. It
never uses those credits as proof. It checks the entire row set in one
consistent snapshot, requires the old declared count to agree, and locks
and rechecks the full generation/build control, epoch and mutation
revision before retiring obsolete metadata. The generation and mutation
seal become current in the same transaction. The exact counter must
account for each metadata write. No dependency row is rewritten, no
editorial token is acknowledged, and no reader checkpoint is issued.
Partial fills, discards, conflicting controls, and invalid budgets remain
ineligible. The idle maintenance pass prefers this path to restarting a
retained cursor when the seal and binding are available. It does not
perform the full audit in an editorial repair pass; production also
requires an existing reviewed global fence with at least 30 seconds
of remaining lifetime before starting the optional audit, leaving
first checkpoint publication ahead of index optimization. A parked refusal
for the same content revision is not woken by another cursor write; the
ordinary verified repair planner remains available. Without an installed
seal the existing bounded audit continues unchanged. Measure the duration
and memory of the full snapshot on both real indexes before considering
this production optimization complete.

## Bounded automatic sparse index recovery

The idle reviewed maintenance pass may repair a small exact index-only
difference discovered by the independent retained-row audit. It keeps
at most 256 missing/extra row keys across at most 32 source identities;
no row keys leave the private transaction or appear in receipts. It
never uses an incomplete audit, reconstructs an empty nonempty-expected
index, or advances a damaged generation based on its old count. Before
writes it locks the native clean epoch and dirty ranges, rechecks the
exact mutation revision and full retained control, and reads the current
reviewed global checkpoint. It removes only the audited extra rows and
inserts only the missing rows, verifies the affected source row sets,
checks the exact transactional counter increment, and corrects control
metadata and the seal atomically. No graph rows, journal tokens, global
checkpoint or publication are repaired by this mechanism. Manual audit
remains verification-only. A malformed projection, non-sparse damage,
missing authority or exceeded budget cannot grant planner trust; stable
deterministic failures remain parked without repeated full audits. The
ordinary verified repair planner remains available. This is bounded
recovery of the index derived from stored graph evidence, not automatic
reconstruction of arbitrary damaged graph evidence or a production
first-view guarantee.

## Scoped reader on the exact Farm HTTP path

The default reviewed-graph HTTP campaign also starts the independent
scoped fixture in its own disposable database with the exact installed
Vector/Minerva skins, native web entry points, explicitly configured
scoped reader contract and actual login session. It observes canonical
anonymous and registered views, saved-page ApiParse, conditional HTTP
requests, actual ParserOutput proof/expiry, public ancestor refusal,
same-epoch mutation refusal and the first complete views after real
parent-edge removal and repair. Scope publications are prepared only
by the private fixture producer, never an HTTP request. The measured
fixture timings are not production first-view timings: the affected
subject is deliberately refused before verified repair, and the final
checkpoint is explicitly published by the fixture. The remaining
production acceptance must measure save-to-first-view including the
real wakeup and actual checkpoint, with deployed privileges and cache
configuration.

## Compact terminal assessment before global checkpoint publication

The existing checkpoint still checks the complete structural inventory,
expiry, unresolved relations, all terminal claims and the locked clean
journal/epoch boundary. In the reviewed MariaDB repeatable-read snapshot,
healthy direct terminal occurrences now satisfy the exact existing
reference predicates entirely in SQL. Only redirects, malformed or
otherwise unproved occurrences travel to PHP for the original claim
and state validators, with 256-occurrence state batches. The reference
state/edge budgets and all discrepancy fields are preserved. No JSON
path interpretation, new table, index trust or new authority is used.
SQLite and unsupported contexts retain the reference implementation.
The assessment reports phase timings and the count discharged by SQL
versus PHP. Differential fixtures compare the original and compact
reports in one snapshot, including expired and corrupted states,
nullable/invalid direct claims, a real redirect and wrong-kind terminal.
This reduces PHP transfer/allocation for healthy direct occurrences,
not the requirement to check all rows. Real production wall time must
be measured before claiming a first-view speedup.


## Restricted live InnoDB identity provider (#403)

MariaDB requires global PROCESS for direct INNODB_SYS_TABLES access.
A production account without it must not receive that privilege merely
to enable the optional seal. The separately reviewed alternative is a
fixed non-updatable TEMPTABLE SQL SECURITY DEFINER view per wiki in
wikidebates_graph_guard (identity_fr / identity_en). Its definer must be
the dedicated locked wikidebates_graph_identity@localhost account with
only PROCESS, no login and no application privileges. The administrator
must verify that the application accounts have no CREATE, CREATE
TEMPORARY TABLES, ALTER, DROP, CREATE VIEW, grant or other mutation
privilege in the guard schema (including inherited roles/global grants).
Grant only SELECT and SHOW VIEW on the appropriate individual view.
If both wikis use one SQL account, document that separation limitation
and never claim cross-account isolation without verifying real grants.

The view projects exactly NAME, TABLE_ID, SPACE from
information_schema.INNODB_SYS_TABLES, filtered to the six literal
database/table names (GraphDependencyMutationGuard::WATCHED plus TABLE).
No parameter, caller-controlled schema, stored cache, broad dictionary
view, or routine accepts arbitrary SQL. Before seal installation the
sixth identity is absent; the existing five must be present.

After independent admin review of the exact view DDL, privileges, account
lock, selected database and fixed allowlist, pin the lowercase digest
computed by GraphDependencyMutationGuard::identityReviewExpression()
from information_schema.VIEWS in the selected database. Configure
WikidebatesNativeGraphDependencyIdentityReview separately per wiki with
that digest, identical for CLI and FPM. Never derive approval merely by
observing a pre-existing view. The optional setting is bound directly
into the seal and every scoped publication, independently of the global
reader contract, so changing it cannot reuse a local witness. False
retains the original direct access path for already authorized accounts;
an invalid configured review does not fall back. The default does not
grant authority. The digest includes the selected database and exact
view name, definition, definer, security, charset, collation, algorithm
and non-updatable metadata, all compared inside the consuming SQL.
The reader still checks every physical ID in that same statement.
Missing/revoked access or metadata drift refuses; no local publication
may be promoted into a shared cache proof.

Trusted administrators must serialize view/account/schema changes under
the established deployment/campaign lock and revoke local authority
before DDL, just as for graph schema changes. The view and its privileges
are provisioned only after a separate reviewed migration, not by normal
maintenance, the PHP application, the updater, or seal-install. Revoke
scope authority first on rollback, remove scope then seal, and only then
remove the restricted view/grants if no longer used. Retain all original
dependency index rows. The disposable fixture cannot certify real
production SQL privileges, performance or FPM parity.

MediaWiki 1.43 can raise DBQueryError despite QUERY_SILENCE_ERRORS for
an error during a transaction. The optional CLI dictionary read owns a
cancelable atomic subsection; only the enumerated access/missing-view
errors from the exact read are converted to unavailable AFTER successful
cancellation. Savepoint failures, unexpected query errors and connection
loss propagate. The enclosing transaction and native journal contract are
not replaced or committed by the optional read. A refused local plan must
fall back to the existing independently verified ordinary repair.
