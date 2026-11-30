# Native recent debate portals (FR / EN)

Replace the content of each existing portal page, not the editorial homepage,
with its respective parser function:

    {{#recentdebates:modified}}
    {{#recentdebates:active}}
    {{#recentdebates:created}}

The default full view renders the italic note, preserves hover-map links and
adds the localized Portals category. No semantic preview/extra fields are
written or read. The page title and technical category names remain in
resources/wiki-names.json; visible wording remains in the FR/EN i18n catalogues.

## Migration of pages embedding previews

Before deploying the version that removes the old SMW fields, replace any
reads of Contenu à afficher (Content to display) with these direct calls,
in their existing sections. The supplied FR/EN homepages no longer use them;
FR Portail:Contributions still has created and active previews to migrate.

    {{#recentdebates:modified|view=preview}}
    {{#recentdebates:active|view=preview}}
    {{#recentdebates:created|view=preview}}

These preview calls already exist in the preceding release. Switch the homepage
and any transcluded homepage templates first, then deploy this release and
purge the homepage so its new expansion buttons are generated. Do not remove
the generic Additional content / Contenu supplémentaire template globally:
other wiki pages may still consume it. Inspect the live FR/EN wikitext and
transclusions before deleting any old property definitions or templates.
The extension no longer stores either retired field. Normal semantic refresh
of the three portal pages removes their former values; no blanket database
deletion is required. The actual live wiki edits are outside this repository.

Modified scans the 150 most recently human-edited Debate or Argument pages.
It displays each current public parent once, in first-appearance order.
Active scans 250 such pages and ranks by the number of distinct source pages
per exact parent, not by revision count; ties use descending localized title.
The default active list contains five debates. Both exclude Wikirobot, ChatGPT,
accounts currently in the unexpired MediaWiki bot group, and edits marked
rc_bot while the flag remains in recentchanges. The latest eligible public
revision is used even if a bot edited the same page subsequently. Revisions
with suppressed text or author are not activity signals. Anonymous editors
remain eligible. The revision table has no permanent per-revision bot flag,
so old flags that have been purged and former bot memberships cannot be
reconstructed exactly. Parent relations reflect the current semantic graph.

The revision timeline is read in indexed, keyset-paged batches, stopping at
150/250 distinct eligible pages. Modified and active calls sharing a single
ParserOutput reuse the same ordered source prefix and fetch only missing
parent relations. A modified-only render never intentionally scans a full
250-source sample. The parser-local context is not serialized or persisted. The current parent relations are fetched in
one exact-identity, Page-valued SQLStore query (SMW 7.3.1 / 7.4.1), without
SMW's general query engine or per-page property reads. Public page and category
membership checks are retained, but stop when the requested view and its
expansion IDs are filled. Both portals share public page reads and native
HTML links with ParserOutput link registration. Creation attribution messages
and repeated author links are resolved once per displayed list. The separate
recent-contributions panel now uses the same latest-human revision policy.
Measure live query plans and latency before claiming a numerical gain.
Created returns up to 25 current public debates in descending order of actual
first revision timestamp, with public creator and localized date, using
MediaWiki's indexed revision history rather than copied semantic dates.
Creation remains a chronological inventory, including debates created by a bot;
the bot filter affects modification/activity rankings, not page existence.
A suppressed creator is never rendered. Redirects, hidden source revisions,
nonpublic and stale category members are excluded from the lists.

Preview sizes are 5 / 5 / 10. Modified expands by up to six further items
then links to Special:RecentChanges. Created expands by all remaining items
then links to the full portal. No missing-index placeholders or skipped items.
Full modified lists include the first result; full active defaults to five;
full created lists include at most 25.

Optional limit=N limits displayed rows (1-250) within the fixed historical
sample. Optional view=preview renders a direct homepage window; view=extra
renders a continuation. The native more button supplies a strictly bounded
ordered list of public page IDs via view=extra|ids=..., at most six modified
or fifteen created IDs. The click reads only those pages and, for creations,
their first-revision metadata. It rechecks current public visibility and
category membership and preserves the preview's snapshot order, even after
the ranking changes. Deleted/restricted/recategorized pages are omitted.
No additional ranking query, semantic preview read, persistent snapshot
cache or stored HTML is necessary. A successful response includes a
wk-recent-debates-extra wrapper; parse errors remain retryable. The old
publish=no option still suppresses full-view category membership; no view
writes the retired properties.

The page-owned parser/HTML cache policy continues to apply. Purge the
homepage after deployment; its snapshot remains until its own cache
refreshes. The direct expansion uses the existing API parse queue, with no
persistent browser success cache. Generic more-content buttons remain
unchanged for nonportal callers. No new JS module, database table, cache
layer, Variables, Arrays, Loops or nested #ask is required.

The integration workflow exercises the real FR/EN MediaWiki 1.43 / SMW 7.4.1
parser, human-only ranking, creation timestamps, direct preview and
nonoverlapping snapshot expansion, removal of old semantic values, and
homepage category isolation. The browser regression suite tests native and
generic expansion, malformed inputs and retry behavior. Compare the live
homepage output and cold/cache-hit timings after migration; direct reads
avoid semantic HTML intermediates but also move ranking work to homepage
cache misses.


## Read-only comparison on the live wiki

After deploying the new code, compare the existing revision-timeline scan
against the diagnostic per-category-page latest-human-revision query, and
two independent samples against one incrementally shared sample:

    php maintenance/run.php Wikidebates:BenchmarkRecentDebates --wiki=fr --repeats=3
    php maintenance/run.php Wikidebates:BenchmarkRecentDebates --wiki=en --repeats=3

From the farm's MediaWiki root. The diagnostic uses the same visibility and
bot rules as production, alternates pair order, verifies exact ordered
results, and reports elapsed PHP time, SELECT count/time and additional peak
PHP memory. It emits no page contents or titles. CLI/SQL timings are not
HTTP measurements; DB and process caches may warm, and concurrent wiki
edits can cause a mismatch. Do not select the page-first query without
representative exact-match measurements on both live wikis. It lives only
in the diagnostic test helper, not a production fallback. The full creation
list still uses the indexed earliest-revision lookup; no unmeasured
replacement was introduced.

Pagination regression tests force multiple SQL batches with tied revision
timestamps, repeated source pages and resumed shared contexts in FR/EN.
MediaWiki 1.43 requires orExpr() (not or()) when combining an expression group.
