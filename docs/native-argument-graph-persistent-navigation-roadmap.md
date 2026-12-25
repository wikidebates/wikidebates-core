# Persistent parent navigation (B, with bounded C if needed)

Status: draft; no deployment/activation authorized. Follow wikidebates-core #552 and
wikidebates-farm #945. No production schema, cache policy, feature flag or job changes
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

## Target invariants

* Separate semantic graph validity from deployment/runtime authorization,
  data availability, and viewer authorization. A code release with identical
  semantic contract must not rewrite the graph or invalidate every page.
  A genuinely different extraction/resolution/visibility semantic contract
  requires explicit compatibility review and bounded migration, or quarantine.
* A persistent per-subject incoming-navigation generation changes only if
  the correctly visible projection could change (including ancestors, title
  identities, redirects and permissions), not because a timer or unrelated
  page revision changed. Empty certified results differ from unavailable data.
* A source mutation and dirty-token capture are atomic. Before any cache or
  reader accepts a prior generation it must exclude all unresolved impacts,
  including newly added incoming links absent from the old reverse index.
  Old and new projections must be checked, not just old reverse dependencies.
* Writer updates edges, dependency state, affected generations and exact
  token acknowledgement in one durable boundary; a crashed/chunked campaign
  retains pending scope until the last commit. An unrecognized writer,
  capture gap, ownership mismatch or corruption cannot bless a generation.
* Keep current primary page identities and viewer/revision visibility checks.
  Never let a certificate or cached text expose hidden parents; reject stale
  304s and legacy files. Positive _and_ empty results need equivalent admission.
* No full audit, whole-graph hash, synchronous repair, repeated polling,
  or graph-sized operation on a normal page GET. Stable subject generations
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
   parity; then measure write amplification and generation ledger storage.

2. Persistent writer and semantic contract. Introduce owned schema and mutation
   seal with independent installation/rollback checks, atomic capture and
   generations; default off. Separate semantic compatibility manifest from
   deployment fingerprint (still an authorization gate). Persist journal-to-
   subject pending impact with exact token coverage; unknown local impact needs
   bounded C or explicit pending, unknown global integrity quarantines. Handle
   multi-chunk campaigns, retries, restarts, retokening and race windows without
   exposing partial coverage. Include new targets and old/new alias/ACL scope.
   Establish initial anchor only by independent audit; no TTL renewal as data
   mutation. Verify every writer, including exceptional recovery, import,
   rollback, deletion and rename. Independent oracle and fault injection
   required before any read use.

3. Reader & cache: build opt-in shadow comparison at current primary identity,
   then generation-based admission with pending exclusion and current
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
| Body edit, equivalent displayed-title removal, non-argument edit, touched-only | No incoming topology change; unrelated and equivalent child generations stable; no duplicate revisions |
| Add/remove/retarget typed edge; formerly empty child; transitive ancestors/cycles | Old and new incoming closure updated; first complete view correct, unrelated stays available |
| Redirect, rename, namespace change, delete/restore, merge/import | Current titles/identities and closure; no stale parent or false empty |
| Private/restricted viewer, revision deleted/suppressed, policy change | No exposure through parser, file, conditional, API or fallback; separately validated security |
| Concurrent edit, retokening, multi-chunk crash/restart, worker unavailable | No partial or obsolete authority; local pending only if exact other scope proved |
| PHP/security patch, compatible deployment, lease/cron failure | No graph rewrite solely for code/clock; review remains independent; valid subject data retained |
| True semantic change, unknown capture gap, missing trigger, foreign mutation, table replacement | No silent acceptance; quarantine only when integrity ambiguity global; independent recovery |
| Warm/cold anonymous and registered desktop/mobile, first post-save GET and API | Complete correct parent set; stable cache reuse where authorized; no manual refresh |
| Historical SMW vs current native vs B/C, representative cardinalities and contention | Comparable complete content and measured latency, resource costs and availability; owner approves before deploy |

This initial draft is only stage 1 instrumentation/experiment, not a finished
production solution or a validation result.
