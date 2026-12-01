# Retirement of redundant semantic page numbers

The Argument and Debate renderers no longer emit `Argument number` / `Numéro d'argument` and `Debate number` / `Numéro de débat`. These values duplicated MediaWiki's local page ID. The orphan initialization warning resolves the parent by ID through MediaWiki's WikiPageFactory instead of a Semantic MediaWiki query. The same-day grace period, parent relations, other semantic properties, and existing initialization parameter format are unchanged. Historical numeric substrings (such as `id-123`) remain supported.

This change does not remove existing wiki property pages or perform a store-wide rebuild. After deployment, reparse/update the affected pages or retire the stored property values separately. Audit wiki-side models, queries and other extensions before deleting the four localized property pages.
