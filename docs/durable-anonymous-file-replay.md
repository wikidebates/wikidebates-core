# Durable anonymous file replay — first increment

Related: #425, #398, Farm #710.

This draft extracts the original v1 publication MAC without changing its wire format. The existing serving path still requires exact store identity and the current graph contract. The new subject comparator is deliberately not a serving authorization. It recognizes the two existing reviewed identities, compares the stored subject/revision and supported format/skin, and leaves original touched/epoch/contract bytes untouched.

Next increments (not included here): explicit security/replay version and reviewed predecessor policy, store candidate reads with original generation/expiry, current source visibility and request/profile checks, safe separation of direct-save and indirect physical invalidations, and a distinct parser compatibility policy. No old entry may be relabeled, re-signed, extended, used as new publication proof, or replayed merely because the subject matches. Dependency completeness and front-end resource compatibility must be established before cross-release serving. Unsealed entries retain strict behavior.

Tests run on PHP 8.4. The standalone envelope test checks v1 compatibility against the old formula, both identity shapes, immutable originals, revision/format/skin and schema mismatches, tampering and wrong wiki/page/variant/key. A successful unit test is not a real HTTP/SQL or deployment acceptance. Keep this PR in draft until the integrated replay and safety campaigns are complete.
