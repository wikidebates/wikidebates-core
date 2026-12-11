# Anonymous file retention after parent-only edits

Related: #425 and #398. The optional `WikidebatesNativeGraphParentFileRetention`
setting defaults to false. It requires the existing reviewed graph and
HTML cache settings and an independent runtime/serving review before use.

The new rule is restricted to existing files with a complete reverse
navigation witness (v3, no recent/mixed sample) and the exact existing
store identity, generation, expiry, contract, profile and transport checks.
Normal strict admission is tried first. A newer clean generation may allow
a retained file even when an originally witnessed parent has an ordinary
new public revision or a changed relationship. The subject's own current
revision, title and touched identity must still match. Every original node
must still exist at the same title, have public current AND original
revision rows and pass anonymous read permission checks. Two bounded
primary observations around permissions and a final live fence are required.

No ParserCache admission or render proof changes. No change to generic
purges, revision visibility hooks, move/restore or publication locks.
No new fragment can derive from a file admitted only by retention.
Existing direct and derived fragments can replay without extending their
source expiry. This first increment deliberately does not relax page_touched,
renamed or deleted parent identities, unknown proofs, mixed/recent portals
or a dirty/expired/revoked current graph. Those cases retain normal refusal.
It does not recover old-contract production files or change the coverage
policy, scheduler, CPU limits, or profile approval.

The disposable parent-file regression is selected with
`WD_TEST_TARGETED_REPLAY=1 WD_TEST_PARENT_FILE_RETENTION=1` in the
existing real MariaDB/HTTP fixture. The default strict suite remains
unchanged. Review the additional read cost and actual hit coverage before
enabling the setting. The isolated test's direct SQL historical RevDel
mutation is not a substitute for testing the full visibility-hook path.
