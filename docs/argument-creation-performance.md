# Argument creation: paired optimization study

The deployed fix from Core #237 is the baseline. This study does not change
the deployed implementation, configuration, or the wiki database. Both
variants run from the exact same Git commit in disposable worktrees; only
the prepared-parent variant receives the explicitly experimental patch.

## A and B: measure before choosing a faster path

MediaWiki 1.43 exposes the edit's canonical output through the public
PageUpdater::prepareUpdate() / PreparedUpdate contract. The original
forced SMW UpdateJob reparses the parent. The candidate reuses the exact
committed parent's complete SemanticData, copies it through MediaWiki's
JsonCodec, and models the pinned SMW 7.4.1 UpdateJob store path. It leaves
the child reparse and ordinary secondary updates untouched.

This is deliberately NOT production code. ParserData::updateStore()
is marked private by SMW; the experiment measures the upper bound and
checks semantics before selecting a maintainable interface. The alternate
UpdateJob::SEMANTIC_DATA serializer omits options and extension data, so
it must not be assumed equivalent. A missing/wrong prepared output fails
the experiment rather than silently making the performance result look good.

The study performs real revisions on an explicitly isolated MariaDB and
Redis socket, two alternating passes, both content languages, each of the
four roles, 3 and 100 initial siblings, one warm-up and two measured
creations per cell. It compares all public and selected structural SMW
properties/subobjects before and after ordinary jobs, requires the
first rendered child to show the true parent without purge or reload,
and records save, PRESEND, first view, POSTSEND/job drain and warm view
times, parser counts by subject, store writes, SQL profiler counts and
queued job counts. Profiler overhead and same-process caches affect the
CLI timings. The separate real PageForms HTTP smoke test uses SQLite and
SQL-backed cache, not MariaDB/Redis, and supplies illustrative
uninstrumented save + first GET timings (one sample per role/skin).
No browser/network/CDN timings or production speedups are claimed.

## C: cache invalidations

The explicit parser metadata deletion guards same-second creation/purge.
WikiPage::doPurge() handles page_touched and HTML caches. The reading
fragment hook is also invoked through TitleSquidURLs when applicable;
direct fragment eviction protects paths where that hook is not called.
Do not remove an operation until cache-specific tests prove redundancy.

## D: attachment and E: failure handling

An existing attached child may have other parents and descendants whose
inherited debate membership changes. Attachment returns to the parent
rather than the child. Audit the real existing-argument path with SMW
and warm caches before sharing this creation-specific refresh.
For failures, distinguish an actual parent-edit rejection from a
successful source edit with delayed index/cache work; recovery must be
idempotent and preserve rights and concurrent changes. Neither behavior
is changed in this measurement PR.

## Acceptance

Inspect the paired data and investigate any semantic mismatch or
unmeasurable candidate. Retain the proven baseline unless results justify
a safe, maintainable implementation. No production merge/deployment of
the experimental patch.
