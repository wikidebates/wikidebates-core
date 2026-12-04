# Phase 29B/C — focus the supplementary debate selection

Phase 29A was deployed at Core 48cd7b7fe3db. HTTP autocomplete returned
three arguments for eutha, euth and eutah; eucha still returned five.
Phase 29B passed 24 healthy captures and reference replays. All 660
received debate semantic occurrences verified. The weak results for
euthanasie and basic income are native content hits absent from all
three top-ten semantic lists. Raising the semantic floors, caps or
consensus requirements does not address these native hits.

Phase 29C reused the 160 healthy phase-24 prefix captures, with exact
reference replay. No new inference was needed. The proposed final
filter activated on 16 queries and changed nine, removing 15 of 201
displayed debate occurrences (FR 11, EN 4). No first result, nonempty
list, or remaining item order changed. The 24 overlapping witnesses
changed four lists and removed five occurrences (including both
original anomalies). The historical semantic captures had 4,680
verified debate occurrences, the witnesses 660. These are exploratory
reused queries, not independent relevance validation.

Apply only to the V2 supplementary full-search panel; keep normal
MediaWiki results intact. For a supported short query, require that
the first selected debate is a native hit and the rank-one verified
metadata candidate at the existing language floor. Retain the first
debate, all non-native selections, every candidate appearing in any
of the three semantic lists (even below the floors), and direct
title or strict prefix evidence. Preserve order and do not refill.
Require successful complete lexical retrieval, a successful debate
semantic response, all three nonempty representations, and every
received semantic occurrence verified. The last two conditions are
conservative safeguards; the evaluated successful captures had all
30 occurrences verified. No change to retrieval, relaxation, prefix
rescue, native or argument ranking, autocomplete, or E5. No extra
query, page read or socket call. The reference CLI policy remains
unchanged unless explicitly opting into the final filter.

Tradeoff: some omitted debates are thematically related, in particular
anonymat internet / lanceurs d'alerte and nationalisme / Zemmour.
The latter has an argument about nationalism in a publicly accessible
older revision. Title-only judgments are not definitive. A focused
supplementary selection is deliberately narrower than native search,
not a replacement for it. No guarantee of exhaustive coverage or
relevance; evaluate live results and revert this filter if warranted.
The semantic association between euthanasia and capital punishment
is intentionally not addressed by this rule.

Test the actual PHP 8.4 path, unchanged retrieval and fallback behavior,
and public HTTP witnesses after coordinated deployment. Do not infer
HTTP overhead from warmed CLI measurements.
