# Native search result types — index preparation (stage 1)

## Scope and compatibility

This first stage adds an opt-in CirrusSearch field, `wikidebates_type`.
It deliberately does not enable filters, result labels or change ranking.
The Farm currently pins CirrusSearch
`3175dbb503462f4fb725dcf3cbaccc4ad6d3afe2` and uses MediaWiki 1.43.

- MediaWiki `SearchIndexFields` registers the field with the engine's
  keyword mapping (CirrusSearch uses a keyword-analyzed text field with
  norms disabled).
- `SearchDataForIndex2` supplies the exact revision being indexed, so the
  classifier does not fetch another revision.
- The field uses the same fast parser as `PublicSearchPage::classify`.
  Categories and title punctuation are not classification evidence.
- Values are `debate`, `argument`, `other` and `unknown`.
  Non-main namespaces and public ordinary pages are other. Restricted,
  suppressed or unavailable main-namespace content is unknown.
  Redirect sources are not debates or arguments; CirrusSearch indexes
  redirect aliases on the canonical destination document.
- Do not use the index field to relax or replace the current public
  revision and authorization checks in grouped search or completion.

## Activation boundary

`$wgWikidebatesNativeSearchTypeIndexEnabled` defaults to false.
No server-side setting or index has been changed by this patch.

Before enabling it in production, validate the mapping on a disposable
CirrusSearch/Elasticsearch installation and establish a complete index
migration and rollback procedure for both wikis. Do not enable user-facing
filters on a partially populated index. Missing and unknown types must
not silently be treated as other.

CirrusSearch's ParserOutputPageProperties caches field content for six
hours using page ID, revision ID and page touched time. Existing cached
documents may lack the new field; a migration must handle these caches
and verify coverage after reindexing. A mapping update alone is insufficient.
Do not clear unrelated caches or run a production reindex automatically.

## Remaining stages

- Extract the field for the native Special:Search engine only, using
  `CirrusSearch::EXTRA_FIELDS_TO_EXTRACT` and result extension data.
- Apply a filter before pagination and scoring, with the existing
  namespaces and query syntax intact. Validate query rewrite, redirect
  results, exact navigation, advanced search forms and interwiki handling.
- Add native labels and filter navigation, and preserve the hybrid panel's
  existing eligibility and verified ranking.
- Extend the real HTTP/browser suite for Vector and Minerva, FR and EN;
  add tests against real CirrusSearch, not only MediaWiki's fallback engine.
  Verify mapping, data updates, all-result coverage, pagination and
  unchanged unfiltered results. Measure latency and extra backend requests.
- Only after these checks, follow the usual Core/Farm coordination.
  No automatic deployment or production index migration.

The projection fixtures in `tests/nativeSearchCompletion.php` exercise
the same classifier used by the grouped search, including false-positive
categories, language-specific template names and restricted content.
