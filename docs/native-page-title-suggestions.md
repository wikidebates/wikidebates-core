# Native page-title suggestions (draft)

This is the dormant first step of retiring Nom de page d'argument / Argument
page name and Nom de débat / Debate name. It does not change any existing
form, renderer, API route, semantic annotation or production configuration.

The legacy Page Forms property path queries SMW's stored values with a literal
prefix and limits results before the existing ranking. Ordinary category
autocomplete is not equivalent: it traverses descendants, can use display
titles, can cache results and currently lacks an explicit per-result read
permission check.

The candidate uses direct category membership, the primary MediaWiki database,
the current revision, anonymous and requesting-user read checks, and canonical
main-namespace titles. MariaDB uses an explicit accent-insensitive LIKE with
escaped wildcards; disposable SQLite tests use Unicode decomposition and case
folding. Direct local redirect aliases are supplemental, checked against their
current public source and current public target, and return the canonical title.
A chain, fragment, external or broken redirect is not suggested; the existing
manual input and relation resolution paths are untouched. No new table, cache,
index or configuration is introduced.

Before activation:
- Identify the actual FR/EN form field definitions and all direct or indirect
  name-property consumers, including dependent/mapped fields.
- Compare legacy property type, normalization, result sets and ordering
  against current production titles. Check accents, ligatures, punctuation,
  redirects, stale category membership and representative prefix latencies
  using MariaDB. SQLite folding is not a proof of full MariaDB collation parity.
- Add a narrowly scoped Page Forms source for the verified form variants and
  preserve all other field options. Test real forms, submission, page moves,
  free input and authorization. The current provider is not a public API.
- Switch consumers before retiring either renderer write. Keep the old
  properties and historical values until final SMW retirement.

This branch does not depend on the native graph work in Core #324, and must
not retire any relationship properties.
