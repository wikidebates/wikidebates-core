# Native search study — phase 15: locked debate ranking validation

Phase 14 completed all 80 captures and selected strict-consensus as the
candidate policy, not as the production default. On the title-only
calibration judgments, this retained all 32 directly relevant results,
kept all 43 nonempty lists and their first results, and reduced off-topic
results from 16 to 12. It also lost two strongly relevant results and
had lower pooled nDCG than the current hybrid policy.

The validation fixture is frozen before new searches. It has 40 queries
per language, with six cases of each positive query kind and four
synthetic negative controls. The new queries do not overlap the previous
fixture after token normalization. Some topics overlap, especially in
the small English catalogue; this is a fresh-query test, not a held-out
page or topic split. Some plausible natural queries may have no dedicated
debate. Their titles and intent must be judged without assuming that
absence is either an error or a success.

Run BenchmarkDebateRanking.php with --validation, using the live pilot
socket and a separate detached checkout. Only lexical, reference and
strict-consensus are compared. No ranker, threshold, model, daemon,
production flag or cron changes are part of this phase.

Before inspecting the ranked reports, use the review-only files (case
ID, query, intent, stable shuffled union of candidates) to freeze title
judgments on the same 0–3 scale as phase 14. Evaluate paired differences
in relevant coverage, first-result relevance, off-topic count, direct
hits and pooled nDCG@5; report them for each language. Report empty and
all-zero pools separately and exclude them from mean nDCG, not from
coverage or precision-related counts. Also inspect every loss or changed
first result. A practical decision gate is no loss of relevant coverage
or first-result relevance, fewer off-topic results overall, and no
substantial loss of direct hits; if evidence is mixed, retain reference
rather than adjusting the policy on this validation corpus. No claim
of independent human relevance, exhaustive recall, or statistical
generalization follows from this small title-only test.
