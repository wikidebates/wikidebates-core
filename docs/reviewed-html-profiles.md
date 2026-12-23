# Reviewed anonymous HTML request profiles

The optional setting $wgWikidebatesNativeGraphHtmlProfileReview defaults to
false. Keep it false until a separate review establishes equivalence for
the exact deployed renderer, extensions, request tuples and page scope.
The existing graph review is necessary but does not approve this policy.
Disposable fixture success is not a production approval.

A version 1 descriptor contains exactly:

- version: integer 1
- language: fr or en, matching the wiki
- graph_contract: current configured reader contract (64 lowercase hex)
- environment_sha256: GraphHtmlProfile::environmentDigest of both the actual
  web and maintenance environment (64 lowercase hex)
- review_sha256: independent approval/evidence digest (64 lowercase hex)
- scope: either a nonempty list of at most 256 distinct page-identity SHA-256
  digests (the initial bounded pilot), or the explicit string `main` for an
  independently approved whole main-namespace envelope. No implicit default.
  Compute a pilot digest with GraphHtmlProfile::pageDigest using the public
  PRIMARY identity (title, page ID, current revision ID, page_touched). A
  different title, revision or touch requires renewed evidence. This scope
  does not replace existing graph/visibility proof checks.
- cohorts: one or both of desktop and handset. Each is a nonempty list of
  at most 256 exact [User-Agent, Accept-Language] string pairs. Desktop must
  include the canonical Vector preparation pair. Handset must include both
  canonical Minerva preparation pairs. No duplicates, wildcards or regexes.

The environment digest is a bounded inventory and selected-settings guard,
not a deployed-code attestation. Include the actual extension/hook,
configuration, origin/transport and effective renderer review in the
independent evidence. Re-review on every relevant change. No automatic
approval or production descriptor is supplied by this change.

Only canonical main-namespace FR/EN pages with matching UI and page language,
no language conversion, stable anonymous mobile mode and the approved
effective desktop/handset context can use a profile. Client hints, custom
device/routing headers, unsupported pairs, malformed reviews and mismatched
environments retain the original exact key. Ordinary permissions, extension
vetoes, session/cookie/request eligibility, Vary and response policy, parser
witness, revision/generation, graph admission and private transport remain
unchanged. No request or response header is rewritten.

Both the web and canonical prewarm lookup use the same typed key construction.
The key is disjoint from legacy exact strings and includes the review digest.
A pre-existing exact file must not acknowledge a new profile preparation.
If a real canonical request cannot satisfy the profile predicate, normal HTTP
preparation still works; it may do an additional HTTP lookup. Reading may use
an independently admitted exact source as fallback during transition. Its
preferred source is the corresponding shared file.

Disable the setting to return immediately to exact keys. Do not purge old
files or relax graph/cache checks. Review rotation creates a new key domain;
ordinary pruning handles old entries. The coordinated release/graph review
process still applies even when this option is disabled.

At final HTML publication, re-evaluate the approved profile, the original
request dimensions, selected renderer and anonymous context. A changed profile
is refused with profile-changed and the normal response is returned without
storing it. Do not re-key a response late in rendering.

The Web and CLI must use the same effective CacheEpoch as well as the same
profile review. MediaWiki 1.43 can derive CacheEpoch from the settings file's
mtime. The disposable HTTP and CLI test harnesses deliberately share the same
settings-file identity, without disabling this native invalidation rule. The
actual maintenance entrypoints are exercised on both cold and warm profiles;
Android then iPhone should require only one mobile render on an approved
handset cohort.

A Reading fragment extracted from shared HTML retains the source skin and
SHA-256 of the typed profile key. Every read and publication rechecks that
key against the current profile approval and page identity. Disabling,
rotating or restricting the approval makes these derived fragments misses;
canonical exact-source and API-derived fragments keep their independent
admission. No source-file read or blanket purge is required for revocation.

## Version 2: independently approved durable profile identity

Version 1 keeps its exact review and touched-bound scope unchanged. Version 2
requires the same current renderer/graph review and exact cohort validation,
plus two explicit 64-hex fields: `file_security_epoch` (equal to the current
independently approved file replay epoch) and `profile_epoch` (the independent
security/equivalence approval for the stable request cohorts). File retention
must be enabled. The distinct typed V2 key binds language, these two epochs,
cohort name and its exact ordered member pairs, but not the changing runtime
contract, environment or evidence digest. A new review must independently
approve retaining the earlier cohort's original output; updating the evidence
does not automatically establish compatibility. Rotate the profile epoch on
withdrawal or incompatible equivalence/security changes, or disable the
review. Changing a cohort's members changes its key. The current review must
still authorize the exact subject and environment on every lookup and final
publication. For a bounded V2 scope, use `durablePageDigest` (title, page ID,
revision), explicitly approving the same revision across indirect touches.
Do not use it as a fresh-render proof; normal parser/publication/visibility
and generation checks remain mandatory. No migration of V1 profile keys,
re-signing, variant re-keying, or automatic production approval. A V2 key
alone does not authorize stale output: the original authenticated file seal
and independent replay policy remain necessary. Derived Reading reconstructs
the same currently authorized stable key, preserving original provenance.
The disposable checkout fixture publishes two original V3 profile HTML files
and one shared-derived fragment, refreshes the current review across a real
second PHP checkout, then checks three HTTP/CLI hits, identical bytes/inode/
mtime and explicit profile epoch revocation/restoration. No production authorization.

## Standard Vector profile (separate opt-in)

`$wgWikidebatesNativeGraphStandardVectorProfile` defaults to false. It is an
explicitly enabled, stable anonymous default Vector context, not a finite
browser list, and does not itself approve durable replay. The existing V1/V2
review descriptors and keys are unchanged when it is off. When on, the typed
standard Vector key preserves the canonical URL, origin, host, skin, wiki and
effective language, replacing only browser and Accept-Language fields. It is
independent of ordinary software epochs and can apply outside NS_MAIN. Ordinary
request and response vetoes, effective desktop mode, no custom device overrides,
no language conversion, final profile recheck, and file integrity/publication
checks still apply. Desktop client hints are accepted only in the effective
standard desktop context; a contradictory mobile hint bypasses. Nonstandard
requests render normally rather than publishing extra exact files. CLI uses the
canonical desktop pair; coverage and Reading source admission reconstruct the
same key. Turning the setting off returns to prior exact/reviewed keys; no purge
or rewrite is performed. Migration/reuse of historical exact keys is a separate
step requiring original authenticated provenance and equivalence evidence.
The setting must remain disabled in production pending integrated FR/EN,
actual fork, renderer and source review, and coordinated delivery.

## Transition from original canonical exact V3 keys

`$wgWikidebatesNativeGraphStandardProfileTransition` defaults to false. It is
a separate explicit review, not inferred from enabling a standard profile.
The two-field descriptor contains a `security_epoch` (the current
effective file replay epoch) and `sources`, a nonempty map keyed by actual
skin name (vector, vector-2022 or minerva). It is accepted only while the
base replay review is a bounded pilot. Under a global replay review, an
independent third field, `scope`, is mandatory: a nonempty list of at most
256 distinct original subject digests from
`FileReplayPolicy::scopeDigest($page, $originalIdentity)`. It may also be
used to narrow a pilot. Copy only explicitly reviewed original identities;
the existing pilot scope can be reused where those identities match.
Removing the base pilot scope must not broaden the alias approval.
The list matches the original title, page, revision and touched identity,
not a later touched timestamp, so a separately authorized indirect touch
does not by itself withdraw an original alias. This bounded historical
migration list is not a scope or limit on ordinary new global publications.
An absent, malformed or nonmatching scope refuses the alias under a global
review, without deleting or re-signing any file.
Each value is a nonempty list of at most 128 distinct original runtime
source digests, computed by `FileReplayPolicy::legacySource($identity, 'html')`.
Approve only source tuples whose historical canonical desktop or Android
render has been independently reviewed for equivalence to the enabled standard
profile, including the deployed skin, renderer, settings and other sources.
This approval cannot expand subject scope or replace source/visibility checks.

When the eligible shared key has no structural candidate, inspect at most
one exact canonical predecessor for that skin (desktop or Android). Never
scan a directory or choose an arbitrary browser variant. Only original V3
files with the approved epoch, source tuple and original key can qualify.
The existing store generation, deadline, original MAC, current subject and
live source admission are mandatory. A present refused shared candidate
never falls back to a predecessor. The original is served in place, not
renamed, copied, re-keyed or re-signed. CLI and passive coverage use the same
transition selection; strict new Reading publication does not gain authority
from a historical alias. Existing Reading files retain independent admission.
Disabling the transition withdraws the alias, without deleting files. Original
iPhone files remain untouched for rollback; Android is the sole canonical
mobile predecessor. Do not populate production approval before independent
historical source review and integration tests.

## Reviewed reconstruction and coverage identity

The existing main-namespace reconstruction and regime observation signature
binds the standard Vector selector and the predecessor transition descriptor,
including original source and predecessor scope approval changes. The
standard Minerva selector was already part of the signature. Disabled
settings keep historical signatures; reordering the same transition source
or scope set does not change it. This prevents
resuming an incompatible frontier or reusing coverage advice across profile
activation or withdrawal even with an unchanged graph contract. It does not
change file keys, admission, publication, expiry, or existing payloads. The
ordinary all-namespace historical signature is unchanged by this increment.
