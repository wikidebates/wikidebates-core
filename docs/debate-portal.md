# Native debate portal (French and English)

The shared parser function renders the count and list previously supplied by
the wiki template. It uses only native MediaWiki page_props and categorylinks.
An incomplete selected collection reports the localized unavailable message
without caching a partial result. No Variables, Lua, SMW fallback, nested #ask
or result template is needed.

## Wiki usage

	{{#debateportal:}}

	{{#debateportal:|progress=constructed|section=politics}}

	{{#debateportal:|section=health|topic=Vaccination}}

The canonical keys are progress, section and topic. The previous French keys
avancement, rubrique and sujet are also accepted, as are Tout/Toutes/All.
Progress identifiers are all, constructed, under-construction, draft and
without-progress. Section identifiers and FR/EN category names are in
resources/debate-portal-sections.json. Other local category names are accepted
when they are literal, safe category titles. The 18 English category names are confirmed by the site owner, including
Economy (not Economics).

Topics are literal values already stored on the current wiki, not automatic
translations from another wiki. The underlying page property is wikidebates-debate-topic. Links target the actual page, not an independently
stored debate-name property. Only publicly readable, existing nonredirect main
namespace pages are included, and hidden current revision text is excluded.

The count and list are based on the same set. Results are ordered by topic then
page title using the content-language ICU collation, then grouped into a single
heading per topic initial (e.g. E includes É, È and Ê). Digits share 0–9,
non-letter symbols share #, and debates without a topic appear in the final
localized group (Débats sans sujet renseigné / Debates with no topic specified).
A topic filter uses exact literal equality. Every portal call,
including filtered calls on category pages, uses the same grouping. Native
MediaWiki category membership and sort keys are unchanged. The bounded native query's 10,000-result safety guard reports an error instead
of silently truncating. No additional application data cache is introduced; the existing
page-owned cache policy remains in effect. Purge the portal after changing its
data if the owning page's cached snapshot has not refreshed.

The old 200-item rendering limit and 250-item count limit are intentionally
removed. The item markup preserves the original Resultat de debat template:
a plain topic, a colon and the linked title wrapped in span.hover-map for the
existing argument-map preview. The topic label (Sujet/Topic, used as a title
attribute) and the colon punctuation come from the extension's i18n messages in
the wiki content language. French uses a nonbreaking space before the colon;
English has no preceding space. Both use a normal space after the colon.
For a missing topic, the empty prefix and its separator are omitted. No new
client script or fallback template is needed.

The portal's existing SEO metadata and category remain on the wiki page.
Keep a temporary wrapper for existing callers of the old template, if needed,
containing only the native function call with the original parameters passed
through. No fallback query should be retained after verification.

## Validation

Run the standard regression suite. The modern full-stack workflow exercises
the function against real MediaWiki/SMW on disposable FR and EN installations
using tests/fullstackDebatePortal.php. Before replacing production wikitext, compare
filtered and unfiltered HTML, counts, links and topic ordering on both wikis.

## Native topic projection and suggestions

The DebatePHP renderer records `wikidebates-debate-topic` in the existing
`page_props` table. The JSON value is a single literal topic, including the empty
string for a rendered debate without a topic. Multiple debate-renderer
invocations mark the projection ambiguous; parser-local strip tokens mark it
unsupported. Normal LinksUpdate owns persistence and deletion. An absent
projection is not an empty topic. No additional schema, configuration or
shared cache is introduced.

Page Forms uses the explicit `values from debate topics` source. The two
production forms were migrated on 2026-12-07: FR Formulaire:Débat revision
291690 and EN Form:Debate revision 34887. Public topic suggestions use the
same projection and preserve literal spelling; incomplete coverage is an
explicit error. Existing native categories and missing-topic categories remain.

## Native portal read path

Production audit on 2026-12-07: 206 FR and 29 EN public debates were fully
projected; no ambiguous, invalid, unsupported or unindexed member remained.
All 23 standard filter audits per wiki matched the old membership and literal
topic sets. The audit now also tests all 72 section/progress intersections.
The ordinary complete portal uses one bounded primary SQL membership query,
reuses the checked public page identities and retains all existing ordering,
HTML, grouping and literal filters. No per-request SMW query is performed.
The transitional runtime SMW fallback and redundant topic write are retired
together. The old parity audit is superseded by a native coverage audit
(`php maintenance/run.php Wikidebates:AuditNativeDebatePortal --wiki=fr`, and en).
The report's `complete` field certifies recognized projection coverage, not
legacy parity or revision freshness. Historical parity remains documented
above; the old audit is available in Git history at the deployed candidate.

Custom literal category
filters use direct native membership; the current standard filters were
certified but arbitrary local category hierarchy semantics require review.
MediaWiki secondary-data freshness remains eventual; a portal cache can still
need purging. Suggestions match a literal prefix with ICU transliteration,
case folding and kana width normalization while returning exact source spelling.
The exact topic filter itself does not change semantics. The renderer no longer writes Sujet de débat / Debate topic. No property page,
alias or stored SMW row is deleted by this release. Ordinary MediaWiki/SMW
updates retire obsolete annotations; any eventual targeted cleanup requires
separate evidence and must use supported update mechanisms.

The frozen real-render comparison restores only the 25 exact historical topic
case records from successful run 47722955212 (artifact 16018790525), plus the
single invalid-topic error subobject from the same immutable reference. The
first paired candidate run (47796023041, artifact 16049501346) showed that all
144 render records were otherwise identical, including the unrelated error
subobject, apart from timing measurements. Actual parser and persisted store
snapshots must omit the retired topic values; the historical reconstruction is
comparison-only.
