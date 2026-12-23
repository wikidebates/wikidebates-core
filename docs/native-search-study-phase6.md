# Native search study — phase 6: PHP hybrid debate selection

The optional grouped first-page Special:Search selection can now query the
existing semantic service once for the three debate rankings. It shares the
duplicate client's bounded Unix transport, with a separate action and response
validator. The original search action, response contract and duplicate thresholds
remain unchanged. A missing, busy, old or invalid service response leaves
the lexical selection intact; a service failure is not a lexical failure.

All candidate identities are checked across the three lists, then checked
against the current public revision, canonical title, page ID, debate type,
anonymous and caller permissions. Rejected candidates do not promote other
semantic source ranks. At most 30 candidate occurrences are verified, with
per-request reuse of identity checks. Scores and revision IDs stay internal.

The hybrid ranker ports the exploratory phase-3 Python policy (native 1,
relaxed 0.25, each qualifying semantic source 0.75, reciprocal ranks with
constant 10). The FR floors are 0.85/0.82/0.82 and EN 0.83/0.81/0.81.
Exact and contiguous title evidence and full significant-word coverage
(including one bounded completed-word typo) take precedence. A new candidate
without title evidence must be supported by passage-metadata and at least one
title representation in the top five, with at least one top-two rank. A native
content match remains in the pool. The three representations are related, not
independent evidence. These thresholds are experimental, not probabilities.
No forced number of results. With no verified semantic candidates or a disabled
service, the previous lexical ranker is used. Known exact debate titles, short
single terms, numeric-only queries and advanced syntax bypass the new call.

There is a third independent opt-in setting:
`$wgWikidebatesNativeSearchSemanticDebatesEnabled = false;`
It requires the grouped full-search panel to be enabled and uses the existing
socket and timeout settings. No semantic calls during autocomplete. Arguments
in full search remain lexical for this phase.

## CLI validation without changing wiki settings

The private-checkout benchmark now accepts `--mode hybrid --socket /absolute/path`.
First run `--mode search` and compare against `--mode hybrid`, using identical
input reports and distinct output files. The hybrid mode needs a service with
the debate action enabled and a current debate snapshot, as documented in
semantic-search/DEBATES.md. Do not restart or modify the live daemon solely for
this benchmark without separate deployment validation. The benchmark reports
semantic_statuses (disabled/skipped/ok/busy/timeout/unavailable/invalid) and
the overall search latency. An ok transport response does not itself imply
relevance or that every candidate survived the revision checks.
The benchmark is sequential rather than paired/alternated; cache and process
effects must be considered when comparing latencies.

Local PHP 8.4.24 standalone regression tests used the existing temporary ICU
shim for missing intl and mbstring, not real MediaWiki or live CirrusSearch.
The PHP socket transport is additionally covered by the Python test suite
against a fake Unix server. Real PHP/MediaWiki, a shared live model under load,
and independent bilingual relevance judgments remain required before activation.
