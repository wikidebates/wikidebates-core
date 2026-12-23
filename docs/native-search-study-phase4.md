# Native search study — phase 4: optional runtime completion

The first runtime component is deliberately separate from MediaWiki's native
REST search, OpenSearch, Special:Search and duplicate detection. No existing
request is intercepted. This allows validating the service before changing
Vector or Minerva.

- The new Action API module is `action=wikidebatesgroupedcompletion&q=nucl&limit=5`.
- Its configuration flag is `$wgWikidebatesNativeSearchEnabled = false` by
  default. Keep it disabled until the integration pilot has been reviewed.
- The API returns `status` (ok, partial, unsupported), and arrays named
  `debates` and `arguments` with canonical page ID, title and local URL.
  Limit is per group (1–10). An unsupported or partial response must not
  suppress native suggestions. Status ok means the two retrieval paths
  completed, not that every relevant page was retrieved.
- A per-wiki WAN cache holds category-seeded debate titles and direct local
  redirect aliases for 300 seconds. A cache miss requires at most two bounded
  read queries. The catalogue is intentionally not an authoritative public
  page inventory: it can omit new or uncategorized debates.
- Strict normalized contiguous-word matching allows only the last token to
  be a prefix. It matches accents, apostrophes and hyphens without semantic
  inference. No approximate acronym expansion in the catalogue. Native
  completion may still have its own fuzzy matching.
- Native completion overfetches at most 25 candidates (15 by default).
  Current public revisions, user read permission, and literal page type are
  checked before presentation. Cached alias matches also require the same
  current direct redirect target and page IDs. Redirect chains and
  fragment redirects are left to native navigation.
- No new DB table, E5 call, SMW query, public API response cache, or stored
  visitor query log is introduced. There is a bounded shared catalogue cache.
  Direct navigation, advanced query syntax and other namespaces remain native.

## Predeployment CLI test

From a private checkout of this branch, replay the prior reports while the
public API flag stays off. The test only reads the wiki, fills the experimental
WAN cache if needed and writes a new private report. No page, search index,
configuration or model changes.

```sh
SOURCE="$HOME/wd-native-search-lab"
MW="$HOME/www/farm.wikidebates.org/w"
cd "$SOURCE"
git pull --ff-only
php tests/nativeSearchCompletion.php
cd "$MW"
for wiki in fr en; do
	MW_INSTALL_PATH="$MW" php maintenance/run.php \
		"$SOURCE/maintenance/BenchmarkGroupedCompletion.php" \
		--wiki="$wiki" \
		--input="$HOME/wd-native-search-lexical-$wiki.json" \
		--output="$HOME/wd-native-grouped-completion-$wiki.json" || break
done
```

The timing includes catalogue lookup, title ranking, native completion
and current-page validation, but excludes HTTP and browser rendering. First
call is reported separately (not necessarily a cold-cache measurement).
Report query counts and partial/unsupported results; do not infer relevance
from coverage or force a nonempty group. The pilot has not yet been exercised
against the actual farm DB/cache/search service. Local PHP 8.4 syntax checks
and a regression test with MediaWiki doubles succeeded; the local PHP build
lacks mbstring and intl, so that run used a temporary ICU CLI test shim.
The repository test uses the real PHP extensions in a normal environment.

## Next integration gates

Connect the API to each skin without replacing native exact-title navigation,
advanced search, or accessibility/keyboard contracts. Ensure stale responses
cannot replace newer queries and native fallback remains available. Add
graded relevance validation and diagnostics for the HTTP/CLI latency gap.
The full results page and hybrid semantic ranking are separate next steps.
