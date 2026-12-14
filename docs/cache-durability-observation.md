# Cache durability observation (#398)

The existing read-only `prepareParallelCaches --reviewed-graph --regime-observation` adds two aggregate fields to each sampled group. No cache fill, new authority, deletion, TTL change, or new acceptance rule is introduced.

- `admitted_durability`: mutually exclusive classes, for actually admitted snapshots only, per canonical variant.
- `durable_joint`: paired page counts `all-durable` and its subset `all-durable-source-elapsed`.

Strict-only, legacy-seal, V3-no-separation and unclassified files do not count as durable for this metric. Global approved V3 with an authenticated separated deadline is independent-pending or independent-elapsed. Reading derived from retained HTML uses the signed historical source deadline in its descriptor; derived-after-source means the fragment was created AFTER that original HTML source expired, distinct from a fragment already present when its source expired (derived-elapsed). A derived file cannot extend the usable HTML file deadline. The observation counts a snapshot admitted by the unchanged native validator, not a visitor HTTP HIT or a continuous retention interval. No fabricated time, MAC, source, or modified file is used. Sampled counts are not a census.

Before mass reconstruction, obtain real post-source-expiry evidence in each language/variant, measure the rate of new unsealed/strict-only publications, and correct the producer when it cannot supply complete public source provenance. Do not use joint admitted coverage as durable coverage. Do not infer completion from a small positive sample. The existing scheduler's policy is unchanged by this diagnostic-only change; a future gate must use reviewed durability evidence rather than treating these fields as a deployment grant. The existing MCP adapter currently exports ordinary coverage only; its reviewed schema must be extended before this aggregate becomes available through that connector.

Obsolete refused V1/V2 files can be replaced via native rendering. Never detach a seal to bypass admission, rewrite a valid V3, extend a previous deadline, or purge ParserCache to manufacture a successful result.
