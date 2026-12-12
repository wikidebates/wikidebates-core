# Durable anonymous file replay — first increment

Related: #425, #398, Farm #710.

This draft extracts the original v1 publication MAC without changing its wire format. The existing serving path still requires exact store identity and the current graph contract. The new subject comparator is deliberately not a serving authorization. It recognizes the two existing reviewed identities, compares the stored subject/revision and supported format/skin, and leaves original touched/epoch/contract bytes untouched.

Next increments (not included here): explicit security/replay version and reviewed predecessor policy, store candidate reads with original generation/expiry, current source visibility and request/profile checks, safe separation of direct-save and indirect physical invalidations, and a distinct parser compatibility policy. No old entry may be relabeled, re-signed, extended, used as new publication proof, or replayed merely because the subject matches. Dependency completeness and front-end resource compatibility must be established before cross-release serving. Unsealed entries retain strict behavior.

Tests run on PHP 8.4. The standalone envelope test checks v1 compatibility against the old formula, both identity shapes, immutable originals, revision/format/skin and schema mismatches, tampering and wrong wiki/page/variant/key. A successful unit test is not a real HTTP/SQL or deployment acceptance. Keep this PR in draft until the integrated replay and safety campaigns are complete.

## Second serving increment (draft)

The opt-in `WikidebatesNativeGraphFileReplayReview` is false by default. It contains exactly `security_epoch` (a 64-character lowercase hex identifier) and `legacy_sources` (up to 128 exact migration-source digests mapped to the security epoch approving them). Keep the security epoch unchanged across ordinary releases; rotate it and withdraw predecessor approvals for explicit security revocations. V2 seals authenticate the independent security epoch without changing V1 bytes. V1 migration digests are computed from the original kind/contract/deployment-epoch tuple by `FileReplayPolicy::legacySource`; they are not derived from unverified old files or blindly approved. New V2 files are not dependent on a growing list of past runtime versions.

The HTTP, canonical LOCAL_HIT and Reading replay paths may retrieve an existing sealed candidate when the exact store identity misses. Original MAC, current live graph fence, source and subject public visibility, request/profile, current generation and stored deadlines remain mandatory; strict render/source/publication paths never use the fallback. The first increment deliberately requires unchanged `page_touched`: ordinary software transitions are supported, but unrelated physical invalidations and dependencies still need a separate, proven policy. Old shared-profile keys remain bound to their explicit review; no cross-profile reuse is implied. No production config activation or deployment. Exact-identity-only coverage diagnostics are incomplete for opted-in cross-release files until their candidate adapter is validated.

## Passive coverage

The candidate validators are factored inside each Store and reused by the pinned diagnostic under its original nonblocking shared lock. Exact and retained candidates are decoded only once. The existing actual HTML/Reading admission methods still determine the result after lock release. No file generation, new publication, or missing lock creation. The opt-in transition fixture also checks the aggregate coverage sample, original files and no extra renders. A mismatched companion Store remains an explicit error.
