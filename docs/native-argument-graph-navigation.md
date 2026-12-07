# Native argument graph navigation

This document complements [the graph foundation](native-argument-graph.md).


### Optional native navigation renderer boundary (separate draft)

`GraphParentNavigation::observe` converts the existing indexed reverse
CTE into the four direct parent lists and the selected breadcrumb chains
and debates. It retains the current near-root/deep-root selection rule,
deduplicates relation occurrences within each role, and uses canonical
DB-key titles rather than custom relation labels. Its result is always
a candidate, never authoritative, including when a synthetic fence
matches or all six lists are empty.

`NativeParentNavigationContext` is an optional renderer capability.
One complete result can populate the existing per-render ParentRelations
cache, retaining the current banners, orphan handling, long-chain
category, bottom navigation, SEO and remaining semantic writes. Null
falls back to the existing SMW path. No production MediaWikiContext
implements the capability yet. A production provider must independently
establish freshness, permissions, cache invalidation and a real
checkpoint; it cannot unwrap an experimental candidate into a successful
read. The displayed-title projection and map reader are unchanged.

This separate branch deliberately changes renderer/runtime source bytes.
Do not run the periodic worker from it against the earlier private
migration binding. Continue using the maintenance-only #308 revision
until a reviewed runtime transition is available. Deterministic path ties
and complete native parent lists can differ from legacy SMW's ordering
and 200-result cap; actual bilingual parity and intentional differences
must be assessed before enabling the provider.


### Current checkpoint-bound navigation observation

The optional current reader obtains the MW 1.43 primary autocommit
connection pool, never the parser's existing RR transaction. It rejects
any transaction or transaction-round flag on that handle. The existing
reverse CTE is tied to a single repair epoch and expected contract.
In bounded indexed batches it verifies all reached node identities
against current page/revision rows, expiry, format and anonymous read
permission. A changed subject title or revision, missing or hidden
ancestor, unavailable graph or incomplete result rejects the entire
observation. A final same-epoch fence check vetoes edits and repairs
committed during the multi-statement observation.

The result remains explicitly non-authoritative. The actual web
provider, complete capture/permission/runtime contract, global minimum
expiry, controlled first publication and cache contract are still
required. Do not expose this candidate as a renderer result just because
the matching test fence and current-node checks succeeded.
