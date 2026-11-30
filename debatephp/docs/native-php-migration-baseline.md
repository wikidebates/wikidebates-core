# Native PHP validation and benchmark protocol

Production renderers are hand-maintained PHP. The corrected pre-migration
reference is `2439e0749bcdc9ab81aeb20a902f8b6845a744e4`. Historical tools,
the exact four reviewed redundant query removals, and the provenance of the
migration remain available in Git. The last complete tree with the historical
comparison driver is [Core 6df94238](https://github.com/wikidebates/wikidebates-core/tree/6df94238bdf2e5567b3f79c2ec9de1c63bd867ef).
Older optimization reports describe historical measurements and are not current
maintenance instructions. To reproduce them, use their matching historical
checkout; do not restore the old implementation in the current source.

## Current frozen contracts

```sh
php tests/run.php
python3 debatephp/tests/checkNativeCorpus.py
python3 debatephp/tests/argument_contract.py php
python3 debatephp/tests/serialized_contract.py php
python3 debatephp/tests/i18n_contract.py php
php debatephp/tools/nativeInventory.php --assert-native
```

The 129-case isolated renderer contract (105 Argument, 24 Debate) stores 13
SHA-256 blocks, with exact output and ordered preprocessing, semantic, SEO and
variable effects, including the complete ordered query traces. The reference
was captured only after the pinned independent historical comparison passed
on PHP 8.3 and 8.4, in Core #183. The fixture records that provenance.
Core #181 similarly froze 10,500 deterministic boundary cases in 105 blocks.
Neither verifier regenerates expectations. An intentional behavior change
requires a reviewed regression assertion and a separately justified reference
update; never replace a failing fixture merely to make CI pass.

The fullstack contract on MediaWiki 1.43.12 / SMW 7.4.1 validates real rendered
output, persisted semantic state, typed reads and Schema.org independently of
the synthetic renderer context. It retains the original 144 render cases.
The native ArgumentMap and cache suites also exercise real SMW. Retain the
inert historical content handler for old wiki revisions. See
[the current-slot audit](../../docs/lua-retirement-audit.md).

## Current isolated performance measurements

Use the same PHP build and machine with no competing benchmark processes.
Record raw wall-clock nanoseconds, CPU microseconds, additional peak PHP
memory (not RSS), simulated semantic read/write counts and preprocess counts.
The absolute benchmark validates the same frozen fingerprints before reporting
sums of per-case medians and median per-case dispersion.

```sh
mkdir -p /tmp/wd-native-benchmarks
for opcache in 0 1; do
	php -d opcache.enable_cli=$opcache debatephp/tests/nativeCorpus.php --warmup=3 --repeats=10 > /tmp/wd-native-benchmarks/native-opcache-$opcache.json
done
python3 debatephp/tests/summarizeNativeBenchmark.py /tmp/wd-native-benchmarks
```

For paired measurements, use a second modern native checkout:

```sh
git worktree add --detach /tmp/wd-native-base 6df94238bdf2e5567b3f79c2ec9de1c63bd867ef
python3 debatephp/tests/benchmarkNativeContexts.py --base-root=/tmp/wd-native-base --output=/tmp/wd-native-context-benchmarks
```

The current driver compares the two native revisions under two test contexts:
`native` (the frozen trace) and `native-schema` (production schema filtering
without actual parser enrichment or strip insertion). Compare each context only
with itself across revisions. The first three old context labels were identical
for modern source and are consolidated. Both OPcache settings are verified;
checkout order alternates. The comparison rejects changes to the output/effect
fingerprints and ordered read trace. No noisy timing threshold is imposed.

The synthetic provider cannot certify complete empty parent unions and does
not measure live SQL, HTTP, cache or parser latency. Production comparisons
require representative identical content/database snapshots, cold/warm
conditions, real query counts and separation of rendering from deferred writes.
Historical gains remain documented in the earlier benchmark reports, but
CI no longer fetches and executes the pre-migration source.

## Stored page CLI profile

The historical synthetic `profile_render.php --corpus ... --module ...`
interface (which rewrote old invocation syntax) is retired. Its previous
implementation remains reproducible from Git. The same driver now uses
the actual stored public revision and registered production parser hooks.

Run one title at a time in a separate process, for example:

```sh
MW_INSTALL_PATH="$PWD" php maintenance/run.php ./extensions/Wikidebates/debatephp/tests/integration/profile_render.php \
	--wiki=fr --title="Un revenu de base doit-il être instauré ?" --instrument
```

Omit `--instrument` for an uninstrumented measurement. Keep PHP and
OPcache settings identical for comparisons. The instrumented run enables
the built-in section profiler, parser limit reporting and existing
DebatePHP telemetry in that CLI process only; no LocalSettings changes
or new production logging configuration are needed. A single bounded
SELECT before the measurement verifies the actual DB profiler callback.
The report exports counts and durations of recognized SQL statement
verbs, not generalized SQL text, and collects existing native semantic
and expansion stages without page contents. Use a disposable laboratory
for repeated or costly render experiments.

The timed operation excludes revision lookup, web skin, HTTP, output-page
hooks and the normal shutdown. It does not explicitly save ParserOutput,
edit a page, purge or schedule jobs. Rendering can still populate technical
caches. Opportunistic deferred updates are guarded, and unexpected pending
updates stop the CLI script before normal maintenance shutdown. This is
not a guarantee that every extension performs no synchronous technical
writes. SQL, SMW, renderer and template timing scopes overlap; do not sum
them or equate them to production TTFB. The instrumented time includes
profiling overhead. Incremental PHP peak memory is not process RSS.

## Attribute the first semantic read before optimizing it

The 2026-11-30 dialectica observations (PHP 8.4.28 CLI, SMW 7.4.1)
on the two basic-income argument translations show that the cost follows
the first query, not the breadcrumb itself. Standalone first query plus
formatting: 194–200 ms; repetitions in the same process: 2.1–2.6 ms.
The first render-time semantic query is cheaper (roughly 79 ms) because
other request work has already occurred. These are not FPM measurements.

The existing opt-in DebatePHP profile now includes nested read phases:
`store-init`, `query-build` (parameters and query construction),
`query-store` (the SMW store and its hooks), and the previous `result`
(formatting). It also splits annotation preparation and parsing into
`write-prepare` and `write-parse`. The latter do not measure deferred
persistence. The previous inclusive `query`, `read` and `write` fields
remain; never add inclusive parents to their children. Durations include
lazy class/service initialization when it happens during the phase.

Two query candidates are exercised on the existing isolated real store:
remove the outer literal parentheses around a top-level union, and omit
the unused breadcrumb `debateName` printout. Compare ordered formatted
results, limits, pagination and empty results. This diagnostic change
does not change any production query, semantic fallback, or frozen
renderer expectation. Real-wiki equivalence and broader edge cases must
be checked before adopting the candidates.

The FR Sous-partie / EN Subsection templates supplied by the administrator
only concatenate three expanded fields. Their inclusive parser time
(about 59–62 ms for seven calls on the two example debates) cannot be
assigned to the concatenation itself; nested content expansion is
included. Do not replace these editable templates or change Page Forms
syntax based on this inclusive timing.

## Parent query cleanup

The next stored-page profile on dialectica attributed approximately 45 ms
of the first semantic read to query construction, 19 ms to the store,
9 ms to formatting and 8 ms to obtaining the store. Subsequent query
construction is around 1 ms. The two simplified query candidates passed
the existing real-store comparisons (including empty and limited results).
The renderer now uses ungrouped top-level unions and only the breadcrumb
printout it consumes. The empty-parent certificate requires a warning-free
result; it still rejects cached, truncated, nonempty, malformed and
non-equivalent descriptions. No additional fallback or configuration is
introduced. Both rendering catalog languages have explicit limit/link
options; the obsolete debate-name lookup and conditional are removed.

The immutable pre-cleanup fixture hashes are intentionally kept. The
standalone test driver projects **only** the reviewed parent-query variants
back to their frozen syntax (including the unused printout) for historical
fixture lookup and trace comparison. This code exists only in tests.
Dedicated raw FR/EN query assertions and real-store equivalence checks
verify the new syntax independently. All rendered and persisted outputs
remain subject to the existing full-stack contract. The observed first-use
cost is not attributed to parentheses or the unused field; no speedup is
claimed without a production comparison.
