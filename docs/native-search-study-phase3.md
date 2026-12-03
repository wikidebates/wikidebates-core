# Native search study — phase 3: offline debate ranking

The category export returned 206 FR and 29 EN debate pages, all with at
least one simple metadata field. This is a category-seeded, verified
snapshot, not a proof of complete coverage of all wiki content.

The three E5 matrices for these 235 debates occupy about 2.07 MiB of
float32 vector storage in total (excluding model and metadata). The
matrix-only median lookup time was approximately 0.07–0.09 ms.
Do not compare this directly with HTTP latency or encoding time.

No single E5 representation wins every query. Metadata improves
some topical matches that have no title overlap, but can dilute
direct title matches. The 29-page English corpus often lacks an
appropriate debate. The page named "Debate test?" is also present
and should be reviewed by the wiki owner; the lab does not silently
remove any pages. No production threshold or schema change is approved.

## Replayable prototype

The Python lab scripts do not contact MediaWiki or the semantic daemon,
change production state, or depend on ONNX/NumPy.

```sh
cd semantic-search
python3 -m unittest -v test_rank_native_debates.py
for wiki in fr en; do
	python3 evaluate_native_debates.py \
		--debates "$HOME/wd-native-debate-vectors-$wiki.json" \
		--lexical "$HOME/wd-native-search-lexical-$wiki.json"
done
```

Ten local unit tests passed. The two pairs of saved reports agreed on
the copied lexical results. On the 15 manually selected title anchors,
first-result hit counts were native 10, relaxed 9, query-title 14,
passage-title 15, passage-metadata 14, hybrid 15. The four negative
controls produced zero hybrid result lists with items. These targets
and thresholds were selected after inspecting the reports; this is
an exploratory sanity check, not an independent relevance benchmark.
Native content matches are retained as candidates even if the title
alone provides no evidence. Consequently the hybrid can still return
irrelevant native hits. Some legitimate reformulations still produce
no debate. Do not interpret absence of a target title as a negative
judgment of the full text or of the arguments.

Separate completion prototype: strict normalized contiguous token
matching, allowing only the final token to be a prefix. It can accept
explicit aliases in addition to the title. No E5 call. Replaying
observed candidate titles (184/206 FR, 29/29 EN), it retrieves a
chosen target for all five prefix cases with specified targets.
These are not full corpus results; aliases were not present in the
saved rankings and their benefits have not been measured. Preserve
native completion, redirects and exact navigation during integration.

## Implementation decisions and remaining gates

- Keep CirrusSearch for full-text search, including existing advanced
  operators and namespaces. Use category-filtered retrieval for the two
  independent result groups; do not make a blanket OR rewrite.
- Implement independent debate completion using a small cached catalog
  of public verified debate titles and redirect aliases. Validate
  visibility and page identity at serving time. No semantic inference
  on every keystroke. Keep native completion available on failure.
- Keep the existing duplicate model and protocol unchanged. Evaluate
  separate title and metadata debate vectors using the existing encoder
  process, not a second always-running model. Corpus changes must be
  incrementally reconciled; test failure isolation and memory budgets.
- Port the candidate-fusion policy to a bounded runtime service only
  after validating its contracts, and compare argument retrieval and
  parent-debate evidence. Native relevance scores and cosine scores
  are not interchangeable. The current numerical floors and RRF
  weights are experimental and language-specific.
- Annotate an independent, larger bilingual set with graded relevance,
  including absent topics, aliases, names, typos and opposite
  viewpoints. Add negative controls beyond the four known examples.
- Test HTTP costs, Vector/Minerva UI integration, keyboard and screen
  reader behavior, Special:Search exact navigation, pagination,
  advanced search, permissions, and contention with AddArgument.
  Enable any production integration behind a disabled-by-default flag.

This commit is restricted to laboratory code and documentation. No
full reports, vectors, configuration or wiki data dumps are committed.
