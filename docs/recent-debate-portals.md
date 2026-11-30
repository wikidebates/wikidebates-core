# Native recent debate portals (FR / EN)

Replace the content of each existing portal page, not the editorial homepage,
with its respective parser function:

    {{#recentdebates:modified}}
    {{#recentdebates:active}}
    {{#recentdebates:created}}

The default full view renders the italic note, preserves hover-map links and
publishes the existing semantic preview/extra fields (FR: Contenu à afficher,
Contenu supplémentaire; EN: Content to display, Additional content). All three
full publishing portals are placed in the localized Portals category. The
existing homepage and generic more-content button can continue to consume
those properties. Use Text properties, as in the original French installation.
The exact English property/page names should be verified before wiring the
English homepage; they are centralized in resources/wiki-names.json.

Modified scans the 150 latest modified Debate or Argument pages using the
existing native SMW modification-date property and Parent debate relations.
It displays each current public parent once, in first-appearance order.
Active scans 250 such pages and ranks by the number of distinct source pages
per exact parent, not by revision count; ties use descending localized title.
The default active list contains five debates.
Created returns up to 25 current public debates in descending order of actual
first revision timestamp, with public creator and localized date, using
MediaWiki's indexed revision history rather than copied semantic dates.
A suppressed creator is never rendered. Redirects, hidden source revisions,
nonpublic and stale category members are excluded from the lists.

Preview sizes are 5 / 5 / 10. Modified expands by up to six further items
then links to Special:RecentChanges. Created expands by all remaining items
then links to the full portal. No missing-index placeholders or skipped items.
Full modified lists include the first result; full active defaults to five;
full created lists include at most 25.

Optional limit=N limits displayed rows (1-250) within the fixed historical
sample. Optional view=preview or view=extra renders only the requested window
without semantic writes; the preview button points to the localized portal
page and relies on its published extra field. For a test or a standalone
portal that has no homepage semantic consumers, use publish=no to render the
full list without semantic writes or category membership.

No new JavaScript, database tables, cache layer, Variables, Arrays, Loops or
nested #ask are required. The existing page-owned parser/HTML cache policy
continues to apply: refresh the owning portal before comparing it or its
published preview on the homepage. Test the actual homepage expansion after
deployment and only remove the old templates after checking transclusions.

The integration workflow exercises the real FR/EN MediaWiki 1.43 / SMW 7.4.1
parser, ranking, creation timestamps and semantic writes; the standalone
regression test covers exact parent identities and preview boundaries.
