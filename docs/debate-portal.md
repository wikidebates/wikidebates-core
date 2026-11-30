# Native debate portal (French and English)

The shared parser function renders the count and list previously supplied by
the wiki template. It uses the existing native SMW query interface and content
language catalogue. No Variables, Lua, nested #ask or result template is needed.

## Wiki usage

	{{#debateportal:}}

	{{#debateportal:|progress=constructed|section=politics}}

	{{#debateportal:|section=health|topic=Vaccination}}

The canonical keys are progress, section and topic. The previous French keys
avancement, rubrique and sujet are also accepted, as are Tout/Toutes/All.
Progress identifiers are all, constructed, under-construction, draft and
without-progress. Section identifiers and FR/EN category names are in
resources/debate-portal-sections.json. Other local category names are accepted
when they are literal, safe category titles. The English section names are
proposed translations and must be checked against the actual categories on EN
before deployment; use the actual local category title if different.

Topics are literal values already stored on the current wiki, not automatic
translations from another wiki. The underlying topic property is Sujet de débat
on FR and Debate topic on EN. Links target the actual page, not an independently
stored debate-name property. Only publicly readable, existing nonredirect main
namespace pages are included, and hidden current revision text is excluded.

The count and list are based on the same set. Results are ordered by topic then
page title using the content-language ICU collation; debates without a topic
appear last. A topic filter uses exact literal equality. Queries read batches of
200; the 10,000-result safety guard reports an error instead of silently
truncating. No additional application data cache is introduced; the existing
page-owned cache policy remains in effect. Purge the portal after changing its
data if the owning page's cached snapshot has not refreshed.

The old 200-item rendering limit and 250-item count limit are intentionally
removed. The current item markup is a bold topic followed by a linked debate
title, or just a linked title if the topic is empty. The original Resultat de
debat template was not supplied, so visual parity (including any hover-map
wrapper) needs verification before switching the French wiki.

The portal's existing SEO metadata and category remain on the wiki page.
Keep a temporary wrapper for existing callers of the old template, if needed,
containing only the native function call with the original parameters passed
through. No fallback query should be retained after verification.

## Validation

Run the standard regression suite. The modern full-stack workflow exercises
the function against real MediaWiki/SMW on disposable FR and EN installations
using tests/fullstackDebatePortal.php. Before replacing production wikitext, compare
filtered and unfiltered HTML, counts, links and topic ordering on both wikis.
