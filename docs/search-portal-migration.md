# Search portal PHP migration (FR/EN)

Status: draft; no on-wiki edits, no production activation. Source contracts:
the two read-only exports dated 2026-12-02. FR contains the search templates
and four forms; EN contains no search templates or corresponding query forms.
Neither export contains rendered HTML examples. The legacy query behavior is
the reference, including its limitations.

## Adapter plan

Keep existing Page Forms forms, field names, sidebar links, _run URLs, and
existing Common.css / Vector-2022.css styling. This is a migration of the model
logic, not a replacement of the form UI.

On a test wiki only, preserve each template's noinclude documentation and
replace its includeonly body as follows. The native category and tagcloud
printers expand the PHP parser functions directly, using their template
parameter. No on-wiki per-result or per-tag adapter is required by the PHP
search modes. This relies on the template expansion behavior tested against
SMW 7.4.1 and SRF 6.0.2; keep that regression test on dependency upgrades.

| FR template | includeonly body |
| --- | --- |
| Barre des rubriques | {{#wksearch:section-bar}} |
| Barre d'arborescence des mots-clés | {{#wksearch:keyword-tree&#124;type={{{type&#124;}}}&#124;keywords={{{mots-clés&#124;}}}}} |
| Recherche avancée | {{#wksearch:advanced&#124;type={{{type&#124;Débats}}}&#124;sections={{{rubriques&#124;}}}&#124;keywords={{{mots-clés&#124;}}}&#124;authors={{{auteurs&#124;}}}}} |
| Recherche par mots-clés | {{#wksearch:keywords&#124;type={{{type&#124;Débats}}}&#124;sections={{{rubriques&#124;}}}&#124;keywords={{{mots-clés&#124;}}}&#124;authors={{{auteurs&#124;}}}&#124;section-bar={{{barre-rubriques&#124;}}}}} |
| Nuage de recherche | {{#wksearch:cloud&#124;type={{{type&#124;Débats}}}&#124;sections={{{rubriques&#124;}}}&#124;keywords={{{mots-clés&#124;}}}&#124;authors={{{auteurs&#124;}}}&#124;section-bar={{{barre-rubriques&#124;}}}}} |
| Résultat de recherche (compatibility only) | {{#wksearch:result&#124;1={{{1&#124;}}}}} |

Copy the actual wikitext with literal pipes, not the table's HTML entity
escapes, from the fenced blocks below.

~~~wikitext
<includeonly>{{#wksearch:section-bar}}</includeonly>
~~~

~~~wikitext
<includeonly>{{#wksearch:keyword-tree
	|type={{{type|}}}
	|keywords={{{mots-clés|}}}
}}</includeonly>
~~~

~~~wikitext
<includeonly>{{#wksearch:advanced
	|type={{{type|Débats}}}
	|sections={{{rubriques|}}}
	|keywords={{{mots-clés|}}}
	|authors={{{auteurs|}}}
}}</includeonly>
~~~

~~~wikitext
<includeonly>{{#wksearch:keywords
	|type={{{type|Débats}}}
	|sections={{{rubriques|}}}
	|keywords={{{mots-clés|}}}
	|authors={{{auteurs|}}}
	|section-bar={{{barre-rubriques|}}}
}}</includeonly>
~~~

~~~wikitext
<includeonly>{{#wksearch:cloud
	|type={{{type|Débats}}}
	|sections={{{rubriques|}}}
	|keywords={{{mots-clés|}}}
	|authors={{{auteurs|}}}
	|section-bar={{{barre-rubriques|}}}
}}</includeonly>
~~~

~~~wikitext
<includeonly>{{#wksearch:result|1={{{1|}}}}}</includeonly>
~~~

Do not edit Mot-clé de nuage or Nombre de résultats d'une propriété during
cutover. The migrated cloud no longer calls them, so they can be retired
separately after auditing all remaining transclusions (the uploaded audit
did not enumerate their direct uses). The old cloud continues to work
until its own wrapper is migrated; no coordinated pair of edits is needed. Retain Nuage de mots-clés and Formulaire:Rechercher redirects.
The standalone Modèle:Rechercher is absent in the FR export.

English parser functions accept sections/keywords/authors and localized
property names, but do not activate or add links to the EN search portal
until the corresponding Page Forms forms exist.
The FR sidebar still points to Special:RunQuery/Recherche avancée.

## Comparison gates before cutover

- Actual rendered Vector and Minerva pages, logged out and logged in.
- Advanced: no criteria, zero/one/many results, 251+ results and further
  results link; multi-section OR; multiple keywords/authors AND; accented
  labels, apostrophes, plus signs and ampersands.
- Related: two and three keyword prefixes; removal of selected keywords;
  historical author omission for suggestions and section intersection;
  links preserve original type and keyword prefix only.
- Cloud: 0, 1, 14, 15, 49, 50 and more tags; widget dimensions, weighting,
  visual rendering, repeated tags, userparam isolation between two clouds,
  and selected keyword exclusion.
- Result adapter: real page title, old hover-map interaction, no external
  or non-main namespace target, normal link behavior on mobile.
- Test exact PF URL roundtrip, including accents, plus signs and ampersands.
- Compare native SMW query result limits and order, query errors, and
  output-cache behavior after modifying keywords/sections/authors.
- The direct keyword read is capped by the original inline SMW query
  settings. It deliberately does not expand the historical sample or change
  AND/OR rules. It follows the existing page-local parser-cache snapshot
  policy; no additional cache expiration or cross-page purge is introduced.
- Run php -l on both PHP sources and php tests/search-portal-contract.php.
  These tests cover the pure criteria contract, not integration.
- The full-stack workflow exercises advanced navigation with SMW 7.4.1 and
  cloud output with the production revision of SRF 6.0.2. Run
  `php tests/fullstackSearchCloud.php fr` and `php tests/fullstackSearchCloud.php en`
  with the isolated MediaWiki stack and the corresponding installed extensions.

The category and wordcloud printers are the actual configured SMW/SRF
implementations; they preserve more-link handling and ResourceLoader.
The integration tests render with no result or cloud template installed.
No claim of pixel equivalence, complete EN setup, or benchmark yet.

## Guarded FR migration

The manifest records the five page IDs, revision IDs and SHA-256 checksums
from the exact supplied FR export. `maintenance/MigrateSearchTemplates.php`
produces a read-only JSON preview/backup by default (`--preview FILE`).
It replaces only the unique includeonly body, preserving the documentation.
After visual/functional review, use `--apply FILE --approve SHA256 --actor NAME
--write` to save normal revisions. Any changed source, moved page, wrong wiki,
missing permission or unreviewed content refuses the operation. Edits are
sequential, not atomic across five pages; if interrupted, generate a fresh
preview. The original source backup and normal revision history permit rollback.
The script does not delete models, alter forms, or enable the EN portal.

## Exact source oracle

`tests/fixtures/search-template-legacy-fr.json.gz` contains only the eight
public template sources from the user-supplied FR audit of 2026-12-02, byte for
byte (gzip is used to keep the archived fixture small). Its decompressed
SHA-256 and the five original source checksums are verified in
`tests/fullstackSearchLegacy.php`. The disposable lab renders the original
transclusions, replaces only the five includeonly bodies, and compares
normalized text, ordered links, breadcrumb, result and SRF tag contracts.
The JSON report with both HTML outputs is retained by the existing workflow.
This comparison is distinct from a screenshot comparison on production skins.

The first exact-source comparison exposed two differences: native links used
`index.php?title=` instead of the original Page Forms short URLs, and the
raw DOM `textContent` joined adjacent block nodes when indentation was
removed. The PHP form links now preserve the legacy path, normalized field
prefix, tooltip and target. Text comparisons normalize block boundaries;
the old empty paragraph before a standalone section bar is intentionally
not reproduced. Result markup deliberately uses the active `hover-map`
contract rather than the retired hover-template markup. The visual cloud
layout remains randomized by the upstream SRF JavaScript.
