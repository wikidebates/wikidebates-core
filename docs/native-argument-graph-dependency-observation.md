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
