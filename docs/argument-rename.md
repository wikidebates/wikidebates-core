# Argument renames and canonical link maintenance

MediaWiki 1.43 / PHP 8.4 / SMW 7.4.1, French and English.

## Interactive rename

The native move leaves its redirects intact. Only parents chosen for a
displayed-title change are edited immediately. A selected parent gets one
revision: the explicit displayed titles equal to the old title change, and
the verified literal targets of that same argument are canonicalized.
Other explicit labels, warnings and unrelated source are preserved.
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

The writer does not change a displayed-title parameter (including an empty
or absent parameter), warnings, or redirects. An empty or missing displayed
title naturally falls back to the new canonical page name in the renderer.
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
