# Reviewed redundant relation title migration — candidate service

Refs #479; stacked on #480. The writer is a separate CLI-only service mode,
not an option of the read-only census or ordinary target canonicalization.
No production write command, MCP write capability or authorization is added.

A preview binds the wiki, registered editable actor, cursor, scanned IDs,
source revisions and old/new content hashes, direct target revision traces
and exact candidate count. A subsequent call recomputes the batch and
requires its exact SHA-256. The native CAS then locks and revalidates the
source and all consulted targets for every candidate. A bounded batch is
at most 25 scanned pages and 8 MiB of replacement source; the first
refusal stops it. The preview does not confer authority to write.

The reviewed adapter must verify the installed deployment, separately
obtain operator authorization, coordinate existing graph/cache work and
Wikidebia source reconciliation, and supply actual before/after health
gates and durable receipt storage. The lab callbacks are intentionally
synthetic, not a graph certificate. A saved revision with a failed refresh
or post-save health check must be reconciled using its native revision
receipt, before a fresh preview. No automatic replay. Ordinary target
maintenance and the public anonymous census cannot enter this writer.

Tests extend the native disposable FR/EN lab with exact approval, stale
parent and target refusal, preservation of independent edits, native
revision history, one localized technical edit, idempotence, replay and
post-commit failure. Production use is out of scope until the real health,
authorization, delivery and recovery adapters are reviewed and tested.

## Native graph observation component

The new ArgumentTitleMigrationGraphGate uses the existing configured reader
contract, exact primary fence, current public parent revision, independent
literal/private-parser/storage audit and actual ordered edge rows. It compares
the entire outgoing projection (including target revisions and redirect
traces) and the model identities before and after the edit, then independently
rechecks the epoch on the primary. It refuses to certify an unchanged or
regressed revision/epoch, missing evidence, pending graph or changed model.
No repair, certificate publication or polling is introduced. If the normal
maintenance worker has not caught up by the post-save check, stop and retain
the committed revision receipt. A production adapter must reconcile that
receipt before advancing; it must not repeat the write. This deliberately
conservative pilot gate can refuse a safe edit and is not an exhaustive
inbound-graph or HTTP cache verification. Separate cache/host health, actual
approval and durable recovery remain required. The unit test covers only
comparison logic; real MariaDB integration and the production pilot are
still required. The original census dependency pins are unchanged.
