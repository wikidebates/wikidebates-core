# Native search study — phase 10: fresh-query evaluation

## Live V2 regression run (phase 9)

The 64 previously used queries yielded the following observations:

| Metric | FR V1 | FR V2 | EN V1 | EN V2 |
| --- | ---: | ---: | ---: | ---: |
| Nonempty argument lists | 25 | 28 | 19 | 27 |
| Displayed arguments | 117 | 134 | 79 | 108 |
| Median ms | 113.736 | 139.182 | 91.824 | 117.621 |
| p95 ms | 183.786 | 227.457 | 128.737 | 155.079 |

There are 43 changed ordered argument lists, 97 added and 51 removed
argument occurrences. Eleven empty lists are recovered; none is lost.
All 64 debate lists are identical. Four synthetic negative controls
stay empty. EN "basic inc" succeeds even when the daemon returns busy.
V1 times include the audit; the runs are not paired timings.

The improvements are mainly prefix/typo recovery and some better
semantic ordering. There are still irrelevant native results, near-
duplicate titles, and weak English paraphrase coverage. Do not equate
nonempty lists with relevance, and do not infer missing pages from
empty search results. The experiment is not a production rollout.

## Freeze a new evaluation set

tests/fixtures/native-search-holdout-v1.json defines 40 new query
strings per language: six prefixes, keywords, questions, paraphrases,
spelling variants and names each, plus four synthetic negative controls.
Each query has an intended meaning recorded before retrieval. None of
the strings was used in the original 64-query study; some topics overlap.
This is a fresh-query test, not a random sample of actual user traffic.
Do not change the set or V2 weights in response to its results. If a
new policy is tuned on it, it becomes development data and a new test
set is required.

## Paired live evaluation

Run maintenance/BenchmarkArgumentHoldout.php using the private
checkout and the existing socket, once for each wiki. It compares
grouped lexical retrieval, V1 and V2 on every query. All six mode
orders rotate to reduce cache/order effects. The normal two semantic
calls are sequential, with 250 ms spacing after every search. No new
embedding, database write, service restart or live configuration
change. Debate semantic enrichment is deliberately disabled in all
three modes to isolate the argument policy. The report retains
fallback and partial statuses, per-case times and argument/debate
lists; the review pool is deduplicated and sorted by a source-independent
hash. Stop after three consecutive incomplete searches, without
publishing a misleading full report. Reports are private and never
overwrite an existing file.

## Relevance review before changing the ranking again

Review the union of each query's top five arguments from the three
systems, without looking at system labels, rankings or scores. Use the
recorded intent and grade 0 (unrelated), 1 (related but not directly
helpful), 2 (substantively relevant), 3 (directly addresses the intent).
Any stance is eligible; do not score agreement, truth of the title or
political preference as relevance. Mark uncertain title-only judgments
as unknown rather than assuming the unseen content is irrelevant.
Resolve those by checking current public page contents or report the
uncertainty explicitly. Near-duplicate relevance and diversity are
separate. Measure P@5 (denominator five), success@5 (a grade >=2),
and pooled nDCG@5 where the pooled ideal DCG is positive; report zero-
ideal and incompletely judged queries separately. These are pooled
metrics, not recall against the entire wiki. Report per-language and
per-kind results, disagreement/uncertainty, negative controls and
paired latency (separate degraded semantic calls). Avoid claims of
statistical generalization from this small constructed sample.

Keep the lexical and V1 fallbacks and the debate group unchanged.
No changes to production code or V2 ranking in this phase.
