# Native search study — phase 8: argument evidence audit

The 64-query FR/EN live CLI comparison from phase 7 (argument hybrid vs
grouped lexical) returned 40 newly displayed argument occurrences and 25
removed occurrences, across 24 changed ordered lists (16 FR / 8 EN).
Five previously empty lists became nonempty; none became empty.
All debate lists remained identical. These are coverage and rank changes,
not independent relevance judgments.

A qualitative review of the titles shows genuine reformulation recovery
(e.g. robots and jobs in FR, civilizations without religion in EN), but
also broad or poorly related native hits ahead of relevant arguments,
weak school-related paraphrases and many unchanged typo/prefix queries.
The aggregate reports do not establish which admission rule or parent
bonus caused each change. Do not tune the score floors on these counts.

## Private diagnostic

Run BenchmarkGroupedCompletion.php with the existing lexical input,
`--mode argument-hybrid --socket /absolute/path --argument-audit` and a
new private output file. No deployment, daemon restart or config change
is needed. The observer is only supplied by the maintenance command.
The regular web result shape and ranking policy remain unchanged.

Each supported query records the verified native and relaxed argument
pools, the lexical ranking from those same pools, and the argument
semantic status. On successful semantic enrichment it also records
verified semantic candidates with original ranks and scores, the raw
candidate count (not unverified titles or IDs), current direct parent
evidence and the hybrid ranking with the parent bonus removed.
No extra search, page read or inference is needed for the ablation;
the same verified pool is re-ranked. Missing or busy responses do not
fabricate evidence. Reports remain private mode 0600 and are not
published by the extension. Audited times include extra in-process
ranking and should not be used as performance measurements.

The summary counts parent evidence, actual list changes and first-hit
changes, and verified/received semantic candidates. This measures effect
size, not relevance. Judge the pooled results blind to their source,
include no-target cases and both sides of debates, and assess candidate
retrieval separately from ranking. Only then consider alternative
thresholds, typo retrieval and stronger native-hit gating, plus a
separate held-out bilingual sample. Do not index argument bodies or
expand parent relations until the evidence justifies the extra work.
