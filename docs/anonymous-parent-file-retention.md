# Anonymous file retention after parent-only edits

Related: #425 and #398. The optional `WikidebatesNativeGraphParentFileRetention`
setting defaults to false. It requires the existing reviewed graph and
HTML cache settings and an independent runtime/serving review before use.

The new rule is restricted to existing files with a complete reverse
navigation witness (v3, no recent/mixed sample) and the exact existing
store identity, generation, expiry, contract, profile and transport checks.
For an authenticated, opted-in existing file, use the direct retention
policy immediately. Legacy files, disabled retention and strict source
readers keep their strict policy. Parent revisions, titles and reverse
adjacency need not match the old editorial snapshot. The subject's own
current revision, title and touched identity must still match. Each
original stable page ID must still exist in the public main namespace,
with public current AND exact original revision rows. Check both original
and current titles' anonymous permissions, including after a rename.
Two bounded PRIMARY observations incorporate the current live contract/fence
in the same SQL statements, around permission checks. No independent epoch
queries or graph projection/adjacency reads for a sealed file hit. The
between-observation comparison detects concurrent changes, not edits since
publication. An ordinary clean renewal does not invalidate files.

No ParserCache admission or render proof changes. The specific verified
native parent-link refresh invalidates ParserCache options only when the
opt-in policy is active; it does not touch/purge the child or its fragments.
Generic purges, revision visibility hooks, subject move/restore and
publication locks are unchanged.
No new fragment can derive from a file admitted only by retention.
Existing direct and derived fragments can replay without extending their
source expiry. This increment deliberately retains exact subject page_touched
and generation, and refuses deleted or out-of-namespace sources, unknown
proofs, mixed/recent portals or a dirty/expired/revoked current graph.
The current live fence remains the existing administrative revocation
boundary, not a requirement for the saved parent relations to be current.
Do not globally bypass ordinary dependency invalidation.
It does not recover old-contract production files or change the coverage
policy, scheduler, CPU limits, or profile approval.

The disposable parent-file regression is selected with
`WD_TEST_TARGETED_REPLAY=1 WD_TEST_PARENT_FILE_RETENTION=1` in the
existing real MariaDB/HTTP fixture. The default strict suite remains
unchanged. Review the additional read cost and actual hit coverage before
enabling the setting. The isolated test's direct SQL historical RevDel
mutation is not a substitute for testing the full visibility-hook path.

## Original publication integrity

Retention requires a version-1 HMAC over the atomic published entry, including
the original complete witness, body hash, headers/metadata, source/profile,
identity, generation, final clamped deadline, wiki, page and request variant.
Use a domain-separated key from the existing MediaWiki SecretKey (at least
32 bytes); do not log it or expose the seal. The store callback runs only
after the normal strict publication check, never on a replay. The Farm
Store must advertise RETENTION_SEAL_VERSION=1 for HTML publication.
Older stores and old unsealed entries stay strict-only; a present invalid
seal is refused, including during strict replay. Rotating SecretKey
intentionally refuses old sealed entries. This protects the persisted
snapshot against incomplete or changed witness/payload data, not a
compromised trusted PHP process with access to the key. It does not expand
the completeness of the original graph witness or relax dependency purges.
The real isolated HTTP/CLI fixture alters copies of actual sealed files
without access to the signing key, including removed former-parent nodes,
revision/digest/deadline/body changes, invalid MAC and unsealed stale files.
The original file is restored by rename after each negative test.
