# Native search result types — index preparation (stage 1)

## Scope and compatibility

This draft adds an opt-in CirrusSearch field, `wikidebates_type`, and an
independently gated filter adapter. Neither is enabled by default; result
labels and navigation are implemented behind the same readiness gate.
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

## Filter adapter (stage 2)

The pinned CirrusSearch exposes immutable SearchQuery objects at the
protected searchTextReal entry point. The adapter adds a native contextual
term filter before the backend request, without modifying parsed text or
rebuilding the search engine's ranking. It copies all query properties;
CirrusSearch's forRewrittenQuery already preserves contextual filters.

Do not change the default wgSearchType from CirrusSearch: its near-match
and namespace-prefix hooks test that value literally. Instead, use a
separate registered SearchMappings backend. On a disposable test wiki only,
after the mapping and index are prepared, the adapter can be tested using:

```php
$wgSearchTypeAlternatives[] = 'WikidebatesTypedCirrusSearch';
$wgWikidebatesNativeSearchTypeIndexEnabled = true;
$wgWikidebatesNativeSearchTypeFiltersEnabled = true;
```

A filtered Special:Search URL includes both srbackend and wdtype, e.g.
`srbackend=WikidebatesTypedCirrusSearch&wdtype=debate`.
Only SpecialSearchSetupEngine configures the filter on that specific
engine object. Grouped search, autocomplete and native go navigation
retain their original backend. The ordinary native query is returned
unchanged when there is no recognized filter. The Other filter matches
only explicit other values, not missing/unknown fields.

CirrusSearch deliberately treats all contextual filters as host-wiki-only;
cross-wiki result searches remain unchanged on All and are not part of the
filtered local list. This needs explicit verification in the integration lab.

The native pagination and did-you-mean links carry wdtype via
SpecialSearch::setExtraParam. The existing hybrid panel is only filtered
at presentation time and is skipped for other. The native profile tabs retain the selected filter.

## Presentation and navigation (stage 3)

Labels use the native ShowSearchHit hook for main-namespace content, after
the native permission check, and ShowSearchHitTitle for localized namespace
labels (including file/thumbnail results). Do not label missing/unknown
main-namespace data as an ordinary page. Namespace label text comes from
the wiki's content language, and only an exact redundant title prefix is
removed, preserving native highlight markup and the real title link.

The four navigation links are rendered server-side before the result list
using SpecialSearchResults. JavaScript only moves the navigation above the
native result information and supplementary panel; it does not fetch or
filter results. With JavaScript disabled, the links remain usable.
HTML form-associated hidden inputs are outside the advanced namespace
fieldset: the pinned AdvancedSearch extension removes that fieldset while
reconstructing its form. Verify this behavior in real browser tests.
Profile switching retains the filter; filtered links preserve the search,
operators, selected namespaces, prefix, sort, limit and AdvancedSearch state
without copying offsets or namespace preference-saving tokens.

## Remaining stages

- Validate the contextual filter before pagination and scoring, with
  namespaces and syntax intact, including query rewrite, redirect results,
  exact navigation, advanced search forms and interwiki handling.
- Extend the real HTTP/browser suite for Vector and Minerva, FR and EN;
  add tests against real CirrusSearch, not only MediaWiki's fallback engine.
  Verify mapping, data updates, all-result coverage, pagination and
  unchanged unfiltered results. Measure latency and extra backend requests.
- Only after these checks, follow the usual Core/Farm coordination.
  No automatic deployment or production index migration.

The projection fixtures in `tests/nativeSearchCompletion.php` exercise
the same classifier used by the grouped search, including false-positive
categories, language-specific template names and restricted content.

## Real backend integration lab

The new `native-search-types.yml` workflow uses a fresh GitHub-hosted runner
per language and skin, MediaWiki 1.43.12 / PHP 8.4, Elasticsearch 7.10.2,
and the exact Farm revisions of CirrusSearch, Elastica, AdvancedSearch,
Vector and MobileFrontend at the time of this change. The Minerva fork in
the Farm is private; the public Minerva revision already used by the
AddArgument HTTP workflow is used here instead. Exact private-fork
verification remains a Farm acceptance step. No deployment app token or
private repository credentials are used by this workflow. The isolated
Elasticsearch container only binds to localhost; the runner destroys the
container after the job. No deployment configuration or production data is
used. The test corpus includes more than one result page per type, a
misleading category, localized namespace labels, a redirect and a page type
change. It compares all ranked native links with filters disabled/enabled,
checks indexed fields and exact total/partition across pagination, namespace
and operator constraints, advanced form association, hybrid group selection
and no-JavaScript rendering. The screenshot is a disposable lab artifact.

This lab checks a controlled small corpus, not production latency or all
permission/suppression cases; the migration and performance acceptance
checks remain separate. Do not treat a successful SQL fallback workflow as
validation of this new CirrusSearch workflow.

## Migration coverage gate (read-only audit)

`maintenance/AuditNativeSearchTypes.php` reports the mapping and counts
of known types, missing values, invalid values, unknown values and
non-main-namespace inconsistencies across the active local page index
aliases of the configured CirrusSearch backend. It uses exact count
aggregations, no source documents, no writes, and no refresh. It rejects
partial/timed-out results. `--require-ready` fails if coverage is incomplete,
unknown pages remain, or the index is empty. This conservative gate is
intentional: any unknown content must be investigated without treating it
as a public ordinary page. The audit checks indexed documents, not database
completeness or current-revision parity; those are separate checks.

The disposable CI lab now creates an index without the classification,
checks that coverage is incomplete, enables the index flag, updates the
existing mapping without destructive options, reindexes with parsing, and
requires complete coverage. It compares index UUIDs before and after to
ensure the existing page indexes were not replaced. Filters remain disabled
until the subsequent browser test. The lab uses no WAN cache; a production
migration must account for the existing six-hour CirrusSearch field-data
cache and ongoing updates before enabling filters on either wiki.

For an actual installation, run the audit separately in each wiki's existing
CLI configuration, before and after a separately approved migration. Do
not enable filters until the audit and all remaining acceptance checks pass.
The script does not itself update any configuration or index.

### Queue handling in the migration

In this pinned CirrusSearch version, the default cluster write isolation
means `ForceSearchIndex` may queue `ElasticaWrite` jobs even without
`--queue`. The FR/Vector migration run confirmed that both mappings could
be updated in place while all 28 existing page documents were still missing
the field. The lab now drains the job queue after each indexing operation
and refreshes the index before auditing. For the migration and subsequent
updates, it uses a full document update (no `--skipLinks --indexOnSkip`,
which is intended only for the first pass of an empty-index bootstrap and
can replace link information). On production, do not indiscriminately run
unrelated jobs or force a global refresh; allow the normal workers and
refresh interval to finish, then audit coverage. A successful force-index
command alone does not establish readiness.

## First successful real-backend validation

Workflow 47437479627 passed all four language/skin combinations on commit
28faadc99189abd04d2365b06abfb43da91820be. The French Vector audit reported
29 indexed documents, with zero missing, unknown or invalid classifications.
All 25 matching fixtures were partitioned into 7 debates, 7 arguments and
11 other pages, with native pagination and unchanged unfiltered ranked links.
The lab now records alternating HTTP timings for disabled/All and the three
filtered modes (two warm-up rounds, ten measured rounds per mode). These
are diagnostic timings only, not production benchmarks or a latency gate.

## Lifecycle and access-control acceptance

The second integration corpus is created only after the functional and timing
runs. It tests a denied anonymous read, deletion and a move from the main
namespace to Help, using real MediaWiki API mutations. It also hides the
comment of a current revision using RevisionDelete: the existing strict
public classifier rejects any nonzero revision visibility flags, including
hidden metadata. MediaWiki does not permit hiding the text of the current
revision via this API. The tests check the actual index after the ordinary
CirrusSearch jobs (not an extra forced reindex) and check native result labels
and filter membership. Missing or unknown values fail the coverage gate.

This policy deliberately does not convert an unknown type to other. If a
production audit finds unknown pages, inspect the cause before activation;
do not assume they are ordinary pages. The new field, like the native index,
is eventually consistent with edits, deletions and visibility changes. A
change in read policy that does not trigger native index updates also needs
an index refresh procedure. No extra per-result database lookup is added.
The lab's artificial permission hook is never loaded by production.

Both Core and Farm are public repositories; their coordinated-deployment
policy expressly excludes private Minerva source and credentials from CI.
Use the public Minerva baseline for CI and test the actual private skin only
in a trusted local/private installation. Do not copy its contents or use a
private installation token on a public candidate runner.

### Initial timing evidence (workflow 47440307112)

| Lab | Disabled median / p95 (ms) | All median / p95 (ms) | Debate median / p95 (ms) | Argument median / p95 (ms) | Other median / p95 (ms) |
| --- | ---: | ---: | ---: | ---: | ---: |
| FR Vector | 87.6 / 109.1 | 90.2 / 112.0 | 94.1 / 99.0 | 90.6 / 103.6 | 91.1 / 97.6 |
| EN Vector | 70.9 / 86.0 | 71.7 / 93.1 | 72.2 / 84.2 | 71.1 / 81.6 | 72.9 / 83.9 |
| EN Minerva | 72.0 / 91.2 | 71.6 / 92.8 | 75.5 / 86.9 | 72.5 / 89.3 | 70.5 / 83.5 |

Ten measured requests per mode. FR Minerva was superseded by the next
commit before completion. The first three jobs passed the main functional
checks and emitted timings, but failed the subsequent change-of-type
check because the last benchmark round disabled the test-only filter flag.
The benchmark now restores its original flag in a finally block. These
figures are preliminary controlled-lab evidence only; the semantic daemon
was disabled, the corpus is small and the runners are shared.
