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
status/install/start/step/discard/audit/rollback, matching confirmation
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

## Bilingual launcher integration

The ordinary private Python launcher now accepts dependency-observation
with the same explicit action, confirmation and optional step budget.
It requires the original campaign and both reviewed private descriptors,
uses the deployed code, inherits the same production Farm deployment
lock, takes the existing private campaign lock, and checks both wikis'
runtime and installation provenance before either action. The optional
maintenance flag is also propagated, with the distinct confirmation.
Neither mode can run during a pending review handoff or deployment
hold. No scheduler flag changes automatically. The launcher reports
only aggregate observation state and preserves the usual private logs.
