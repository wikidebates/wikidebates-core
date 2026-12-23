# Argument renames and canonical link maintenance

MediaWiki 1.43 / PHP 8.4 / SMW 7.4.1, French and English.

## Interactive rename

The native move leaves its redirects intact. Only parents chosen for a
displayed-title change are edited immediately. A selected parent gets one
revision: automatic labels follow the rewritten literal target, explicit
labels exactly equal to the old title change, and verified targets of that
same argument are canonicalized. Other explicit labels, warnings and
unrelated source are preserved. The renderer never follows a redirect to
derive an automatic displayed title: the literal page parameter is the
fallback. A redirect still works as a link and as a graph relationship.
Unselected parents, Skip, an abandoned proposal, API moves and parents
with no eligible displayed title are left to maintenance. The renamed
argument itself is never edited by the follow-up.

The existing session/CSRF/revision/identity checks, normal edit API,
independent transaction rounds and the bounded retry for MariaDB 1020
remain on the interactive path. The targeted semantic refresh stays on
the write path. No work is introduced on ordinary views.

## Independent maintenance

Run from the MediaWiki installation with the matching installed extension.
The command requires the intended wiki ID (not just the farm's FR/EN alias)
and an existing registered contributor account with the appropriate edit
permissions. The account is never created automatically.

Preview first, without --write (replace ACCOUNT with the chosen account):

```sh
php maintenance/run.php Wikidebates:CanonicalizeArgumentTargets \
	--wiki=fr --expected-wiki=frwikidebates --actor=ACCOUNT
php maintenance/run.php Wikidebates:CanonicalizeArgumentTargets \
	--wiki=en --expected-wiki=enwikidebates --actor=ACCOUNT
```

Confirm the actual WikiMap IDs in the site's configuration before running.
The normal scan uses native backlinks to redirect pages only as a shortlist.
An occasional audit with --all-pages also examines literal main-namespace
pages whose backlinks could be stale or missing. A --limit=100 and --after
cursor can bound a manual initial run. Without a limit, the script reads
the candidates in batches of 100.

Preview emits JSON lines with the parent ID, revision, exact old/new source
hashes, number of targets and validated redirect-chain identities.
No source revisions are saved. Review those results before enabling writes.

```sh
php maintenance/run.php Wikidebates:CanonicalizeArgumentTargets \
	--wiki=fr --expected-wiki=frwikidebates --actor=ACCOUNT --write
```

Repeat separately for EN. Use the same private per-wiki flock convention
as the existing nightly maintenance so two instances do not overlap;
save stdout/stderr in a private dated log. Schedule only after the
experimental results and the production preview have been reviewed.
No cron installation, merge or deployment is part of this change.

The writer preserves existing nonempty displayed titles, warnings and
redirects. Before replacing an alias with the canonical page, it fills an
empty or missing displayed title with the old literal page parameter so
that choosing Skip, or leaving a page unselected, survives maintenance.
The old address must remain a valid redirect until canonicalization.
It refuses ambiguous duplicate parameters, invalid or nonargument leaves,
self references and redirect loops/overlong chains. It uses the same
literal template scanner as interactive renaming, and resolves all remaining
aliases in a parent in one pass so they require one native revision.
The edit summary names the distinct canonical destinations (singular or
plural in the content language). Like the interactive rename, it includes
the rendered section prefix only if exactly one section was changed.

The CLI is a trusted maintenance write path, as in the bibliography writer:
it checks public readability and the existing actor's rights and uses
MediaWiki PageUpdater (not direct revision-table SQL writes or a web edit
session). It re-reads the exact parent and full redirect chains with primary
locking reads in a fresh transaction; a changed plan is refused rather than
merged. Native CAS and pre-save byte checks are retained. The committed
parent and affected child titles use the existing targeted SMW refresh and
cache invalidation. No broad cache purge, new index or daemon is needed.

An interrupted or refused edit remains eligible for a subsequent run if its
current source still contains a resolvable redirect. Inspect nonzero exits,
recorded attempts/results and MediaWiki deferred-update logs; a committed
edit with a refresh problem is not an invitation to rewrite its revision.

## Native graph responsiveness

The saving POST never polls the graph worker or repeats a successful
write. For creation, reuse, ordinary source/form saves, undo, rollback
and moves, the session-local editorial continuation admits the article
only when the actual current navigation has been rendered and checked.
A ready global or reviewed unaffected scoped read has no artificial
delay. During pending work a private non-storable response retries the
same authorized GET every second for at most 120 seconds, with a bounded
coalesced wakeup hint to the existing worker. A missing or superseded
render proof also takes this continuation. No stale parent banners or
incomplete successful article are shown. On a longer failure the saved
edit is preserved and the terminal response explains the condition.

A sealed, complete positive local batch of at most ten existing sources
can now publish a directional reverse-navigation proof before repair.
Its impact starts at the old/new changed typed children, not at every
edited source, and includes the old descendant closure (including cycles
and the suffix of paths with newly added edges). The exact current public
identity of every affected source is independently verified; unchanged
incoming paths can use the old graph without waiting for outgoing writes.
The read remains private, uncacheable, bound to all dirty tokens and the
index seal, and is re-observed before the editorial GET is released.
One native move can use the same path when its fresh old-title redirect
has no old graph state and the independently verified redirect bytes
name the new title of the same stable positive page ID. Resolved typed
edges are compared by their terminal IDs; the current titles are used
for permissions, rendering and root selection. A pure rename with
identical ordered logical edges and dependency bytes can also carry
forward the old bounded checkpoint in the verified final transaction.
No directional proof is carried into multi-chunk continuation. Creation,
moves without a proved fresh alias, unresolved targets, kind changes,
other exclusions, larger or ambiguous batches and unavailable proof
retain the ordinary conservative path.
The private observer must still prepare and publish the proof: this is
not an unconditional immediate read or a guarantee of worker latency.

Ordinary article reads outside that continuation are unchanged. Mutation
capture still journals even body-only revisions and touches: matching
literal relation fields alone do not prove equivalence of the full
expanded graph. This change does not waive revision or visibility checks
or authorize graph repair in a web request. For a complete single-chunk
positive reviewed batch with equivalent topology and unchanged dependency
bytes, the verified private writer may carry forward the unexpired global
checkpoint at the new repair epoch, after checking exact current evidence,
acknowledging all tokens, synchronizing the index and locking clean dirty
ranges. This never renews the checkpoint lifetime, nor avoids journaling
or private verification. Ambiguous, structural and larger batches retain
ordinary full assessment. Review FR/EN runtime seals and cache compatibility
before deployment.
