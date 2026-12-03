# Native search study — phase 5: grouped lexical results

The two runtime pilots are independently disabled by default:

- `$wgWikidebatesNativeSearchEnabled`: grouped completion Action API
  (no change to the skins' native suggestion client yet).
- `$wgWikidebatesNativeSearchResultsEnabled`: supplementary grouped panel
  in Special:Search for ordinary first-page GET searches with main namespace
  included and the default profile. Explicit advanced query syntax, additional
  request parameters, other profiles, explicit prefix, sorting and pagination
  remain native. Exact-title navigation is untouched. The panel never replaces
  the native result list, total count, snippets or pagination.

The full-search path makes independent native CirrusSearch requests filtered
by the existing localized debate and argument categories. At most 15 candidates
are read from each call. If fewer than three verified native results are
available in a group and the query has two to eight significant words, the
group may issue one literal quoted OR fallback query. Relaxed-only hits
require exact whole-title, contiguous phrase or complete significant-word
evidence in the title. Native content matches remain eligible. The ranker
does not assert topical relevance or equivalence. There are at most four
additional CirrusSearch calls, and at most five displayed links per group.

The completion and full-search paths share a current-public-revision
validator. It checks anonymous and caller read access, revision visibility,
main namespace, wikitext and literal page type. The per-request cache only
reuses validation within the same request. Empty groups are omitted, and the
panel is omitted on partial failure. The supplementary links are escaped by
MediaWiki Html helpers. A small ResourceLoader module moves the panel above
the native result list, without replacing the search form, altering result
counts or making another browser HTTP request. With JavaScript disabled it
remains below the native results.

No new database table, semantic daemon request, deployment configuration or
native search settings are introduced. Semantic debate ranking and both
native skin adapters remain separate implementation steps.

## Private checkout replay

The previous completion benchmark now accepts `--mode completion` (default)
or `--mode search`. The latter replays the same 32 lexical queries for each
wiki. Neither flag needs enabling on the server. No wiki pages or indexes
are modified; completion may populate the experimental WAN catalogue cache.

```sh
SOURCE="$HOME/wd-native-search-lab"
MW="$HOME/www/farm.wikidebates.org/w"
cd "$SOURCE"
git pull --ff-only
php tests/nativeSearchCompletion.php
cd "$MW"
for wiki in fr en; do
	for mode in completion search; do
		MW_INSTALL_PATH="$MW" php maintenance/run.php \
			"$SOURCE/maintenance/BenchmarkGroupedCompletion.php" \
			--wiki="$wiki" \
			--mode="$mode" \
			--input="$HOME/wd-native-search-lexical-$wiki.json" \
			--output="$HOME/wd-native-grouped-$mode-$wiki.json" || exit 1
	done
done
```

Local syntax checks under PHP 8.4.24, the expanded standalone MediaWiki-double
regression test and a JavaScript DOM-double placement check passed. The local
PHP lacks intl and mbstring, so the PHP regression run used the same temporary
ICU test shim as phase 4; real MediaWiki, browser, native PHP extensions and
HTTP latency still require validation. These are not new production latency
or relevance measurements. Both flags must stay off until the corresponding
integration tests and coordinated deployment have been reviewed.
