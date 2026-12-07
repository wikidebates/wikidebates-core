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

## Production consumer audit (2026-12-07)

The owner supplied a read-only audit of 695 FR and 314 EN technical pages,
with zero changed or unreadable records. FR has four live argument forms:
Objections (281247), Justifications (281248), Arguments pour (281227),
Arguments contre (281244). Justifications has both `property` and
`values from property`; the other three have only `property`. EN has four
analogous forms (10988, 10972, 18194, 18193) using `property=Argument title`
(the relationship to the actual text property must be verified). All eight
use one-token fields, no existing-values-only restriction; the delimiter
is `@@@` for Justifications and `;` elsewhere. Keep every other parameter.

The FR `MediaWiki:Movepagetext` revision 107616 additionally has two #ask
predicates for the current page title and category. `#wkpagetype:title|debates`
and `#wkpagetype:title|arguments` return 1 for matching public, nonredirect
main-namespace pages and otherwise the empty string. Preserve the existing
message text and title derivation in the first migration; verify subpage and
query-parameter move URLs in the real UI. The predicate does not cache.

The four localized name properties are Text (`_txt`). The earlier archived
number/parent comparison and storage audit fixtures must be preserved or
explicitly adapted in the eventual write-retirement PR. The lexical technical
namespace audit does not establish that dynamic consumers or main-namespace
semantic annotations are absent.

## Production prefix pilot (2026-12-07)

The 66 completed comparisons on PHP 8.4.28 / MediaWiki 1.43.12 returned no
errors. For the four actual text properties, 38 of 54 top-ten lists matched
exactly. Native per-prefix medians across the samples were 0.18–4.65 ms.
`Argument title` does not exist as an EN property page, resolves to `_wpg`,
and produced no results for any of the 12 tested prefixes. The native source
produced suggestions for nine of these prefixes.

The pilot showed that binary DB-key ordering (underscores after apostrophes)
changed the candidate window for God, and that short accented input could be
crowded out by unaccented candidates/aliases. Prefer case-insensitive literal
canonical prefixes, then accent-folded canonical prefixes; sort by the human
spelling with spaces instead of underscores before limiting; only supplement
with verified aliases from three characters. No persisted index or cache.
Recheck the affected prefixes and timings before rollout. These changes do not
promise byte-identical rankings to stale historical SMW values.
