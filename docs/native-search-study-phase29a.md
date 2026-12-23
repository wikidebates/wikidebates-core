# Phase 29A — conservative autocomplete literal evidence

Production phase 26 reproduced the missing full-search panel on both
skins, languages and URL routes. The default profile included SMW
property and concept namespaces (102 and 108), unlike the implicit
selection. Explicitly configuring both to false in the local
`$wgNamespacesToBeSearchedDefault` prevented SMW's additive defaults.
Phase 27 passed six HTTP checks; phase 28 passed all 33 functional
HTTP/API checks. Keep the existing implicit-profile guard, service
configuration, duplicate detector and hybrid full-search ranking.

Phase 29A replayed a frozen 80-query corpus and eight additional
prefixes on the deployed Core candidate cc0f325c272be6bff9484e53e2db4c06c8e3fe98.
All 88 completed (45 FR, 43 EN). Of 60 eligible queries, 26 had at
least three strict argument matches. Only two selections changed:
eutha removed an unrelated eucharistic argument; euth removed an
unrelated electoral-fraud argument reached via a fuzzy alias. In
both cases the three euthanasia arguments remained in native order.
The other 86 lists were unchanged, including tested misspellings.

Offline replay confirmed that restricting the rule to the existing
selected five arguments produces exactly the same 88 lists as the
experimental overfetch-pool rule. Prefer this narrower variant:
no extra Cirrus request, page reads, or candidate expansion.
Reuse the existing accent-insensitive contiguous-token/final-prefix
matcher; accept canonical titles and verified redirect sources.
Count distinct canonical IDs, keep native order, and filter only
simple one-to-three-word queries when at least three selected
arguments match. Preserve partial responses and small limits.
No change to the debate catalogue, full-search panel, E5, skins,
or duplicate detection.

Limitations: the corpus is reused and does not prove general relevance.
For example, eucha has only one strict match and still contains
approximate suggestions. Retain the threshold of three rather than
overfit the two witnesses. Production HTTP/API and browser checks,
including the two witnesses, remain necessary after deployment.
Full-search debate relevance and controlled HTTP overhead remain
separate experiments.
