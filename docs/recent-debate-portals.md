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
purge the homepage so its new expansion buttons are generated. The generic
Additional content / Contenu supplémentaire button is retired: the French
model only reads the retired semantic property through #show. Old data-page
buttons no longer submit parse requests. Migrate any remaining wiki pages
using those buttons and inspect FR/EN transclusions before deleting the
legacy templates or property definitions.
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
refreshes. The direct expansion uses the existing concurrency/retry queue,
but posts only mode and bounded IDs to action=wikidebatesrecentdebates.
The server does not construct a parser for this route. The response is private
with zero max-age and the latest bucket has no persistent browser success
cache. Simultaneous identical requests may share pending work only; subsequent
activations always revalidate on the server. Existing cached clients still use
the parser function. Native failures are retryable, never silently replaced
with a second generic parse request. Only native more-content buttons carrying
recent debate IDs are handled; the old template name and its dedicated parse
cache have been removed. No new JS module, database table, cache layer,
Variables, Arrays, Loops or nested #ask is required.

The integration workflow exercises the real FR/EN MediaWiki 1.43 / SMW 7.4.1
parser, human-only ranking, creation timestamps, direct preview and
nonoverlapping snapshot expansion, removal of old semantic values, and
homepage category isolation. The browser regression suite tests native
expansion, malformed inputs and retry behavior; the Node suite also verifies
that retired generic buttons issue no requests. Compare the live
homepage output and cold/cache-hit timings after migration; direct reads
avoid semantic HTML intermediates but also move ranking work to homepage
cache misses.


## Direct expansion API laboratory comparison (2026-12-08)

Core c5e6f488f31fa5d221450d3c1281f2ca45a5901a, modern fullstack workflow
48119123416: seven timed samples per route/mode/language after two warmup
iterations, alternating route order. Exact expansion DOM parity and visibility
revocation/restoration were checked in both languages.

| Wiki | Mode | action=parse median (ms) | Native median (ms) |
| --- | --- | ---: | ---: |
| FR | modified | 3.077 | 0.686 |
| FR | created | 3.501 | 0.859 |
| EN | modified | 3.094 | 0.681 |
| EN | created | 3.578 | 0.868 |

These are in-process ApiMain measurements, not HTTP, network, overall page
load or production latency. They justify switching the bounded expansion
client only. The recent-contributions panel keeps its existing parse route.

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


## Production benchmark decision (2026-11-30)

The site administrator supplied paired CLI measurements from the FR and EN
production wikis on PHP 8.4.28, MediaWiki 1.43.12, SMW 7.4.1 and MySQL-compatible
storage, at Core d11cf4adbb28f68ca7eac19f9733944ad8df4c6c. Both languages
reported zero mismatches (including 150/250 source-prefix comparisons and
shared context comparisons). FR returned 150/250 sources, EN 48/48.

Mean elapsed milliseconds for iterations 2 and 3 of the context comparison:

| Wiki | Independent | Shared | SELECTs independent / shared |
| --- | ---: | ---: | ---: |
| FR | 6.263 | 4.237 | 9 / 6 |
| EN | 2.514 | 1.209 | 8 / 4 |

The page-first reader was modestly faster for isolated warm samples. The
first FR 250-source pair, however, took approximately 425 ms for the
timeline and 771 ms for page-first. These are not controlled cold-cache
measurements and do not establish a general worst-case bound. Retain the
incremental timeline reader because the warm absolute difference is small,
shared prefixes are demonstrably useful, and switching would require a
new comparison of the shared strategies on cache misses. The alternative
remains diagnostic-only; there is no runtime switch or fallback.

## Optional semantic revision metadata

The native recent portals do not read SMW's creation date (_CDAT),
modification date (_MDAT), last editor (_LEDT), or Semantic Extra Special
Properties' page creator (_CUSER). They read revision and actor records
instead. The real FR/EN portal tests run with automatic SMW revision
metadata disabled and without SemanticExtraSpecialProperties.

On 2026-11-30, production FR and EN confirmed that
`$smwgPageSpecialProperties = []` and SESP is unloaded. The one-time
cleanup removed retired metadata from all ordinary current subjects.
A small number of historical values remain intentionally untouched.
See [retired semantic metadata](retired-semantic-metadata.md) for the
production audit, its limitations, and the decision not to delete
semantic identities or run a destructive rebuild for these values.
No runtime configuration change is made by this repository.
