# Native search study — phase 7: hybrid argument selection

General search uses the existing argument-title E5 index without changing
the duplicate detector, its threshold, its endpoint, its index schema, or
its manifest. Autocomplete remains lexical. There is a separate disabled
configuration flag:

    $wgWikidebatesNativeSearchSemanticArgumentsEnabled = false;

The grouped full-search panel must also be enabled for web requests.
With only argument enrichment active, the existing `search` socket action
is used (20 candidates); with only debate enrichment active, the existing
`debate-search` action is used (10 per representation). When both groups
are eligible the new `native-search` action encodes the query once, then
retrieves up to 20 argument candidates and 10 per debate representation.
It has the same absolute deadline, inference lock and busy behavior.
A missing debate snapshot returns null for the debate results, not a
failure of argument retrieval. An older daemon may reject the combined
action; there is no retry or extra inference, and lexical results survive.
No second model or new vector index is introduced.

All argument candidates are checked against the current public page ID,
canonical title, literal argument type and both anonymous and caller
permissions. The existing argument snapshot is title-only, so unlike
debates it does not carry an indexed revision ID. A body edit that leaves
the title unchanged does not invalidate its title vector. Stale titles,
wrong IDs, redirects, and nonpublic revisions are rejected. Raw ranks and
scores stay internal.

## Experimental ranking policy

Exact title and complete query-word matches take precedence. Native
content hits remain eligible; relaxed-only hits need title evidence or
semantic corroboration. A score of at least 0.86 and original semantic
rank <= 10 can corroborate an existing lexical candidate or title-word
match. A candidate with no lexical support or title evidence needs a score
of at least 0.89 FR / 0.88 EN, rank <= 3, and two significant query words.
At most two such unsupported semantic additions are returned per list.
These provisional floors were selected conservatively with reference to
the four known negative-control scores. They are not calibrated relevance
probabilities. The policy may reject genuine reformulations and can still
admit topical but irrelevant pages.

Reciprocal rank weights are native 1.0, relaxed 0.25, semantic 0.75
(constant 10). Current literal direct pro/con relations to at most three
already selected debates with strong title evidence can add a bounded
0.02 score bonus, once per argument. The existing AutoParentLink literal
relation parser is reused, without SMW lookups or recursive traversal.
Parent membership cannot make an otherwise inadmissible candidate
eligible. No argument is retrieved solely because it belongs to a debate.
The maximum parsed debate size is 256 KiB and each relation list is
limited to 1000 targets; nonliteral relations or oversized data are
skipped. No redirect resolution, indirect ancestors, parent-based
expansion or argument-body vector indexing in this phase.

## Read-only comparison before deployment

The private-checkout benchmark now accepts:

- `--mode completion`: grouped lexical completion.
- `--mode search`: grouped lexical full search.
- `--mode argument-hybrid --socket ...`: hybrid arguments only, works
  with the existing production duplicate daemon without a restart.
- `--mode hybrid --socket ...`: hybrid debates only.
- `--mode combined --socket ...`: both groups, requires the new daemon.

Use the same prior lexical input, new private output paths and compare
both languages. The report records separate semantic statuses for debates
and arguments, counts, negative controls and elapsed times. CLI searches
are sequential and the results are exploratory; not browser latency or an
independent relevance benchmark. No flag needs enabling for CLI tests.
Do not start a second model or restart the active daemon solely to test
combined mode. First test argument-hybrid against the existing socket.
For combined mode, use a separately validated service rollout.

The next relevance evaluation must include unseen queries, genuine
reformulations, single terms, absent topics, and opposite viewpoints.
Compare parent-context ablations and monitor contention with AddArgument
before enabling this feature. All new flags remain off until coordinated
deployment and real MediaWiki/browser validation.
