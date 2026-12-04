# Native search study — phase 9: experimental argument ranking V2

The uploaded FR/EN phase-8 audit contains 64 cases, 60 successful
semantic calls, 1200 verified candidate occurrences and four negative
controls. An offline Python reproduction of V1 matched all 64 ordered
result lists exactly. The parent bonus changed four lists, including
education FR (2 to 3 sex-education results) and education EN (3 to 5).
Its effect is mixed; V2 omits it.

Several strong candidates were already retrieved but were not displayed:
FR societies without religion (0.9275, rank 2), death penalty (0.8947,
rank 1), EN automation and unemployment (0.8440, rank 2). The EN negative
control reached 0.8550; lowering a global standalone score threshold
would be unsafe.

## Historical replay

On the same audit pools, the exploratory variants were:

| Policy | Nonempty FR / EN | Results FR / EN | Nonempty negative controls |
| --- | --- | --- | --- |
| V1 | 25 / 19 | 117 / 79 | 0 / 4 |
| A: higher semantic weight, evidence before weak native, no parent bonus | 25 / 19 | 117 / 79 | 0 / 4 |
| B: A plus conditional EN floor 0.84, corroboration through rank 15 and standalone through rank 5 | 25 / 20 | 119 / 82 | 0 / 4 |
| C: B plus strict title evidence and native completion | 28 / 27 | 134 / 108 | 0 / 4 |
| D: C plus cap of two weak native hits | 28 / 27 | 131 / 96 | 0 / 4 |

C recovers eleven previously empty lists. D removes useful potential
content matches (e.g. basic income). These are not relevance metrics
and the 64 queries are a reused exploratory set. Old native completion
results are historical, not contemporaneous with the audit. No uploaded
reports or per-query corpus data are committed.

V2 ports C: exact title and contiguous full phrase retain priority;
other title evidence and corroborated or strong semantic results are
ranked ahead of unsupported native hits. Native content hits remain
eligible. RRF weights are native 0.55, relaxed 0.25, semantic 1.1 and
completion 0.65, constant 10, with 0.015 for strong title evidence.
The standalone floors remain FR 0.89 / EN 0.88, with at most two
uncorroborated additions. A lower EN floor of 0.84 applies only with
lexical corroboration. A completion candidate must independently match
a title: all significant words, one bounded completed-word typo,
or a contiguous final-word prefix. No short single-word expansion or
advanced syntax. The live completion call is restricted to up to three
alphabetic tokens, no question, a minimum of four letters for single
terms, and 15 candidates. Current public argument type and permissions
are checked via the same per-request record cache. Redirects are
not admitted by the new source. Original argument and debate rankings,
native autocomplete, and duplicate suggestions remain the defaults.

## Reproduce the offline comparison

From the repository checkout (PHP 8.4 with intl and mbstring):

    php maintenance/ReplayArgumentRanking.php AUDIT.json LEXICAL-FR.json LEXICAL-EN.json

The replay fails on a baseline mismatch. It prints aggregate counts and
does not contact the wiki or daemon. It uses old completion rows only
for successful semantic cases to match the historical experiment.
The live experimental path can additionally use strict completion on
a busy/unavailable socket, and has a stricter query gate; live coverage
and latency may therefore differ.

## Live experimental CLI only

BenchmarkGroupedCompletion.php accepts the additional switch
`--argument-ranking-v2` in modes search, argument-hybrid or combined.
It cannot be mixed with the V1 parent audit switch. It makes at most one
additional native completion call; no extra inference or vector storage.
It leaves ordinary web requests untouched and introduces no config flag.
No restart or deployment is needed for argument-hybrid mode. Compare
against V1 on a new independently annotated bilingual query set before
wiring V2 into Special:Search. Keep native body matches available.
The old 32-case benchmark remains a regression check, not a release gate
for relevance. Parent diversity and body embeddings require separate
experiments.
