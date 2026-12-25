# Persistent parent navigation (B, with bounded C if needed)

Status: draft; no deployment/activation authorized. Follow wikidebates-core #552 and
wikidebates-mediawiki-farm #945. No production schema, cache policy, feature flag or job changes
in this initial shadow experiment. Existing graph/index remain the source of truth.

## Problem and evidence

The SQL capture deliberately journals changes to page state, including changes
not affecting typed edges. Repair epochs and time-limited reviewed control rows
currently participate in global read and cache admission. A dirty token can
therefore block unrelated pages before repair; a body-only change can advance
the epoch even when the edge hash is identical. The scoped reviewed reader
reduces the blast radius but is time-limited and explicitly non-cacheable.
This creates a plausible page-load cost (not a measured production causal
attribution). An expired review/runtime fingerprint is not evidence that stored
edges changed. Conversely a missing capture or damaged index is not simply expiry.

Reuse GraphSqlCapture, GraphChangeJournal, GraphStore's equivalent projection
checks, ArgumentGraphDependencyIndex, GraphDependencySeal, the real indexed
ArgumentGraphNavigationImpact (old/new closure, aliases, incoming directional
witness), GraphScopedNavigationProof, GraphRepairBatch, GraphRenderCache,
the quarantine recovery and independent audit. Do not fork edge extraction or
reintroduce periodic full graph rebuilds. Preserve the existing native graph
and migration provenance, including the already-committed redundant-title
migration; no replay. Review/retire Farm #945's temporary continuity mechanism
only after replacement is independently validated.

## Simplification decision: local incoming adjacency, not descendant generations

Second design review (after the first shadow experiment). Keep one graph, one
existing reverse SQL index (`wage_child_parent`) and the existing dependency
index (names/redirects/templates). Do **not** make the shadow's propagated
per-subject generations a second production index. A leaf modification can
otherwise produce writes proportional to the number of descendants. Use stable
versions of *individual nodes' incoming typed adjacency and navigation identity*
instead; preferably one preserved field on the existing graph page state if
ownership and deletion semantics permit it, not a second closure store.

* Extract the old/new semantic projection of the changed source only, then
  compute the symmetric difference of (parent ID, child ID, relation type).
  For an equivalent text edit, no incoming version changes. Updating source
  observation metadata is still necessary when the revision changes.
  The existing storage hash is not this semantic hash: GraphStore::edgeFromRow
  includes raw titles, target revision, resolution trace, etc. Preserve
  independent exact-storage evidence; a changed evidence hash must not itself
  be treated as a changed relation. Where target identity/kind/redirect/public
  status is proved unchanged, avoid reparsing dependent parent sources just
  because the target revision changed. Genuine transclusion changes still
  use the existing dependency index.
* For each actually added/removed/retyped direct relation, update its old/new
  child adjacency version once in the same journal/edge transaction. Update
  a node's own navigation identity version when its title, kind or inclusion
  changes. No descendant fan-out, stored transitive closure, or periodic
  relation rewrite; preserve versions across metadata refreshes and avoid
  ABA on delete/restore (monotonic sequence or unique durable token).
* A rendered parent's navigation cache already knows **all** reached nodes
  (GraphParentNavigation's walk nodes, not just displayed paths). Record each
  reached node's local version including the subject, even for an empty
  result. A normal cache hit compares this set via a bounded indexed lookup
  and current visibility checks. If equal, adjacency reachable from the
  subject is unchanged: the first differing edge on any old or new upward
  path must start at a child already reached in the old graph. For a cache
  miss, use the existing indexed upward traversal; only recompute the
  requested panel/result. Caches whose possible dependency changed are
  refreshed lazily; if a redundant alternate path leaves visible output
  identical, no further downstream writes. Keep article body validity separate
  from graph-panel validity, and RecentDebatePortal eligibility separate.
* Exact pending coverage is the hard precondition, not a reason to add complex
  proof work to every GET. Prefer the normal save path's already available
  projection: prepare outside long database locks, bind actual committed
  revision, dependencies and old/new sets, commit exact impact capture with
  the page mutation where supported. No parser under SQL trigger/lock. Use
  existing journal for paths where exact semantic projection isn't available
  at the commit boundary (imports, moves, exceptions). Unknown new incoming
  edges cannot be excluded from a clean-looking reverse cache merely using
  the old index. The unresolved token must block reuse unless exact independent
  pending impact excludes that cache's reached nodes; bounded C only then
  if necessary, never on every GET. If unknown scope cannot be bounded,
  explicitly withhold potentially affected navigation; never promise universal
  continuity at the expense of correctness. This is a separate transaction
  and concurrency validation gate, not implemented by the local version model.
* Keep review/health and current permissions separate from data versions.
  A valid cache version cannot bypass visibility, SQL integrity or deployment
  authorization. No graph TTL alone should cause relation recomputation.
  Reuse security checks and benchmark their actual cost before changing them.

The abstract graph check in `tests/argumentGraphLocalVersions.py` enumerates
all 4-node loop-free and 3-node arbitrary directed graphs under a single edge
addition/removal and all pairs of 3-node arbitrary directed graphs with
simultaneous differences. Local runs: 210,432 single-edge comparisons and
786,432 simultaneous-difference comparisons, zero disagreements. It verifies
exact reachable adjacency equivalence, not the actual SQL or renderer. It is
not an implementation, a concurrency proof or a performance measurement.
The prior FR/EN shadow generation CI passed, but it does not demonstrate
that descendant propagation is the best production design.

## Target invariants

* Separate semantic graph validity from deployment/runtime authorization,
  data availability, and viewer authorization. A code release with identical
  semantic contract must not rewrite the graph or invalidate every page.
  A genuinely different extraction/resolution/visibility semantic contract
  requires explicit compatibility review and bounded migration, or quarantine.
* A persistent local incoming adjacency/navigation identity version changes
  only for a changed direct relation or node navigation identity; cache
  dependencies capture ancestors. Not because a timer or unrelated page
  revision changed. Empty certified results differ from unavailable data.
* A source mutation and dirty-token capture are atomic. Before any cache or
  reader accepts a prior generation it must exclude all unresolved impacts,
  including newly added incoming links absent from the old reverse index.
  Old and new projections must be checked, not just old reverse dependencies.
* Writer updates edges, dependency state, changed local versions and exact
  token acknowledgement in one durable boundary; a crashed/chunked campaign
  retains pending scope until the last commit. An unrecognized writer,
  capture gap, ownership mismatch or corruption cannot bless a generation.
* Keep current primary page identities and viewer/revision visibility checks.
  Never let a certificate or cached text expose hidden parents; reject stale
  304s and legacy files. Positive _and_ empty results need equivalent admission.
* No full audit, whole-graph hash, synchronous repair, repeated polling,
  or graph-sized operation on a normal page GET. Stable local versions
  should permit stable cache entries. If proof is unavailable, the page body
  still loads; navigation explicitly unavailable for affected subjects only
  except genuine global integrity ambiguity. Never display obsolete edges.
* A bounded C fallback may compute a current subject proof from exact dirty
  sources and indexed dependencies; cap wall time, source count, graph nodes,
  SQL work and concurrency. No request-triggered writes, no shared cache
  authority from an incomplete proof, no stale result when budget expires.
  Measure first complete parent display as well as article latency.

## Implementation stages and acceptance gates

0. Establish paired measurements. Pin current deployed Core/Farm/MW/PHP and
   actual historical deployed SMW version/configuration and content. Use a
   disposable lab with matched database/page corpus, graph semantics, hardware,
   cache configuration and user workload. Existing SMW 7.4.1 full-stack lab
   intentionally checks a difference in parent sets; not a valid A/B as-is.
   Reuse HTTP lab, browser performance probe and browser baseline.
   Capture server TTFB, end-to-end response, browser LCP/DOM/parent visible,
   CPU, RSS, DB count/time and lock waits, cache hit ratio, save-to-complete
   navigation, unavailable/incorrect counts. Separate refresh/maintenance
   duration from GET, conditional, API and actual post-save first GET.
   Stratify FR/EN, Vector/Minerva, anonymous/registered, cold/warm parser and
   HTML caches and worker healthy/stopped; randomize paired trials, retain
   samples and p50/p95 distributions with uncertainty, compare equivalent
   complete content. Test realistic graph sizes and concurrent edits.
   No performance claim until the matched historical/native/candidate results
   exist. Require no credible slow-down against SMW for complete page loads
   (or an explicitly approved quantified budget), and no native regression.
   CI timing alone is not a production benchmark.

1. Shadow generations (this draft). A disposable table with a baseline anchor
   and sparse overrides measures genuine impact without copying edges.
   Reuse the guarded single-chunk writer and exact publication; advance only
   changed subject rows, never write every subject on ordinary edits. Verify
   body-only stability, relation removal locality, refusal when dirty, wrong
   contract and untracked writer. This table is diagnostic only; not authority.
   The HTTP lab emits per-request samples without adding HTTP requests.
   Run the actual owned FR/EN MariaDB/HTTP tests in CI; failures block progress.
   Next add rollback, insertion, cycles, aliases and independent full oracle
   parity; then compare this reference against the simpler local-version witness.
   Do not promote the shadow table; use it as an independent comparison for
   impacted closure, and measure direct-only write amplification.

2. Persistent writer and semantic contract. Introduce owned schema and mutation
   seal with independent installation/rollback checks, atomic capture and
   local adjacency/identity versions; default off. No descendant generation
   propagation. Separate semantic compatibility manifest from
   deployment fingerprint (still an authorization gate). Capture exact old/new local pending impact with exact token coverage where
   feasible in the save transaction; unknown local impact needs
   bounded C or explicit pending, unknown global integrity quarantines. Handle
   multi-chunk campaigns, retries, restarts, retokening and race windows without
   exposing partial coverage. Include new targets and old/new alias/ACL scope.
   Establish initial anchor only by independent audit; no TTL renewal as data
   mutation. Verify every writer, including exceptional recovery, import,
   rollback, deletion and rename. Independent oracle and fault injection
   required before any read use.

3. Reader & cache: build opt-in shadow comparison at current primary identity,
   then batched local-version witness admission with pending exclusion and current
   authorization. ParserCache + HTML file cache + HTTP validators + API must
   obey the same contract; avoid epoch-wide invalidation, no stale empty or
   positive results. Keep parent navigation separate from unnecessary article
   reparsing where possible; use current native parser/render semantics.
   Bounded C only for unresolved localized proofs, with explicit latency
   budgets and fairness. Compare decisions against existing reader and
   independent audit; do not make B authority until all safety tests pass.
   Measure query counts and p50/p95 against phase 0, including first view.

4. Migration/validation, no deploy. Dry run on a representative isolated
   copy; no capture gap, no broad purges, no prod SMW installation. Test
   shadow-to-authority toggle and rollback without loss of journal or source
   data. Review Farm #945 contract transitions and #552 incident matrix
   alongside candidate. Require signed-off FR/EN correctness, availability,
   security, recovery and performance evidence. Only then present actual
   change list, results and explicit activation/rollback proposal to owner.
   Do not merge or deploy before approval.

## Mandatory regression matrix

| Scenario | Expected behavior |
| --- | --- |
| Body edit, equivalent displayed-title removal, non-argument edit, touched-only | No incoming topology change; unrelated and equivalent local versions stable; no duplicate revisions |
| Add/remove/retarget typed edge; formerly empty child; transitive ancestors/cycles | Old/new direct adjacency updated; affected closure lazily refreshed only on demand; first complete view correct, unrelated stays available |
| Redirect, rename, namespace change, delete/restore, merge/import | Current titles/identities and closure; no stale parent or false empty |
| Private/restricted viewer, revision deleted/suppressed, policy change | No exposure through parser, file, conditional, API or fallback; separately validated security |
| Concurrent edit, retokening, multi-chunk crash/restart, worker unavailable | No partial or obsolete authority; local pending only if exact other scope proved |
| PHP/security patch, compatible deployment, lease/cron failure | No graph rewrite solely for code/clock; review remains independent; valid subject data retained |
| True semantic change, unknown capture gap, missing trigger, foreign mutation, table replacement | No silent acceptance; quarantine only when integrity ambiguity global; independent recovery |
| Warm/cold anonymous and registered desktop/mobile, first post-save GET and API | Complete correct parent set; stable cache reuse where authorized; no manual refresh |
| Historical SMW vs current native vs B/C, representative cardinalities and contention | Comparable complete content and measured latency, resource costs and availability; owner approves before deploy |

This initial draft is only stage 1 instrumentation/experiment, not a finished
production solution or a validation result.
