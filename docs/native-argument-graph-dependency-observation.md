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
status/install/start/step/discard/audit/compare/rollback, matching confirmation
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
