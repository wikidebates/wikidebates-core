# Native search study — phase 13: combined search validation

## Completed browser gate

The HTTP tests at Core 88ef7ea and Minerva 575ef3c passed all eight
language/skin/flag scenarios using MediaWiki 1.43.12, PHP 8.4 and Chromium.
Core 23/23, Vector 1/1 and Minerva 6/6 checks passed at those commits.
The earlier real-API error was an invalid ParamValidator constant
(PARAM_DFLT instead of PARAM_DEFAULT). The tests now cover omitted and
explicit limits, invalid bounds, canonical redirects, disabled features,
native fallback and localized type labels. The test wiki uses SQLite:
this is not a real CirrusSearch or E5 benchmark.

## Prepare current public debate inventories

Run the following from the private checkout and the existing MediaWiki
installation, with a new private work directory. The inventory exporter
reads the current public debate revisions, and the Python preview checks
the manifest and the current snapshot (if one exists).

	umask 077
	SOURCE="$HOME/wd-native-search-lab"
	MW="$HOME/www/farm.wikidebates.org/w"
	PYTHON="$HOME/wikidebates-embeddings-test/.venv/bin/python"
	BASE="$HOME/wikidebates-semantic"
	WORK=$(mktemp -d "$HOME/wd-native-debates-ready.XXXXXX")
	cd "$MW"
	for wiki in fr en; do
	    MW_INSTALL_PATH="$MW" php maintenance/run.php \
	        "$SOURCE/maintenance/ExportNativeSearchDebates.php" \
	        --wiki="$wiki" --output="$WORK/$wiki.json" || exit 1
	    OPENBLAS_NUM_THREADS=1 "$PYTHON" "$SOURCE/semantic-search/debate_index.py" \
	        --base "$BASE" --wiki "$wiki" --file "$WORK/$wiki.json" || exit 1
	done
	printf '%s\n' "$WORK"

No --publish, daemon restart, second model, production feature flag or
new embedding is needed for this preparation. Reports must be reviewed
before publishing. In particular reject changed or unexpectedly small
inventories; the existing mass-removal safeguards stay enabled.

## Paired combined comparison (after controlled daemon rollout)

BenchmarkArgumentHoldout.php now supports --compare-combined. It keeps
the 40 frozen queries per language and alternates the order of two
searches: V2 arguments with lexical debates, then V2 arguments with
hybrid debates. The original three-mode argument evaluation is unchanged
when the option is absent. The V2 ranking is not changed.

Before running, the service must support the private native-search
action, with complete debate snapshots for the requested wiki.
A real PHP client request with the standard 150 ms deadline checks
nonempty argument and all three debate lists. Failure stops before
the benchmark, rather than silently treating a lexical fallback as
successful combined search. This preflight is not a proof of revision
freshness. PHP still verifies current revisions and permissions on
every returned debate candidate.

	MW_INSTALL_PATH="$MW" php maintenance/run.php \
	    "$SOURCE/maintenance/BenchmarkArgumentHoldout.php" \
	    --wiki=fr --socket="$BASE/run/search.sock" \
	    --compare-combined --output="$WORK/fr-combined.json"

Repeat for en, with a different output path. Each run performs 80
searches plus one preflight probe, sequentially, with 250 ms spacing.
The report separates healthy and degraded pairs, records debate
semantic statuses and negative-control hits in both groups, counts
debate/argument ranking changes and recovered/lost debate lists,
and reports paired latency differences for healthy pairs only.
A healthy pair has complete lexical retrieval, equal ok/skipped
argument semantic statuses, and an ok/skipped debate semantic status.
Report the actual count of successful debate-semantic requests as
well as the healthy pair count; intentional skips are not semantic hits.

The debate review pool has a stable, source-independent order.
Argument rank changes in a healthy pair warrant investigation; V2
does not use a parent bonus, so enabling debates should not directly
alter its ranking. Concurrent page/index updates and non-deterministic
retrieval may still cause differences between live requests.
No claim of recall, independent relevance or browser latency follows
from this paired CLI comparison.

Do not restart the active duplicate-detection daemon or enable the web
flags solely to perform the inventory preview. Actual model contention,
current debate coverage, the real CirrusSearch full-search panel and
HTTP performance remain to be checked before activation.
