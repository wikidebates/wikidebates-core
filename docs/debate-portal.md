# Native debate portal (French and English)

The shared parser function renders the count and list previously supplied by
the wiki template. It uses the native MediaWiki page_props and categorylinks reader on complete
projections, with a temporary SMW fallback only for detected incomplete projections. No Variables, Lua, nested #ask or result template is needed.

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
translations from another wiki. The underlying topic property is Sujet de débat
on FR and Debate topic on EN. Links target the actual page, not an independently
stored debate-name property. Only publicly readable, existing nonredirect main
namespace pages are included, and hidden current revision text is excluded.

The count and list are based on the same set. Results are ordered by topic then
page title using the content-language ICU collation, then grouped into a single
heading per topic initial (e.g. E includes É, È and Ê). Digits share 0–9,
non-letter symbols share #, and debates without a topic appear in the final
localized group (Débats sans sujet renseigné / Debates with no topic specified).
A topic filter uses exact literal equality. Every portal call,
including filtered calls on category pages, uses the same grouping. Native
MediaWiki category membership and sort keys are unchanged. Queries read batches of
200; the 10,000-result safety guard reports an error instead of silently
truncating. No additional application data cache is introduced; the existing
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

## Native topic projection (preparation only)

The DebatePHP renderer additionally records `wikidebates-debate-topic` in
MediaWiki's existing page_props table. The JSON value is a single literal
topic (including the empty string for a rendered debate without a topic).
Multiple debate-renderer invocations on one page mark the projection ambiguous.
Only main-namespace local pages are eligible. Normal LinksUpdate owns persistence
and deletion; no new schema or configuration switch is needed.

This is a dual write: the existing SMW topic property and portal reader are
unchanged. An absent projection does not mean an empty topic. Before switching
the reader, refresh existing debates with supported MediaWiki maintenance and
compare complete public result sets and topic values with the old query. Check
SMW category hierarchy expansion against direct category membership, manually
annotated/nonstandard pages, multiple topic values, hidden/deleted revisions,
and parser-cache/secondary-data freshness. Do not remove the SMW property or
its writers on the basis of this preparatory change.

A read-only native reader and parity audit are staged separately. Compare the
whole topic set for each public page and exact category membership, not only
the displayed topic. An unindexed, ambiguous, unsupported or malformed
projection is a hard mismatch, never a silently missing topic. The audit
reports classifications, example public titles and timings, but no topic text.
It does not change the live portal or prove concurrent snapshot isolation.

## Native topic suggestions (staged)

The native reader also exposes a bounded, distinct topic catalogue and literal
Unicode prefix suggestions for Page Forms. The existing permission and current
revision visibility checks apply to every included debate. No shared cache or
extra SQL table is introduced. Empty or overly long prefixes do not scan the
catalogue. A missing, ambiguous or invalid projection causes an explicit error
rather than an incomplete catalogue. Page Forms continues to rank and limit its
API response; literal topic spelling is never replaced with a page title.

Do not change the three live topic fields until the native reader, refresh
coverage, complete legacy suggestion catalogue, and actual API timings have been
checked. Legacy autocomplete may contain values outside the native debate
collection, SMW Keyword normalization or underscore conversion. Differences
require explicit review, not automatic deletion. This read path does not solve
secondary-data freshness during concurrent edits on its own.

## Native portal read path

Production audit on 2026-12-07: 206 FR and 29 EN public debates were fully
projected; no ambiguous, invalid, unsupported or unindexed member remained.
All 23 standard filter audits per wiki matched the old membership and literal
topic sets. The audit now also tests all 72 section/progress intersections.
The ordinary complete portal uses one bounded primary SQL membership query,
reuses the checked public page identities and retains all existing ordering,
HTML, grouping and literal filters. No per-request SMW query is performed.
For an explicitly incomplete selected collection, the temporary legacy reader
preserves compatibility and the result is not cached. Without SMW, incomplete
collections report the existing unavailable message. Remove this fallback only
after the remaining readers and writes are retired. Custom literal category
filters use direct native membership; the current standard filters were
certified but arbitrary local category hierarchy semantics require review.
MediaWiki secondary-data freshness remains eventual; a portal cache can still
need purging. Suggestions match a literal prefix with ICU transliteration,
case folding and kana width normalization while returning exact source spelling.
The exact topic filter itself does not change semantics. SMW writes continue
until the live forms and portal are validated.
