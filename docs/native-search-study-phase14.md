# Native search study — phase 14: debate ranking calibration

The running pilot is pinned to 0243908. This branch is a private-checkout
experiment based on that exact commit, not a change to the live daemon,
deployed PHP code or search flags. The default debate ranker and all
argument ranking policies remain unchanged.

## Paired replay on identical verified candidates

BenchmarkDebateRanking.php uses the same 40 frozen cases per language as
BenchmarkArgumentHoldout.php. They have already been examined: treat this
as calibration, not an independent holdout. One real combined retrieval
per case, plus the same 150 ms transport preflight per wiki, with 250 ms
spacing. Capture native and relaxed lexical lists and up to 10 candidates
per semantic representation, preserving scores and original ranks after
current revision, type and anonymous permission checks. Never export
unchecked socket rows. Report received/verified row counts (not unique
pages). Degraded captures are reported separately and excluded from the
paired ranking comparison. Three consecutive degraded cases stop the run.

Replay lexical and all six debate policies on those exact same inputs:

| Mode | Policy |
| --- | --- |
| lexical | Native lexical reference without semantic ranking |
| reference | Existing hybrid policy |
| floors-01 | Add 0.01 to all three per-language floors |
| floors-02 | Add 0.02 to all three per-language floors |
| cap-1 | At most one consensus-only candidate in the displayed list |
| cap-2 | At most two consensus-only candidates in the displayed list |
| strict-consensus | Metadata and at least one title representation in top 3 above the floors, at least one of the strong representations at rank 1 |

A consensus-only candidate is neither a native hit nor supported by the
existing (including fuzzy) title evidence. A weak relaxed OR match does
not exempt it from the cap. The cap is applied after sorting and before
the output limit. Native hits and title-supported candidates remain
eligible; the displayed list can still truncate them. The floor variants
are deliberately narrow: they change semantic score gates, not the
lexical/fuzzy admission path. No E5 scores are calibrated probabilities.
The default method uses reference; the web UI cannot select these
experimental policies.

The report checks that the reference replay is identical to the actual
combined result. It records counts, coverage, changes, top-one changes,
lost/recovered lists, negative controls and per-case evidence. Capture
latency is for the existing combined retrieval, not a paired latency
benchmark between the offline policies. The replay is limited to the
retrieved candidate pool, not all indexed pages.

## Running

Use a separate detached checkout of the experiment, never the active
pilot worktree. With the production socket and both debate snapshots
complete:

	php "$SOURCE/tests/nativeSearchCompletion.php"
	MW_INSTALL_PATH="$MW" php "$MW/maintenance/run.php" \
		"$SOURCE/maintenance/BenchmarkDebateRanking.php" \
		--wiki=fr --socket="$BASE/run/search.sock" --output="$WORK/fr-ranking.json"

Repeat for en. Output must be a new path in a private directory. No
writes to wiki pages, no service restart or vector re-encoding are needed
(the query itself still requires normal E5 inference).

## Evaluation

Review the pooled result titles and query intentions without seeing mode
names, scores or ranks. Grade each pooled page once: 3 directly answers
the same question, 2 strongly relevant, 1 adjacent theme, 0 unrelated.
Compare nDCG@5 (pooled judgments, not exhaustive recall), first-result
quality, relevant-result coverage and off-topic counts by language and
query kind. Inspect losses on paraphrases, typos and incomplete titles.
Do not pick a winner simply for having fewer results or more nonempty
lists. Lock the candidate policy before a new, disjoint bilingual corpus
is graded. This first calibration cannot establish generalization or
content-level relevance.
