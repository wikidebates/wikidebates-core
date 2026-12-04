# Native search study — phase 11: V2 selected for integration

## Fresh-query evaluation

The unchanged phase-10 fixture ran 40 queries per language in three
paired, rotated modes (240 searches). All completed normally. For each
hybrid mode there were 78 successful semantic calls and two intentional
skips. All debate lists matched across modes. All eight synthetic
negative controls were empty in every mode.

| Metric | FR lexical | FR V1 | FR V2 | EN lexical | EN V1 | EN V2 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Nonempty argument lists | 19 | 28 | 33 | 17 | 23 | 28 |
| Displayed argument occurrences | 88 | 113 | 143 | 74 | 92 | 122 |
| Median ms | 49.402 | 90.367 | 92.716 | 47.299 | 75.493 | 86.537 |
| p95 ms | 134.198 | 176.018 | 179.769 | 118.653 | 143.544 | 167.162 |

V2 vs V1: 46 changed ordered lists, 97 added and 37 removed argument
occurrences, ten empty lists recovered, no list lost. Median paired
V2 minus V1 latency is 5.218 ms FR and 5.6605 ms EN. CLI measurements
are not HTTP latency. The three systems do not test debate semantic
enrichment or the combined daemon action.

The assistant reviewed the 316 source-independent pooled query/title
pairs. Relevance is to the recorded intent, not agreement with a
claim or its truth. This is a subjective title-only review, not an
independent fully blinded judgment; 37 pairs remain indeterminate.
No page bodies were examined.

| Title-based metric (72 nonnegative queries) | Lexical | V1 | V2 |
| --- | ---: | ---: | ---: |
| Occurrences rated >=2 | 106 | 130 | 193 |
| Queries with at least one rated >=2 | 28 | 38 | 49 |
| First result rated >=2 | 24 | 29 | 41 |
| P@5 lower bound | 0.2944 | 0.3611 | 0.5361 |
| P@5 upper bound | 0.3889 | 0.4583 | 0.6222 |
| Pooled nDCG@5 | 0.3593 | 0.6111 | 0.9289 |

P@5 uses five slots per query, regardless of returned list length,
treating unknown judgments as nonrelevant for the lower bound and
relevant for the upper bound. These are bounds under the title review,
not population confidence intervals. nDCG uses exponential gains,
the union of displayed results for its ideal and the same 48 fully
judged queries with positive ideal for all modes. Thirteen queries
with unknown judgments and eleven fully judged zero-ideal queries
are excluded from nDCG. This is not corpus recall or a user-traffic
study. Individual titles and uploaded private reports are not committed.

The largest coverage improvements vs V1 are spelling (two to nine
nonempty lists out of twelve) and prefixes (three to six out of twelve).
Questions and paraphrases still have relevance gaps, notably animal
experimentation, poll influence, and survival after death. Names
often require page bodies to judge. V2 can still promote weak lexical
hits, miss concepts and return similar titles. The evaluation supports
selecting V2, not an unconditional production release.

## Web integration switch

The optional grouped first-page Special:Search selection can now opt
into the exact evaluated V2 algorithm without further tuning:

    $wgWikidebatesNativeSearchResultsEnabled = true;
    $wgWikidebatesNativeSearchSemanticArgumentsEnabled = true;
    $wgWikidebatesNativeSearchArgumentRankingV2Enabled = true;

These are an example for a future controlled pilot, not instructions
to change the live server now. All three default to false. The V2 flag
is independent of the semantic availability; V2 can still rescue
verified prefix/typo matches when E5 is disabled or busy. Turn only
the V2 flag off to return to V1. Turn the results flag off to remove
the panel entirely. Native results, autocomplete, advanced search
and duplicate detection remain unchanged by the V2 flag. Debate
semantic enrichment remains a separate option.

No ranking weights, floors, index formats or protocols change in this
phase. The feature branch must be reconciled with current main and
its CI rerun before a coordinated deployment. The exact combined
daemon path, full browser experience, contention with duplicate
detection and end-to-end HTTP performance remain release gates.
Do not start large-scale argument-body embedding work just to improve
coverage before evaluating the complete integrated search.
