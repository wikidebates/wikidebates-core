# Interlanguage security configuration boundary (#398)

Draft, inactive. This increment depends on Core #482. It does not enable any
serving path, change the existing local V3 policy or authorize production use.

## Before changing security-relevant configuration

The native mutation guards are not a guard for arbitrary PHP configuration
edits, external ACL providers, direct SQL, deployments or older workers.
Anonymous-read settings, namespace/title whitelists, extension permissions
and anything that can alter effective source visibility must not change
while a reviewed pair remains approved. Unknown changes are not presumed safe.

A future reviewed configuration writer must serialize security changes and
approval operations using the existing administrative/deployment exclusion
mechanism, with the current reviewed configuration still installed. Use
the normal MediaWiki maintenance entry point
`Wikidebates:withdrawInterlanguageReplayFence` with the exact current wiki ID
(`--expected-wiki`), its currently configured interlanguage epoch (`--expected`)
and `--confirm=withdraw-interlanguage-replay-fence`. The native MediaWiki
`--wiki` option selects the runtime; it is not the independent expected-wiki
assertion. This is a proposed
future operational interface, not a production instruction for the draft.

Only successful completion with
`INTERLANGUAGE_REPLAY_CONFIGURATION_WITHDRAWN` confirms withdrawal. A disabled
descriptor is not success. A stale descriptor, missing marker, contention,
wrong wiki or failed write must stop the configuration change. A marker
already revoked is an idempotent success only with the explicit matching
configured wiki and epoch; a different live epoch is never withdrawn.
The operation never initializes or approves a marker, and the marker name
is derived only from the current wiki under the reviewed private directory.
For a shared security change, confirm withdrawal in both affected runtimes
before changing either configuration. If one withdrawal fails, stop; do
not undo a successful withdrawal of the other.

After withdrawal, keep the same stable marker inode revoked. Changes to
the configuration, all affected native jobs, the underlying permissions and
source caches must be made safe and independently reviewed; affected old
workers must drain. Do not approve a fresh epoch during this procedure.
Restoring permissions is not reapproval. A future explicit, serialized
approval process must use fresh epochs and ensure both runtime descriptors
and the shared private filesystem agree. Do not reuse revoked epochs or
replace the marker inode. No new approval command is introduced here.

The interlanguage withdrawal is independent of the existing local global V3
approval. A security change affecting local V3 sources or policies may also
require its existing withdrawal procedure; this new command neither performs
nor supersedes that review.

## Limits

This is a fail-closed administrative primitive, not an automatic
interception of configuration writes. Every actual ACL/configuration writer
must be inventoried and routed through an enforced boundary, or the feature
must remain disabled. The operator must prevent concurrent reapproval.
It does not prove complete effective ACL coverage, transport authentication,
ordinary mapping freshness, or the safety of a V3 representation.
There is no new logic on the first render, no payload rewrite, no change to
the ParserCache and no production activation.
