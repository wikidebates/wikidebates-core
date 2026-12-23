# Native search study — phase 2: debate retrieval

The observed FR/EN CLI measurements show that native CirrusSearch completion
takes about 3 ms median, while the full-text search takes about 10–23 ms.
Those values exclude HTTP overhead and are measured in a reused PHP process.
The relaxed query reduces the number of empty result sets from 25 to 10 on
the 64 exploratory queries. Category filters produced no cross-type hits in
the measured sample. Neither coverage nor the absence of cross-type hits is
a substitute for relevance judgments or a complete category audit.

Use the existing category filters for the first lexical prototype. Do not
change CirrusSearch schema/settings or the existing duplicate service.

## Separate debate corpus experiment

From the private checkout, run the following against the same MediaWiki
install used for the previous benchmark. It uses the category index only to
seed the inventory and verifies public current revisions with the literal
template parser. The category seed can omit pages whose category is missing
or stale. Nonliteral templates and redirects are excluded. Metadata is limited
to plain topic, expanded topic, and keyword values; no rendered content,
template expansion, or argument text is included. This is not a production
index or a comprehensive corpus audit.

```sh
cd "$HOME/wd-native-search-lab"
git pull --ff-only
SOURCE="$PWD"
MW="$HOME/www/farm.wikidebates.org/w"
cd "$MW"
for wiki in fr en; do
	MW_INSTALL_PATH="$MW" php maintenance/run.php \
		"$SOURCE/maintenance/ExportNativeSearchDebates.php" \
		--wiki="$wiki" \
		--output="$HOME/wd-native-debates-$wiki.json" || break
done
```

With the same local pinned E5 Base FP32 ONNX snapshot, compare three separate
retrieval modes: query/query titles, query/passage titles, and query/passage
title plus literal metadata. All queries retain the query prefix. The lab
only adapts the tokenizer's input prefix in a single-threaded, offline process;
the live encoder, SQLite database, socket and service are not modified or
used. The comparison builds one temporary in-memory matrix at a time,
using the existing 128-token limit. There is no model download.
The 32 previously measured queries for each wiki are reused; the category
filtered lexical lists are copied into the report for manual grading.

```sh
cd "$SOURCE/semantic-search"
PYTHON="$HOME/wikidebates-embeddings-test/.venv/bin/python"
"$PYTHON" -m unittest -v test_benchmark_debate_vectors.py
for wiki in fr en; do
	nice -n 10 env OPENBLAS_NUM_THREADS=1 OMP_NUM_THREADS=1 \
		"$PYTHON" benchmark_debate_vectors.py \
		--manifest "$HOME/wd-native-debates-$wiki.json" \
		--lexical "$HOME/wd-native-search-lexical-$wiki.json" \
		--output "$HOME/wd-native-debate-vectors-$wiki.json" || break
done
```

The test process loads a second copy of the model. The script refuses to
start below 3 GiB Linux MemAvailable and checks for low memory before each
batch. This is a conservative host-level guard, not a guarantee of available
memory within hosting/container quotas. Do not run during heavy production
load. Batch size is at most 8, with a 150 ms default pause after each batch.
If the memory check fails, stop and investigate rather than disabling it.
No report or export can overwrite an existing file.

Send only the two lexical reports, two debate-vector result reports, and
terminal summaries for analysis. The debate corpus manifests need not be
uploaded. Search time is matrix retrieval only; query encoding and HTTP
are not included. Candidate scores are not probabilities of relevance.
Next: independent graded relevance, expanded held-out corpus, query encoding
comparison for arguments and a hybrid ranker. Diagnose the HTTP/CLI gap
separately before making claims about browser performance.
