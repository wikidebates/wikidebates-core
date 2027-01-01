# Native search study — phase 1

This laboratory is separate from the deployed duplicate detector (Core #278). It
does not change the search engine, its indexes, configuration, skins, or web API.
Do not install or activate another search backend before measuring the existing one.

## Integration map (MediaWiki 1.43)

- Vector's resources/skins.vector.search/restSearchClient.js normally calls
  /rest.php/v1/search/title, configurable through wgVectorSearchApiUrl and the
  client override. The REST handler invokes completionSearchWithVariants.
- Minerva's resources/skins.minerva.scripts/search.js uses MobileFrontend
  SearchGateway on mobile; its desktop fallback is different. Capture the
  actual anonymous browser requests on both skins before selecting an integration.
- Action API prefixsearch also invokes completionSearchWithVariants. The older
  PrefixSearchBackend hook is deprecated (warnings since 1.41), so do not adopt
  it as the general extension seam without evaluating the configured backend.
- SpecialSearch calls searchTitle and searchText; it also has distinct exact
  navigation, namespace profiles, pagination and suggestion logic. The REST
  page search combines title and text results, but is not a measurement of
  SpecialSearch HTML or redirect behaviour.
- SearchEngineFactory uses the configured search type or the database default.
  Having CirrusSearch as a Farm submodule does not establish that it is enabled.
- SpecialSearchSetupEngine, SpecialSearchResults, and ShowSearchHit are
  candidate integration points. Inspect their contracts and preserve native
  advanced searches and access checks before modifying the page.

## Read-only baseline

Run from a private checkout of this branch, not from the production extension
directory. Python uses only its standard library. The PHP command loads the
actual MediaWiki installation. The CLI configuration might differ from web
configuration; compare the browser paths and the web extensions before drawing
conclusions.

```sh
MW="$HOME/www/farm.wikidebates.org/w"
SOURCE="$HOME/wd-native-search-lab"
git clone --branch research/native-search-baseline --single-branch https://github.com/wikidebates/wikidebates-core.git "$SOURCE"
cd "$MW"
for wiki in fr en; do
	MW_INSTALL_PATH="$MW" php maintenance/run.php "$SOURCE/maintenance/AuditNativeSearch.php" --wiki="$wiki"
done
cd "$SOURCE/semantic-search"
python3 -m unittest -v test_benchmark_native.py
python3 benchmark_native.py --rounds 1 --output "$HOME/wd-native-search-baseline.json"
```

The HTTP runner measures 32 exploratory queries per language, four endpoints
and 10 results per request by default. It records ordered page IDs and titles,
HTTP status and cache headers, empty responses, errors, median and P95.
Requests are sequential, with at least 350 ms by default between calls; stop on
HTTP 429/503 or eight consecutive failures. Reports are private and cannot
overwrite existing reports. Use a new filename for later runs. Use --wiki fr or
--wiki en to restrict traffic. There are no user queries in the test corpus.

The Action API tests explicitly use namespace 0; REST follows its native
namespace behaviour. Report differences rather than assume identical ranking.
The timing includes HTTP and JSON parsing, not browser rendering or per-keystroke
latency. The first round is not a guaranteed cold cache. The test corpus is not
a gold relevance set; the number of results is not precision or recall.

## Next experiments / acceptance gates

1. Establish the effective FR/EN backend. Capture requests and timing from real
   Vector and Minerva autocomplete plus native Special:Search (including exact
   title, redirect, advanced search, pagination, keyboard access).
2. Add verified exact titles/redirects and independently graded relevance for
   200–300 balanced queries. Judge debates and arguments separately, with graded
   topical relevance and opposite positions equally eligible. Freeze held-out
   cases before calibrating. Measure nDCG@10, MRR, recall where judgments permit,
   zero results, latency and errors.
3. Compare lexical enhancements and the existing E5 title index in an offline
   harness. Compare query/passage encoding to the current symmetric query/query
   index; keep separate corpora and model signatures. Add debate titles and
   metadata, then content chunks. Evaluate RRF and parent-debate expansion
   separately; do not reuse duplicate thresholds or NLI.
4. Prototype full search first, on the default namespace-0 profile only, behind
   an explicit disabled-by-default flag. Preserve exact title navigation,
   redirects, advanced syntax, permissions, native fallback and pagination.
   Use actual page identity and the existing Wikidebates page classifier; never
   infer page type from title punctuation. Test group filters and context
   metadata without changing native URLs.
5. Autocomplete is a separate ranking task: protect exact/prefix matches,
   measure time to first useful suggestion, test keyboard/focus/touch and stale
   requests. Consider semantic supplementation only after a debounce, with a
   sufficient query and weak lexical results. Keep stable selection and allow
   cancellation; never block lexical results on the semantic service.
6. Measure CPU, RSS, timeouts, cache correctness, concurrent traffic, and impact
   on AddArgument. Existing service can reject busy requests, so do not add
   live traffic until isolation, quotas or scheduling are demonstrated.
7. Only then enable a scoped pilot using the coordinated Core/Farm deployment
   protocol. No changes to current duplicate behaviour are part of this phase.

## Archived lexical prototype

The standalone `maintenance/BenchmarkNativeSearchLexical.php` diagnostic
had no maintained caller in Core or Farm. Its original implementation is
preserved in Git at `6058caa1aef5d82f21d65a132f5fafbd77b90cc0`.
Use the documented paired search studies for current comparisons. The
archived diagnostic must not be interpreted as a current production benchmark.
The historical data and study reports remain unchanged.
