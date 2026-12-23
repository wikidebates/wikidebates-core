# Existing-argument attachment and failed creation audit

Research only, with the deployed creation fix kept intact.

The existing attachment path edits the parent through the standard edit
API, preserves the existing child's revision, and redirects to the
parent. It does not currently call the creation-specific PRESEND refresh.
Unlike a newly created child, an existing child can have an independent
old debate, warm parser cache entries and descendants.

The audit uses actual MediaWiki 1.43.12 / SMW 7.4.1 SQL-store revisions,
the native attachment POST operation with a real session/token in a CLI
FauxRequest, and all four relation types in FR/EN. A pre-existing child
and its descendant already belong to another debate. Their normal parser
cache entries are warmed before the new attachment. It observes stored
relations before reading HTML, then observes the redirected parent,
child and descendant, both after PRESEND and after ordinary jobs.
Source edits, revision identity and the starting fixture relationships
are hard assertions. Missing propagated semantic or HTML observations
are deliberately recorded as findings, not accepted as correctness.

This first diagnostic is single-process CLI with SQLite and the SQL
parser cache, not production Redis/CDN or a real HTTP benchmark. Reading
the initial HTML may itself schedule normal updates, so the subsequent
job result is explicitly after that observation. No explicit purge or
manual semantic refresh is performed between observations.

The audit also simulates an invalid parent schema after a hypothetical
FormEdit handoff, bypassing preflight solely inside the lab to exercise
the automatic hook. It checks that the real child is saved, the invalid
parent is unchanged and no fake edge is indexed. The renderer currently
has a same-day grace period before its detailed recovery warning.
The experiment does not claim that a normal FormEdit request accepts an
invalid parent at preflight.

## Next decision

If propagation is missing, keep source changes, rights, cycle protection
and revision checks intact. Consider targeted parent/child coherence
before redirect; assess descendants separately, since updating an
unbounded subtree in the foreground is not acceptable. For failed
creation, distinguish failure of the actual parent edit from lag in
indexing. A private, author-scoped notice with an explicit native
attachment retry would be safer than a public cache-dependent warning
or an automatic replay of a stale graph plan.

## First targeted correction

All eight original diagnostic scenarios reproduced the same defect: the parent
source renders the new child, but even after ordinary jobs the already-used
child and its descendant lack the new debate membership. Reuse the proven
creation PRESEND pair refresh on a successful attachment API edit, with no
new child revision. The test now requires the parent edge, child membership
(including the old root), and the actual cached child banner to be correct
before redirect and after ordinary jobs. Descendant propagation remains a
separate bounded asynchronous design problem; do not mistake the pair fix for
a complete graph fix or restore the retired broad semantic-cache purge hook.

The first pair test exposed a limitation of the single-process audit: core
ParserOutputAccess retains its last ten ParserOutput objects by revision in a
private request-local LRU. A purge of the persistent ParserCache does not clear
this LRU. The revised test instantiates a fresh access object for every simulated
view, asserts the persistent cache really was warmed, and adds real independent
HTTP attachment/redirect/view tests in both skins. The original observation was
not sufficient to establish a stale cache across HTTP requests.

## Bounded descendant propagation prototype

The direct pair test passed independently (408 real HTTP assertions on the prior
head). On a successful existing-child attachment, enqueue work POSTSEND only if
the refreshed child's source is not a verified leaf. Use the same public literal
relation reader as attachment, resolve aliases, plan a reachable DAG and sort
parent-first (shared nodes once). Each job processes up to five descendants;
continuations retain only bounded page identities and offsets. Each semantic write
commits before the next dependent parse. Reuse ArgumentSemanticRefresh for the
forced SMW update and targeted cache invalidation; no child source revisions,
no whole-wiki cache invalidation. The new job uses MediaWiki's explicit
JOB_NO_EXPLICIT_TRX_ROUND flag, unlike a nested save callback.

Limits deliberately match the existing 250-node / 1500-edge verification budget.
Unsupported dynamic relations, cycles or larger graphs produce a failed job
rather than an unbounded or silently partial traversal. A changed canonical
page identity/revision causes a bounded replan (two restarts), never replay of
old source. This does not claim atomic isolation from ordinary concurrent
wiki edits or redirect retargeting between batches, nor retroactive repair of
old attachments. Verify real queue behavior and performance before deployment.

## Explicit creation failure and recovery

The automatic source-link hook reports its actual success or failure to the
marked FormEdit POST only. On a saved child with a refused parent edit, replace
the ordinary success redirect with a 303 to AddArgument. Store at most five
pending one-shot notices in the editor's session, matched by revision ID and
exact parent, relation and title. The special page consumes only a matching
notice, stays non-cacheable, links to the saved argument and reuses the normal
CSRF-protected attachment form. Successful creation and ordinary edits keep
their previous behavior. No parser-cache metadata, JavaScript, SMW property or
automatic replay is needed. A disappeared or unauthorized parent still allows
the editor to see the saved argument (subject to normal read rights), but not
to attach it until the context is valid again.

The HTTP lab refuses the parent MultiContentSave only inside the marked
FormEdit POST. It checks the child's successful save, unchanged parent, private
one-shot notice in Vector and Minerva, rejection of altered/shared URLs and
explicit retry without a child revision, with and without real SMW in FR/EN.

MediaWiki 1.43.12 PageUpdater::getAtomicSectionUpdate invokes PageSaveComplete
inside PRESEND, ordinarily after SpecialPageAfterExecute. The initial HTTP
failure case saved the child and correctly left the parent unchanged, but the
special-page hook finalized the notice too early. Queue a small PRESEND
finalizer after the child save's existing update, retaining the validated
request target until that finalizer executes. MediaWikiEntryPoint commits the
main transaction, executes PRESEND and saves the session before ActionEntryPoint
outputs the redirect. Neither manual transaction management nor SMW reads are
needed to decide whether the source link failed.
