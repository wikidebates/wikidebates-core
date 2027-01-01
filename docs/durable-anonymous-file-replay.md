# Durable anonymous file replay — design, validation and rollout

Related: #425, #398, #430, Farm #710/#719. The sections below document successive increments; later sections supersede earlier candidate limitations. No production authorization is implied.

This draft extracts the original v1 publication MAC without changing its wire format. The existing serving path still requires exact store identity and the current graph contract. The new subject comparator is deliberately not a serving authorization. It recognizes the two existing reviewed identities, compares the stored subject/revision and supported format/skin, and leaves original touched/epoch/contract bytes untouched.

Next increments (not included here): explicit security/replay version and reviewed predecessor policy, store candidate reads with original generation/expiry, current source visibility and request/profile checks, safe separation of direct-save and indirect physical invalidations, and a distinct parser compatibility policy. No old entry may be relabeled, re-signed, extended, used as new publication proof, or replayed merely because the subject matches. Dependency completeness and front-end resource compatibility must be established before cross-release serving. Unsealed entries retain strict behavior.

Tests run on PHP 8.4. The standalone envelope test checks v1 compatibility against the old formula, both identity shapes, immutable originals, revision/format/skin and schema mismatches, tampering and wrong wiki/page/variant/key. A successful unit test is not a real HTTP/SQL or deployment acceptance. Keep this PR in draft until the integrated replay and safety campaigns are complete.

## Second serving increment (draft)

The opt-in `WikidebatesNativeGraphFileReplayReview` is false by default. It contains exactly `security_epoch` (a 64-character lowercase hex identifier) and `legacy_sources` (up to 128 exact migration-source digests mapped to the security epoch approving them). Keep the security epoch unchanged across ordinary releases; rotate it and withdraw predecessor approvals for explicit security revocations. V2 seals authenticate the independent security epoch without changing V1 bytes. V1 migration digests are computed from the original kind/contract/deployment-epoch tuple by `FileReplayPolicy::legacySource`; they are not derived from unverified old files or blindly approved. New V2 files are not dependent on a growing list of past runtime versions.

The HTTP, canonical LOCAL_HIT and Reading replay paths may retrieve an existing sealed candidate when the exact store identity misses. Original MAC, current live graph fence, source and subject public visibility, request/profile, current generation and stored deadlines remain mandatory; strict render/source/publication paths never use the fallback. The first increment deliberately requires unchanged `page_touched`: ordinary software transitions are supported, but unrelated physical invalidations and dependencies still need a separate, proven policy. Old shared-profile keys remain bound to their explicit review; no cross-profile reuse is implied. No production config activation or deployment. Exact-identity-only coverage diagnostics are incomplete for opted-in cross-release files until their candidate adapter is validated.

## Passive coverage

The candidate validators are factored inside each Store and reused by the pinned diagnostic under its original nonblocking shared lock. Exact and retained candidates are decoded only once. The existing actual HTML/Reading admission methods still determine the result after lock release. No file generation, new publication, or missing lock creation. The opt-in transition fixture also checks the aggregate coverage sample, original files and no extra renders. A mismatched companion Store remains an explicit error.

## Historical native transclusions (P2 foundation, draft)

New V3 publication seals authenticate the native transclusion revision list from the actual ParserOutput, in addition to the V2 independent security epoch. Existing V1/V2 bytes and validation are unchanged. When the source list is missing, ambiguous or includes unsupported media, publication cannot claim V3 source coverage. A derived Reading file can inherit the witness only from a strictly admitted HTML source. V3 reads check each original revision and the current source identity/permission on PRIMARY twice around permission checks; an ordinary template edit may retain the historical public revision, but hidden/deleted revisions or permissions changes fail closed. No witness is synthesized from a later render. This is native transclusion evidence, not proof of complete dynamic skin/extension/media sources. No relaxation of touched equality or physical generation invalidation is enabled by this increment. Those require a separately reviewed event policy and full integration tests.

## Separate publication fence and indirect policy (P2 candidate)

Both stores retain the existing `generation` as the write fence, rotated on every native purge. An optional private `retained-generation` record binds a stable generation to that exact current fence. New sealed entries authenticate the retained generation where needed; existing V3 bytes are never rewritten. Only the V3 candidate path can use the stable generation. V1/V2, unsealed, strict derivation and legacy readers still require the current write generation. A hard rotation (including an older binary), incomplete record, expired file or copied-back pre-hard payload fails closed. All writes still compare the current generation under the exclusive lock; no SQL under a file lock.

`WikidebatesNativeGraphIndirectFileRetention` defaults to false. Setting it to the explicitly reviewed current file security epoch is a separate approval that ALL incorporated sources of the deployed renderer are covered, beyond the native transclusion manifest (including media, messages, extension and skin data). Never set this merely because V3 exists. With the paired stores and approved policy only, main-namespace URL enumeration/indirect purge fences writes, without deleting payloads. An actual save, including an explicit null save, deletion, move, revision visibility change, restore, merge or import explicitly hard-invalidates the subject as applicable. An explicitly requested successful page purge uses the same subject refresh after the native touch commits. Automatic dependency purges and CDN URL enumeration remain soft. An explicit refresh renews the existing preparation queue generation even when the revision has not changed; it never schedules a global sweep. Current revision and visibility checks still protect races. The native ParserCache/CDN invalidations remain untouched. Existing V1/V2 files are not admitted across an indirect generation because they lack the required original source witness. This draft must not be activated in production until source completeness, integrated events, rollback and performance are proven.

## Graph-independent HTML (draft)

A complete original neutral V2 parser stamp (null epoch/deadline/recent sample and empty nodes, page-view) may now be published with a new V3 source-bearing seal. Only the authenticated existing HTML file path uses this policy, never ParserCache or strict new derivation. No V1/V2 neutral seal migration, no recent or mixed proof promotion. The admission checks current configured approval, exact current subject/revision/touched on autocommit PRIMARY before and after anonymous permission, original transclusion visibility, original lifetime and security epoch. It needs no graph adjacency or fence lookup because the reviewed original render did not incorporate graph data. The main-namespace indirect policy and all explicit source completeness requirements are unchanged. This first neutral increment is HTML only; Reading and other graph proof kinds remain conservative. The disposable integration adds a real main-namespace neutral page and verifies original three files across a second actual PHP checkout, including revocation and restored approval. No production authorization.

## Immutable publication deadline and maintenance (candidate)

For independently revocable V2/V3 reviewed HTML and Reading envelopes, the configured TTL is applied when publishing; subsequent ordinary TTL changes do not recompute the already MAC-bound deadline. Store classification is structural only and does not replace Core authentication, current identity/permission, source checks or explicit security revocation. Original expiry still applies; no extension, refresh or re-signing of an existing production payload. Unsealed, V1 and legacy age policies remain unchanged. Reviewed cleanup must never touch a valid payload's mtime; the previous mtime optimization/migration is retained only for legacy files. The explicit reviewed cleanup still inspects real deadlines and removes expired/corrupt reviewed entries; neither cache cleanup nor TTL classification authorizes a visitor HIT. Unit cases cover shorter/longer/unlimited settings, unchanged file facts, original expiry, and unsealed controls. This does not yet change the initial ParserOutput/source lifetime or prove production coverage.

## Preserve a temporarily refused original (candidate)

A live refusal is not automatically a reason to overwrite a file. When the store has a still-live original for the same subject and request variant, and the original MAC and independently configured replay approval remain valid, the HTTP and Reading paths can render fresh without publication. The preservation check does not authorize replay, extend the original expiry, or check freshness. Revoked or invalid seals, changed own revision, expired files and hard-invalidated generations do not receive this preservation treatment. Repeat the check after acquiring the fill lock to account for a concurrent publication. Background Reading preparation defers instead of generating replacement work. The native historical template visibility test now releases its fixture fill locks before requesting all three HTML variants and Reading; a specific retained-file bypass and unchanged original bytes followed by restored HIT are required. No production authorization.

## Graph-independent Reading (candidate)

Extend the existing exact neutral stamp rule to direct API and derived Reading, but only on original V3 source-bearing publications. The direct/derived render reasons must remain distinct and exact. No promotion of graph-dependent V2, recent, mixed or legacy entries. The original MAC, current subject, expiry, source visibility and security epoch remain mandatory; derived profile approval remains unchanged. The disposable lab produces two distinct ordinary pages with a readable Summary region, one real direct API publication and one strict HTML-derived fragment, and checks reuse by API and background preparation after the real second software checkout, refusal during epoch revocation and unchanged original files after approval is restored. No production authorization.

## Dynamic creation-list sources (candidate)

A neutral graph stamp is not evidence that the renderer incorporates only the outer page. The recent-created list also exposes a creation date and historical author. Its actual selected SQL rows now supply the original first and latest revision IDs and exact page identity; the original ParserOutput accumulates those bounded, canonical sources alongside native transclusions. No later database lookup may reconstruct the historical witness. An unsupported dynamic reader is a sticky refusal of a complete source manifest. In particular modified/active rankings still lack the original human-revision list, and native topic projections lack a binding to the original topic source revision. They must not be relabeled as neutral complete publications. New independently approved seals require the source witness instead of falling back to V2 when it is unavailable; existing V1/V2 readers and strict rendering remain unchanged. The V3 wire format and signed source-list shape are unchanged (the historic field name is transclusions). Touched relaxation is limited to NS_MAIN, the namespace with explicit hard event handlers; other namespaces still need unchanged touched. The disposable fixture checks actual historical author suppression and restoration, exact two revision identities and sticky unsupported dependencies. No complete source audit or production approval is implied.

## Historical ranking source capture (separate candidate)

The ordered native human-source scan already selects the revision ID that determines the rank. Preserve that exact historical ID in the original sample (including its digest), rather than reconstruct it from current data. The ranking observation carries a bounded manifest of historical human revisions, current source revisions and every traversed graph-node revision, built from the same SQL rows without extra queries. Synthetic or incomplete graph observations cannot supply a complete manifest. The actual reviewed parser function contributes this manifest to its original ParserOutput; an unsupported reader remains sticky. The fixture verifies the older human revision of an argument whose latest revision is automated, hides/restores that historical author with native RevDel, and checks visibility without changing the latest revision. This increment does not yet enable durable replay of graph-dependent V2 ranking/mixed stamps; that requires separate publication and subject/fence checks and real HTTP tests. Strict ParserCache continues to require a current ordered sample. No production authorization.

The final public ranking materialization must also match the exact graph witness by page ID, title and latest revision. `PortalPages::read` optionally returns the revision already selected by its existing query; no new query is needed, and other callers retain their existing row shape. A mismatch refuses the superseded ranking rather than certifying an original manifest for different rendered identities.

## Durable recent portal files (candidate)

Original V2 recent or mixed stamps can be retained only with a new V3 authenticated source seal, the original exact recent sample shape, and every witnessed graph node covered by the original complete source list. Old ranking ParserOutputs without a dynamic source marker cannot publish such a seal. Unknown or incomplete mixed output remains strict. The retained reader checks the original historical source permissions and visibility, exact current outer page, and a live clean approved graph fence at a non-regressed generation, before and after the subject permission check. It deliberately does not recompute the editorial ranking on a file hit. Strict ParserCache, fresh render, new HTML-derived fragment publication and prior expiry limits are not relaxed. Reading uses the same Core validator with distinct API/page-view reasons. The fixture warms real creation-only and mixed created/modified/active pages and original direct/derived Reading, then performs an actual second PHP checkout and checks exact HTTP/CLI/file facts, real source permission refusal without held fill locks, expired-fence refusal and restored admission. No production authorization. Other dynamic readers and front-end resource sources still require explicit review.

## Shared source and graph admission (candidate)

For authenticated V3 retained files, the existing independent source visibility query and subject/reverse graph query are combined into a bounded revision-keyed original source set. Both the exact subject and all historical graph nodes are included; closed reverse nodes retain the main namespace, nonredirect and wikitext requirements. Each batch checks original and current revision visibility and the current clean certified graph fence when required. Anonymous permission checks for distinct original and current titles occur between two complete observations; compare row identities, graph generation and live expiry, including consistency for multiple historical revisions of one page. No cross-request permission memoization, no new authority for ParserCache or derivation, no change to seal bytes or source TTL. Legacy V1/V2 and strict source use retain their existing policy. For a small nonempty source list and reverse witness, the explicit validator SELECT count is 4 -> 2, not a count of total HTTP SQL. A paired 40-sample real disposable MariaDB predicate benchmark compares the same historical witness with the separate policy, and checks a wrong source ID. The exact combined FR/EN public and private Minerva HTTP matrix passed. The paired disposable MariaDB predicate measurements reduced median validation time by 32–38%; this is not total HTTP latency or production throughput. No production authorization.


## Render freshness is separate from durable file security

Use the native MediaWiki ParserCache expiry and dependency semantics, together with the existing reviewed graph render contract. A neutral deployment keeps the effective renderer settings and contract identical. Do not let the staging wrapper's mtime alone advance CacheEpoch. Do not suppress deliberate invalidation when an effective render setting changes. For a wiki-wide render change that needs native invalidation, advance its explicitly reviewed CacheEpoch to the appropriate timestamp; use normal scoped dependency invalidations where the scope is narrower. A diagnostics-only or scheduling-only change does not by itself warrant such a rotation. An unknown setting is not automatically classified as neutral. The runtime compatibility gate remains conservative.

The independent file security epoch is not CacheEpoch and is not the graph reader review or a software digest. Ordinary renderer changes may produce a fresh ParserOutput without rewriting an approved original anonymous file. Security, permission, subject-revision, source completeness, expiry, request-profile and hard event checks still apply. The test-only configuration scenario demonstrated this with a real ShowExceptionDetails change and then a SITENAME-dependent page after an explicit CacheEpoch advance, in FR and EN (Farm run 49018130970). A new ParserOutput and an uncached view contained the new site name, while three original HTML files and the original Reading file retained the same bytes, inode and mtime. The fixture did not establish an automatic classification for every production setting or authorize a production change.

## Coordinated delivery and activation

The exact Store/Hooks companion and Core must be deployed together at the final reviewed tree. The official GitHub coordinator permits only a single registered gitlink change in a generated companion PR. The compatibility bridge #431 only admits the two reviewed Store/Hooks pairs in the strict passive coverage diagnostic, without changing admission. Merge through the normal protected gates: bridge and its official companion, ordinary Farm #719 based on that merged pin, then Core #430 and its official companion. These are repository transitions, not intermediate production updates. Do not merge the disposable overlay branches or deploy the intermediate trees.

Before enabling cross-release replay, separately review the actual FR/EN effective settings, installed components and security/visibility policy; record the exact original V1 source tuples from trusted prior deployment observations if any are approved. Do not infer approval from a payload or apply a blanket migration. Record the current live graph review and profile approvals. New replay configuration stays false by default; indirect retention and profile V2 also require separate affirmative reviews. Start with a bounded exact-profile sample, preserving all prior safety refusals. Do not enable indirect retention without a complete source audit including non-native sources (e.g. skin, messages, media, extension data); an absent witness cannot authorize a durable file. Never publish a new seal from an old retained output. Do not advance the file security epoch merely because a normal release or render CacheEpoch changes. If an actual security revocation is required, withdraw the relevant predecessor approvals and rotate the independent epoch.

Keep production measurements separate from laboratory evidence: take a passive coverage observation before the final transition and after recertification on the same sampling scheme; compare the exact original files' identities and live admission, including refused cases. Rebuild only missing or invalid eligible entries and use progressive measured concurrency under the existing governor and shared deployment lock. No mass cache purge or automatic reconstruction authorization follows from a successful test.


## Bounded first production pilot (candidate)

The installed two-field review is wiki-wide. Do not confuse a bounded
maintenance run with a bounded authorization: spontaneous anonymous requests
can publish and read files too. This candidate also accepts a third field,
`scope`, a list of 1–256 distinct exact subject SHA-256 digests computed
by FileReplayPolicy::scopeDigest from prefixed DB key, page ID, revision ID
and page_touched. Scope is bound to the exact reviewed subject, not a title
pattern or category. Scoped reviews require an empty legacy_sources map and
only admit authenticated V3 for a scoped subject. Nonmembers retain the
existing false/V1 policy; malformed descriptors fail closed. Scope withdrawal
refuses the corresponding V3 even at the exact original runtime. An edit or
touch leaves the pilot until separately reviewed. The existing two-field
global policy remains unchanged. Scope does not authorize indirect generation
retention or V2 shared profiles, since the wiki-wide epoch gate still rejects
scoped descriptors. ParserCache remains unchanged. All normal live source,
subject, expiry, generation, variant and graph checks remain mandatory.

The original ParserOutput also refuses the V3 witness when it includes
ext.categoryTree or ext.categoryTree.styles. The exact installed CategoryTree
REL1_43 hook adds both on actual parser tag/function invocation. Production
configuration has no sidebar or page-category hijack, but this tag/function
can still incorporate SQL results outside the historical revision witness.
The veto does not disable ordinary strict file caching and is not an exhaustive
review of other extension or skin data.

No production approval follows from this candidate. First prove actual scoped
publication/read for included and excluded subjects, refusal after withdrawal,
direct/derived Reading, HTTP/CLI and the passive diagnostic; then review the
actual selected pages and all incorporated sources before issuing a bounded
descriptor. Do not change the already installed private loader, approve V1
migration, enable indirect retention or broaden shared profiles as part of
this pilot.


### Additional first-pilot evidence

The passive matched preselection on installed production (13 December)
observed ext.Interlanguage on admitted English ParserOutputs despite zero
native langlinks on the sampled subjects. The exact deployed Interlanguage
dependent extension adds this marker when incorporating foreign database/API
links. Refuse a new local-only source witness if this marker is present;
ordinary strict caching is unaffected. This does not cover the separate
central LanguageLinks hook or other output-stage sources. Do not approve
a page based only on native link-table counts or a provisional scope digest.

The scoped HTTP fixture owns a new disposable nonpilot control, not the
earlier independent neutral lifecycle witness. Exercise real CacheEpoch
identity rotation without changing the approved subject, compare original
HTML/Reading snapshots, run the exact passive coverage diagnostic, then
restore the original epoch and verify scope withdrawal. This is an actual
runtime configuration identity change, not a second software checkout or
a proof of native ParserCache freshness.

## Independent deadline for new global V3 publications

The optional `WikidebatesNativeGraphIndependentFileDeadline` setting defaults
to false. A matching current global file security epoch explicitly approves
the new publication policy, only alongside the global indirect retention
approval. Old files are never extended, copied or re-signed. A new V3 file
may use its configured file TTL (0 = no time-driven expiration) after a
fresh strict parser/source observation. If that TTL exceeds the original
source deadline, the original MAC authenticates both `expires` and
`publication_source_expires`. Both source and write generation must still
be valid at atomic publication. Incomplete seals fall back to strict
expiry; V1/V2 cannot authorize extension. New Reading extraction from
HTML must use the still-fresh original source deadline, not the longer
file deadline. Only admitted global V3 replay may outlive that source.
Live source visibility, subject revision, generation and revocation checks
remain mandatory. Cleanup respects the original authenticated envelope's
file deadline; no old deadline is recomputed. The new setting controls
publication, not retroactive revocation: rotate the security epoch for
withdrawal of the original review. Coordinate the Farm/Core versions
and validate actual source expiry before activation.

## Live independent security fence (global indirect policy)

The globally approved indirect policy additionally requires a private stable
per-wiki epoch marker in the existing HTML cache directory. It is not created
by requests, not a cache payload and not tied to parser/graph/software expiry.
The existing scoped pilot is unaffected. Initialize explicitly only after
the new Core/Farm code is installed and old web/CLI workers have drained.
Use the normal maintenance entry point `Wikidebates:rotateFileSecurityFence`
with `--expected=absent --next=<approved-epoch> --confirm=rotate-file-security-fence`
for initialization. The marker must be readable by the PHP worker and reside
in the trusted private cache directory shared by all workers for that wiki.
A missing, invalid, contested or mismatched marker refuses reviewed replay
and publication in the global indirect context. Indirect write-generation
invalidation remains active. No payload is removed.

For a security withdrawal, use the same command with the actual expected
epoch and `--next=revoked` before making a security-sensitive change to
unwitnessed renderer sources or enabling a new security configuration.
The operation obtains a nonblocking exclusive lock on the stable inode;
a busy result is NOT success. After successful withdrawal, requests with
the old global config cannot admit or atomically publish reviewed files.
The shared publication lock is taken after rendering, through atomic store
publication, not across the whole page render. Admission linearizes at
its shared lock, and cannot retract a response already admitted before
revocation. Never replace or unlink the control inode or reuse a revoked
epoch. For crash/malformed marker recovery, drain all affected workers
and inspect/repair under exclusive administrative control.

Keep the marker revoked until the underlying native renderer, message
and other source caches are made safe and independently reviewed. Only
then rotate to a fresh epoch and install the matching global review,
indirect/deadline and transition settings. Merely changing PHP config
does not safely fence older workers. The marker does not itself prove
MessageCache/sidebar/media/interlanguage provenance, nor replace native
revision visibility checks, security procedures or source-cache invalidation.
The ordinary non-global policy and old binaries are not retroactively
fenced: coordinate the initial rollout and any policy rollback with worker
drain and never treat that as a security withdrawal.

## Additional output-stage language-link boundary

Original local ParserOutput language-link metadata is captured at the actual
OutputPageParserOutput hook, after MediaWiki has invoked LanguageLinks.
The original list must match the effective OutputPage list at that point
and again at final HTML publication; mixed/unknown observations and late
known CategoryTree/Interlanguage producer modules veto the V3 witness.
Native authored links which remain unchanged are not themselves a reason
to refuse. A different list may be innocuous, but cannot prove the identity
of a foreign DB/API source. The existing ordinary strict file path remains
available without a durable seal or independent file deadline. The veto
applies to the original output, not current langlinks queried at HIT time.
It does not retroactively certify older files or supply foreign revision
provenance, nor prove MessageCache, sidebar or arbitrary extension hooks.

## Editorial source changes and explicit security withdrawal

Ordinary image replacements, deletions (including old versions), public
interface edits and deletions, revision masking and history changes in
File and MediaWiki do not revoke the global durable-file approval.
Existing dependent HTML and Reading payloads may deliberately keep their
original public rendering until their own refresh or expiry; the original
source witness and native current/historical revision visibility checks
remain unchanged. A direct mutation of a cached page itself still follows
its normal subject-invalidation rules. Strict native cache and interlanguage
policies remain separate.

**Administrator responsibility:** before any sensitive source deletion,
masking or other security operation, explicitly withdraw the approval using
`Wikidebates:rotateFileSecurityFence` with the actual expected epoch and
`--next=revoked --confirm=rotate-file-security-fence`, following the live
fence procedure above. Do not proceed if the lock is busy or the comparison
fails. A normal MediaWiki delete/RevisionDelete does NOT revoke this marker
and may leave previously rendered public bytes in dependent durable files.
After withdrawal, do not approve a fresh epoch until the operation and its
jobs have completed, native MessageCache/sidebar/ParserCache and other source
caches have been made safe, and old workers have drained. A new review must
never authorize the revoked epoch again.

Only a successful explicit rotation from an approved local epoch to revoked
emits the existing syslog alert after releasing the lock. Configure
`WikidebatesFileRevocationRecipient` with the existing cache operator mailbox
and enable MediaWiki email for an immediate delivery attempt. Email defaults
off. Repeated withdrawal, contention and a failed comparison do not notify.
Delivery failure is logged and leaves the marker revoked. There is no mail
retry worker. Alerts omit titles, paths and approval values.

The old Farm pre-mutation hooks may remain during compatibility rollout but
Core no longer registers a global local-source withdrawal handler. No
cache format or security epoch is changed by this policy update. Drain old
Core workers at rollout: they may still automatically revoke on source
operations. This change does not approve any new cache source or bypass
historical visibility checks on witnessed real revisions.

## Historical administrative operations

An older revision restored or imported without changing the existing public
subject does not require eviction of authenticated durable files. A restored
current revision or recreated page still refreshes the subject. Historical
merges rotate the write generation; the existing exact current subject and
original revision-ownership checks reject affected files. A pure RevisionDelete
reveal adds no hidden bit and is an indirect fence. Under the global V3
approval, hiding only text of an older revision retains unrelated files:
the exact historical revision must still be public at read time. Newly
hidden current revision fields, authors, summaries, suppression, ambiguous
or non-public subjects keep hard invalidation. The native MediaWiki
ParserCache, graph and history notifications are not disabled. Publication
and anonymous-read security checks remain unchanged.

Native edit/move protection creates a null revision. An existing globally
approved V3 file may cross a bounded chain of such revisions only if PRIMARY
proves each revision's exact native protection log association and unchanged
inherited slots. The original and current revisions must both remain public
and belong to the same page. Other saves, reverts, moves, custom restriction
types, incomplete evidence and fresh derivation keep their existing exact
revision boundary. The original file is neither re-signed nor extended.

Content-page history operations retain the conservative SEO subject refresh until an exact before/after publication-date observation is available. The native publication date may change without changing page_latest; an indirect fence alone cannot establish that the retained HTML is current. Earlier-history restoration also renews the preparation queue. Visibility-only restoration and protection-only aliases remain separate.
