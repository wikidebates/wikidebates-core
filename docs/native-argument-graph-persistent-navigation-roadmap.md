# Persistent parent navigation (B, with bounded C if needed)

Status: draft; no deployment/activation authorized. Follow wikidebates-core #552 and
wikidebates-mediawiki-farm #945. No production schema, cache policy, feature flag or job changes
have been deployed. The touch-aware capture is tested only in disposable
installations; its rollout is not authorized. Existing graph/index remain the source of truth. The discontinued
shadow table experiment is retained in history (ab68b9e3), not in the active diff.

## Governing relation-only contract (implementation revision)

The graph is the typed child-page relations of the canonical parent wikitext,
not the article's other fields, its rendered HTML, or its deployment settings.
A body-only edit must leave the relation graph and its live certification
usable; a page's own body and child list must render immediately following
its save, without waiting for any graph worker or intermediate publication.

Implemented in this series:
- `GraphEditorialMutation` no longer gates an ordinary existing argument's
  own saved article in current semantic mode. The normal renderer can withhold
  an unproved incoming panel without withholding the local article. Related
  child continuations and specialized move/create flows retain their existing
  correctness rules. Real registered Vector/Minerva tests observe the updated
  body/child list before any scope/repair and compare the old outgoing rows
  and epoch before/after both GETs.
- `GraphLiteralEvidence::relationSource` extracts the canonical root's two
  relation fields using the existing source boundaries and native list decoder.
  `GraphCandidate` independently checks the actual relation model definitions,
  parses only that input in its private graph producer, compares the literal
  witness and parser output, and records only those relation dependencies.
  Editorial template complexity, revision magic words, citation/keyword fields,
  and child display labels are not graph dependencies. No changes to the full
  article renderer or the public map contract. Unknown relation expressions
  or ambiguous root shapes retain the conservative native path.
- The existing native `RevisionFromEditComplete` hook (after page_latest
  update, inside MW's page transaction) classifies an exact neutral revision
  from the previously verified graph source and current relation evidence.
  It does not repair the graph or take the global control lock. Reuse the
  existing capture token; bind the otherwise unused non-control checkpoint
  fields to that token, actual revision, reviewed graph state and contract.
  The semantic fence and existing complete reverse witness accept the neutral
  observation; a later capture replaces the token and invalidates only that
  proof. The usual metadata reconciliation remains separate and can consume
  the token; no new graph, tables, triggers, dependencies on LocalSettings or
  deployment change is introduced by this classification.
- The existing complete verified editorial rebind keeps the relationship
  generation/checkpoint unchanged. The writer rechecks the exact stored
  topology under its original locks: only observation fields and direct
  target revision metadata may differ, no inserts/deletes or changed
  relation/dependency keys. The existing dependency-index seal is checked
  and refreshed without rewriting its unchanged rows or generation. Any
  failed check cancels the observation transaction; ordinary repair remains
  conservative. The private worker reuses the same complete neutral rebind
  for the existing 100-source batch budget, rather than publishing a series
  of changed graph epochs when a neutral argument has more than ten parents.
  The web request retains its ten-source budget. No additional generation,
  table, SQL trigger or config.
- The HTTP fixture uses a separate primary observation in PageSaveComplete
  (before deferred metadata reconciliation) to assert that the committed
  article revision is new, the graph observation is still old, its token is
  pending only for metadata, the graph's certification is live, and the actual
  incoming navigation is available. Additional test replaces a classified
  token to prove that it cannot hide later edits. After each neutral web
  save and its deferred continuation the tests additionally assert the
  exact pre-save graph generation is unchanged (including PageForms), and
  exercise two consecutive actual edits to an argument with over ten parents,
  including both skins before the worker and the final private worker pass.

Scope and validation boundary: a pending metadata token is not a changed
relation. Existing repair metadata, review/integrity safeguards and activation
remain; none grants deployment authority. A genuinely unknown input, unusual
non-native source, direct SQL mutation/import, unmatched dependency, or
unobserved relation change cannot be classified as neutral by assertion.
Ordinary source-body continuity does not certify uncertain incoming navigation
(e.g. a cycle or concurrent relation change). The source-only high-fanout,
presentation-only touch/model and ordinary native save cases now have explicit independent FR/EN checks below.
This does not validate the production capture migration or arbitrary dynamic
sources. No merge or deployment.

### Source-only neutral observation

The neutral source's verified native capture now admits a source-only plan
using the existing sealed planner boundary, with zero reverse dependency
lookup. Neither the outgoing edges of the saved page nor any parent rows are
rewritten. Historical terminal revisions are observation metadata: compare
the existing typed relations, retain redirect hop identities, and independently
check the current terminal ID, title and kind against the current literal
graph state and the actual public revision. The original exact stored edge
digest is still verified; no schema or capture trigger changes. The test
requires no pending repair, byte-identical incoming edges and parent states
through two real saves and an idle worker pass, and a fresh independent audit
of those parent rows. Real localized citation/section/keyword changes also
have separate tests. The source-only writer reuses the already locked dependency seal unchanged
when no watched dependency row changed (rather than demanding a fabricated
mutation). Ordinary positive reviewed semantic maintenance automatically
uses the existing relation-only path, without requiring a new configuration
or CLI flag. Explicit installation, release handoff and quarantine recovery
retain their verified setup checks. An isolated CLI test checks that an
unrelated settings change alone preserves the generation and certification,
then repairs an actual edit using the original review. These cases passed
the exact disposable FR and EN HTTP tests and all 20 pull-request workflows
on 2dced294. An actual ordinary edit of an existing presentation model with zero consumers in the already verified dependency index is now
classified using the existing exact capture token and graph generation.
The ordinary post-save continuation or existing worker consumes that token
without graph/index writes, and a later genuine relation change cancels the
absence proof. No SQL capture or schema change for this path. A pure main-space cache timestamp write now has a distinct
exact capture token; only a current literal graph source can consume it
as a neutral source observation. The tested writer does not visit or write
parents, and the same generation remains valid. The old exact capture is
still accepted with its previous digest (conservative touch handling);
new installations use the touch-aware trigger. For existing installations use the explicit reviewed CLI mode
`upgrade-touch-capture` under the same campaign lock and completed state.
It preserves the exact reviewed SQL mode, charset and connection collation
in the upgrade session, refuses a changed definer, database collation, trigger
order or unrecognized digest, uses atomic MariaDB CREATE OR REPLACE, and
checks actual metadata afterwards. The predecessor digest is derived from
actual current metadata with only the exact old trigger body substituted.
Ordinary reviewed maintenance can retain that exact original state and
review, never accept an arbitrary changed capture. No state/cursor rewrite,
graph reconstruction, new table or LocalSettings change. The isolated FR/EN
CLI fixture exercises the real upgrade and idempotent retry, compares edge
bytes, graph epoch and live fence, then exercises existing recovery gates.
No production operation until all validation and release gates succeed.

A documentation or compatible forwarding-field edit of a real relation
model is also neutral when both actual definitions implement the verified
literal relation contract and every indexed consumer uses that contract.
Reuse the same model token, exact sealed index observation and current model
definition check; look for a counterexample via the existing two reverse keys,
not a parent list. Keep the historical model revision/fingerprint in the
stored parent rows, just like terminal revision metadata, and independently
verify the current compatible model at audit time. Unknown/dynamic consumers
and actual relation definition changes remain conservative. The dedicated FR and EN HTTP checks passed on dc7b90d4: actual
model documentation save, live unchanged graph generation, unchanged edge
rows and parent dependency observations, and independent private parse of
all twelve affected parents. The earlier failed audit was a stale process-local
title observation in the long-running test after an external HTTP edit;
clearing those fixture caches allowed the strict audit to succeed without
relaxation. All earlier presentation, cache-touch, high-fanout, immediate
PageForms and genuine serializer-change checks passed again.

The broad root-model change correctly blocked stale certification in an
earlier test, but its restoration failed in the long-running fixture; the
historical model source also uses different whitespace. Re-run the actual
shared root model edit and restoration using the same two independent HTTP
saves, current process-local title observation and ordinary existing worker.
No alternate recovery path, configuration edit or new production code.
The exact final workflow results are reported on #552 and #557. Do not equate
these results with release approval; no deployment or activation authorized.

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

Second and final reuse review (after the first shadow experiment). Keep one graph, one
existing reverse SQL index (`wage_child_parent`) and the existing dependency
index (names/redirects/templates). Do **not** make the shadow's propagated
per-subject generations a second production index. A leaf modification can
otherwise produce writes proportional to the number of descendants. Use stable
versions of *individual nodes' incoming typed adjacency and navigation identity*
instead **only if benchmarks show the existing exact reverse witness is too
expensive**. First reuse #407's batch indexed reverse digest, with semantic
content separated from exact current public identity and integrity checks.
That first candidate needs no extra version column or table. If local versions
are justified by measurement, use one preserved field on existing graph page
state if ownership/deletion semantics permit it, never a second closure store.

* Extract the old/new semantic projection of the changed source only, then
  compute the symmetric difference of (parent ID, child ID, relation type).
  For an equivalent text edit, incoming navigation semantics do not change.
  This is specifically the parent-navigation equivalence; do not throw away
  order, multiplicity, raw labels or exact dependency evidence needed by other
  consumers (ArgumentMap, edit/recovery, audits). Updating source
  observation metadata is still necessary when the revision changes.
  The existing storage hash is not this semantic hash: GraphStore::edgeFromRow
  includes raw titles, target revision, resolution trace, etc. Preserve
  independent exact-storage evidence; a changed evidence hash must not itself
  be treated as a changed relation. Where target identity/kind/redirect/public
  status is proved unchanged, avoid reparsing dependent parent sources just
  because the target revision changed. Genuine transclusion changes still
  use the existing dependency index.
* Update only actually added/removed/retyped direct relation records in the
  journal/edge transaction. If a local version optimization is justified, update
  each old/new child's adjacency version once and a node's navigation identity
  version when title, kind or inclusion changes. No descendant fan-out, stored transitive closure, or periodic
  relation rewrite; preserve versions across metadata refreshes and avoid
  ABA on delete/restore (monotonic sequence or unique durable token).
* A rendered parent's navigation cache already knows **all** reached nodes
  (GraphParentNavigation's walk nodes, not just displayed paths). Use the existing complete reverse witness, including the subject even for
  an empty result, for a bounded indexed adjacency check only when its proof
  requires revalidation. Reuse an already validated clean snapshot fast path
  when safe. If measured costs justify local versions, record and compare the
  reached node versions instead. Current visibility and exact pending impact
  still gate all reuse. If equal, adjacency reachable from the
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

## Reuse audit (main 491907f8)

Verified historical PR status and actual files on main, not just titles.
No cherry-pick or reopening of closed experiments. Reuse one production path.

| Work | Existing implementation/test to reuse |
| --- | --- |
| #308/#334/#345 native graph and parent renderer | `GraphStore`, `RelationRows`, `GraphTraversal` (indexed recursive upward CTE), `GraphParentNavigation`, existing renderer. No new graph, no new renderer. |
| #407/#346/#399 cross-generation cache proof and lease renewal | `GraphReverseCacheWitness::digest`, `GraphRenderCache::record/admits`, `tests/argumentGraphTargetedReplay.php`, `FragmentStore`. #407 already tests new first parent, previously empty results, independent edits and permission veto, with no schema changes. Start here. Existing v3 digest includes revision, touched and fingerprint and depends on a clean live global fence; do NOT substitute semantic equality for current access/integrity or silently reinterpret old bytes. New proof format only where needed. |
| #459/#460/#461/#467 dependency planner, independent oracle and mutation seal | `ArgumentGraphDependencyIndex`, `ArgumentGraphDependencySeal`, `GraphRepairBatch`, `ArgumentGraphNavigationImpact`, `ArgumentGraphScopedEvidence`, existing exhaustive PHP `tests/argumentGraphNavigationImpact.php` and actual `argumentGraphImpactReference.php`. #449 closed without merge; its reference/index/publication work was extracted and integrated. Do not recover obsolete experimental classes or create another oracle. The small distinct model test in this draft checks lazy reverse witness equivalence, not the conservative impact planner. |
| #545/#468/#484 exact incoming change scope, first view, repair chunks | `ArgumentGraphNavigationImpact::directionalImpact/equivalentTopology`, `GraphScopedNavigationProof`, `GraphLiteralEvidence::project/agrees`, `GraphScopedEvidence`, `GraphEditorialMutation`, `GraphMoveViewGate`, existing bilingual `argumentGraphScopedReviewed.php` and HTTP tests. Directional comparison already uses typed (role, child) difference; extract/reuse it, do not write another parser/planner. Literal evidence is independently restricted, not an unrestricted parser replacement. Current proof is short-lived and scoped HTML uncacheable; adapt lifetime/read admission, not a parallel scope. |
| #343/#402 native targeted invalidation | `ArgumentRelationRefresh::invalidateParentNavigation/afterRename`; reuse existing no-touch path to avoid dirty/repair loops; do not restore SMW descendant jobs (#250). |
| #469/#497/#505 and Farm #945/#577/#597 | existing retained-index integrity/recovery and reviewed compatibility, coordinated release gates; no new daemon or reauthorization by a graph stamp. |
| #394/#396 browser and real HTTP API benchmark | `maintenance/probePagePerformance.cjs`, `docs/browser-performance-baseline.md`, `tests/argumentGraphHttpLab.php::benchmarkReadingApi/readApi` and invocation in `argumentGraphRecentDebates.php` already on main even though #396 itself closed without merge. Includes alternating FR/EN skins, cold/warm, wall/CPU/peak/bytes, byte equality. Extend existing lab for parent navigation and page GETs; no new harness. Farm #1044 is archived exact test-only integration, not deployable. |
| #81/#56 historical SMW cache policy | `docs/anonymous-page-snapshot-policy.md`: historical anonymous snapshots intentionally did not refresh after remote SMW changes. Important benchmark confounder: compare equally current correct parent data and complete page loads; show both historical policy and matched freshness, do not revive stale navigation to match speed. |

Only missing pieces: semantic equality separate from evidence hash, exact old/new
pending classification on commit/worker, reuse of the existing reverse cache
proof across valid local changes, and measurement/validation. Optional local
versions are an optimization to prove necessary, not a requirement. Keep
same-generation fast path; on a validated changed snapshot, evaluate safe
proof renewal in the existing cache store rather than repeatedly running
digest on every GET. Never refresh a stamp without independent current
identity/visibility, complete adjacency and exact pending checks.

## Target invariants

* Separate semantic graph validity from deployment/runtime authorization,
  data availability, and viewer authorization. A code release with identical
  semantic contract must not rewrite the graph or invalidate every page.
  A genuinely different extraction/resolution/visibility semantic contract
  requires explicit compatibility review and bounded migration, or quarantine.
* The stored semantic relations change only for changed direct relation or
  node navigation identity; cache dependencies capture ancestors. A timer or
  unrelated page revision does not change relation data. Optional local versions
  follow the same rule if the schema-free candidate is too slow. Empty certified results differ from unavailable data.
* A source mutation and dirty-token capture are atomic. Before any cache or
  reader accepts a prior generation it must exclude all unresolved impacts,
  including newly added incoming links absent from the old reverse index.
  Old and new projections must be checked, not just old reverse dependencies.
* Writer updates edges, dependency state, optional local versions and exact
  token acknowledgement in one durable boundary; a crashed/chunked campaign
  retains pending scope until the last commit. An unrecognized writer,
  capture gap, ownership mismatch or corruption cannot bless a generation.
* Keep current primary page identities and viewer/revision visibility checks.
  Never let a certificate or cached text expose hidden parents; reject stale
  304s and legacy files. Positive _and_ empty results need equivalent admission.
* No full audit, whole-graph hash, synchronous repair, repeated polling,
  or graph-sized operation on a normal page GET. Unchanged semantic witnesses should permit stable cache entries. If proof is unavailable, the page body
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

1. Reuse-first baseline. Initial disposable propagated-generation shadow
   (ab68b9e3, CI 51839999604/51839999606) proved locality with the guarded
   single-chunk writer; removed from active diff because the production
   design no longer writes descendants. Keep prior commit/proofs, not a
   second test table. Existing #459 conservative oracle, #407 replay test,
   #545 scope fixture and the distinct small abstract reverse model suffice
   as starting references. The only initial instrumentation extension is
   per-request timing in the existing HTTP lab. Run benchmarkReadingApi,
   targeted replay and actual FR/EN scoped and browser suites before changing
   schema; collect digest cost versus current exact-epoch fast path.

2. Writer and pending semantic contract, initially no added graph schema.
   Extend existing verified writer/planner: exact semantic difference versus
   full evidence, avoid rewriting unchanged adjacency, bind exact tokens
   and old/new scope in the existing transaction/publication mechanism.
   Distinguish derived data validity from runtime approval. Prefer exact
   normal-save projection when it can be bound atomically to the committed
   revision and current dependencies; unknown scope retains journal gates.
   Handle multi-chunk campaigns, retries, restarts, retokening and race windows
   without partial coverage. Include new targets and old/new alias/ACL scope.
   Never assume a scope descriptor proves absent new incoming edges. If the
   existing publication cannot represent needed durable pending facts,
   justify the minimum storage change separately, preserve the mutation seal
   and verify all writer paths. No periodic data rebuild because of TTL.
   Reuse existing independent oracle and fault injection.

3. Existing reader/cache path: adapt #407 complete reverse witness to compare
   semantic adjacency with independently checked current public identity
   and exact pending coverage. Reuse indexed SQL, existing cache stores and
   all transport/permission boundaries. Do not generate full navigation or
   run maintenance on cache hit. Measure against existing implementation.
   Only if matched results show unacceptable adjacency-check costs, consider
   one durable local adjacency/identity version reused by the same reader,
   no descendant propagation. New schema only with proved benefit, migration,
   ownership/security and exact transactional tests. ParserCache + HTML +
   validators + API obey same contract; no stale empty or positive results.
   Keep article body rendering separate where it is already possible without
   a new transport. Bounded C only for unresolved localized proofs, with
   explicit latency budgets. Do not make B authority until all safety tests
   pass. Compare query counts and p50/p95 versus phase 0, including first view.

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

This draft is the reuse-first design, independent abstract model and HTTP
instrumentation. The previous shadow experiment is historical, not a finished
production solution or a validation result. No production code is activated.


## Candidate implementation (25 December 2026)

- `GraphStore::replace` now applies an exact primary-key edge delta; the full raw
  target, redirect trace, order, target revision and resolution evidence remain
  authoritative. Existing repair transaction and mutation seal still govern writes.
- Opt-in `WikidebatesNativeGraphSemanticCacheReuse` (default false) extends the
  existing v3 complete reverse proof with a v4 semantic digest. Same-generation
  admission retains the existing no-adjacency-query fast path; across epochs it
  compares the complete incoming graph and verifies each current identity and
  the original public revisions. During a dirty epoch, only an existing exact,
  live sealed directional scope outside every witnessed incoming impact can be
  used. No new proof is minted by an incomplete/dirty parse. Unknown scope,
  visibility refusal, true adjacency change, or expired/inconsistent authority
  continue to fail closed. No descendant writes or new tables.
- Historical retained-file replay is **not** combined with v4 (its different
  semantics need a separate Farm contract decision). The existing strict HTML
  and ParserCache admission calls are reused; the fixture flag affects only its
  disposable process. The change does not yet separate all data lifetimes from
  observation leases or make pending proof preparation synchronous at save.
- The MariaDB scoped test measures correct same-epoch, scoped, new-epoch and
  actual parser-render paths. The optional existing Farm HTTP lab tests cold/warm
  published HTML and checks that an unchanged parent's edit does not re-render
  Vector/Minerva; the actual edited relation must reject the old bytes. Samples
  are emitted only as fixture observations; they are not production benchmarks.

### SMW release gate — still open

Use the historical isolated workflow/source pinned at
`181879a12887dd8b5993b216d9b28a115d48551a` (see native-ci-after-smw.md),
not a reinstallation on a wiki. Its SMW 7.3.1 storage audit and the existing 7.4.1
coexistence fixture are references only: first establish the exact last deployed
SMW configuration and equivalent relations/page corpus. Reuse
`maintenance/probePagePerformance.cjs` and the existing HTTP lab for identical
cold/warm runs on disposable installations. Record incorrect/missing relation
results separately and never count them as fast successful requests. The
current candidate must pass the mandatory matrix above and a matched real-page
SMW/native/candidate benchmark before any activation or merge recommendation.

### Validated disposable results at f39aa294 / 13437bb2 (25 December 2026)

- Real Farm HTTP FR/EN, Vector and Minerva, run 51847055496: unchanged during
  exact pending scope 17.5–21.4 ms median; newer clean epoch 9.7–15.3 ms.
  The actual removed relation rejected old HTML (89–125 ms median). Two
  expensive scope predicate checks were consolidated into one final
  primary statement, without removal of live permission or identity guards.
- Same-runner parser comparator, run 51847336005, archived Core
  181879a1, real SMW 7.4.1 on pinned public Farm MW 1.43.15, PHP 8.4,
  disposable MariaDB 11.8. Both paths show the same expected parent.
  Median of 9: FR native 8.63 ms vs SMW 15.32; EN native 9.92 ms vs SMW 14.79.
  Pending receipt revalidation FR/EN 4.87/4.84 ms. Not a real-site/page
  performance sign-off; the dataset is a synthetic relation pair.
- The expanded matched full-response test reuses the guarded HTTP server,
  disabling full HTML replay in both modes. Keep these separate from
  native full HTML replay measurements; no equivalence to historical
  production full-file/SMW configuration, or browser LCP, is asserted.
- Explicit diagnostic validator pin review: v4 remains opt-in, exact complete
  incoming adjacency, all current public identities and old public revision,
  current viewer and anonymous permissions, and same-statement scope/epoch fence.
  New digest and existing scope validator exact bytes are pinned alongside
  GraphRenderCache; no weakening of the immutable-file guard or permission
  to deploy. The broader regression and release gates remain active.

Unresolved: immediate independent pending evidence on ordinary save, data
lifetime versus the short observation lease, production-contract continuity,
and representative real-content/concurrency/full browser comparison. Until
these are resolved, the candidate cannot be activated or merged.

### Compact direct impact (26 December 2026)

The previously reviewed directional publication was still preparing both the
conservative descendant closure and the narrower directional closure. This can
exhaust a graph-sized budget even for an equivalent body edit. For the opt-in v4
reader, a complete reviewed positive batch that fits the existing atomic
10-source writer chunk now publishes direct changed children plus exact changed
source identities; no descendant scan. Every existing upward traversal and
complete reverse cache witness checks ALL reached nodes. The first changed edge
on any old/new upward path must start at a child reached by the old walk.

A distinct `directional.local=true` payload is accepted only with v4 enabled;
the old format and its conservative continuation remain unchanged. The compact
publication cannot be consumed by the single-subject diagnostic or converted
into a partial continuation; any attempt to repair it in smaller chunks
refuses before write. Larger/unsupported, unsealed, or disabled batches use
the existing conservative path. This adds no schema, renderer or new cache.

FR/EN native and historical full HTTP campaign at 6c3f55d3:
[51847598793](https://github.com/wikidebates/wikidebates-core/actions/runs/51847598793).
Nine actual full responses per skin with full HTML cache disabled:
FR Vector 51.42 ms vs SMW 78.10, Minerva 53.19 vs 61.70;
EN Vector 41.53 vs 64.69, Minerva 42.42 vs 48.29.
Same synthetic navigation and server, not a representative production corpus,
cold/warm parity or browser LCP guarantee. All 20 workflow runs succeeded
after rerunning the one PageForms registry-rate-limit failure. The new compact
producer tests and complete validation remain required. No deployment.


### Separate expired observations and pending maintenance (26 December)

The existing clean-epoch identical renewal path refused even an exact fresh
projection whenever the old checkpoint or row had expired. Maintenance then
created synthetic dirty entries and used the repair writer, potentially
invalidating unrelated navigation and caches solely because time passed.
For the existing opt-in semantic mode, a private, independently reviewed
renewal may now run with an exact owned expired checkpoint or a canonical
absent checkpoint. Under the same epoch and empty journal locks it compares
every stored state field except expiry, every ordered edge and independent
input/literal/template evidence. Only expiry is updated. With no live
checkpoint, terminal state checks may be deferred exactly as in the existing
verified repair batches, and the normal final checkpoint assessment must check
all terminals and deadlines before allowing reads. No new reader authority,
checkpoint, graph generation, or synthetic journal entries arise from renewal.
Foreign/inconsistent control or a pending token still refuses this path.

An ordinary bounded local batch still pending at a routine checkpoint cycle
no longer destroys a live same-contract baseline if the existing opt-in scoped
producer/reader is enabled. It cannot extend the deadline, clear any token or
publish a new checkpoint. The global reader remains closed; only an existing
independently verified exact publication can admit unaffected navigation.
Global, oversized, non-main, failed maintenance and handoff cases keep the
existing revocation behavior. This does not yet create a scoped proof at save.

Disposable FR/EN scoped tests exercise actual expired linked source/target,
independently renewed separately, maintenance without synthetic tokens, final
checkpoint publication, and a pending cycle preserving its exact proof. Full
CI and matched SMW checks must pass. No activation or deployment.


### Fairer matched HTTP campaign

The previous comparator used the correct same parent fixture but the native
HTTP process and application caches were already warm. The next measurement
reuses the existing loopback lab and historical Core, with a fresh PHP
process and previously unused application cache prefix/directory per mode,
case and skin. Each series records its first response separately followed
by nine ordinary responses. The complete HTML file cache stays disabled;
correct current navigation and normal response headers are mandatory for
every measured request. The database and OS caches are not reset, so the
first sample is a fresh application request, not a fully cold database or a
production browser metric. The second fixture is the existing three-edge
native lifecycle chain, reconstructed identically in historical SMW: verify
both direct parent and transitive debate in the response. Still synthetic;
a representative corpus and concurrency/load/browse comparison remain open.

The next architecture gate remains immediate exact evidence between an
ordinary committed edit and private publication. Reuse PageSaveComplete's
existing post-commit wake, SQL capture and sealed scoped producer; do not
accept web-provided assertions of unchanged relations as authority. A
save-time proof must bind the actual committed revision, complete journal
set, indexed dependencies (including previously absent parents), reviewed
model and live permission/integrity contracts. Arbitrary wikitext can
invoke additional native/dynamic functions outside the literal relation
fields; a literal-only comparison is not sufficient. Do not silently drop
that guard or change private-writer privileges to make a test green.


First fresh-cache run 8f83d0b7 (51867511686): the simple pair produced
complete responses in both modes and languages, and native showed the
transitive debate ancestor in both languages. Historical SMW returned a
page missing that ancestor after ordinary save/queue drain; the strict
benchmark refused its timing in both languages. The archived writer has a
separate targeted SMW/descendant refresh mechanism. The comparator now
explicitly uses the archived targeted refresh in parent-first order before
measurement, without fabricated properties or relaxing the correctness
assertion. The initial incomplete historical result remains recorded.

Reuse existing CI MariaDB image fallback: the PageForms ECR primary may
hit anonymous registry rate limits. If its pull fails, try the same
standard official Docker Hub MariaDB version (11.4/11.8) already used by
other disposable graph tests. Test commands/runtime are unchanged; no
registry fallback outside these reviewed image names.


### Reuse the semantic proof at the first editorial view

The existing editorial continuation forced a fresh parser render even when
another request had already warmed the exact saved revision. Its final
check also required the root stamp's original clean graph epoch. Under the
explicit v4 opt-in, preserve ordinary ParserCache selection after the
existing clean or published-scope preflight. Revalidate the actual root
ParserOutput's v4 proof at response time using the existing semantic
admission, current public identity, and ordinary parser expiry check. An
unavailable or changed proof still refuses the continuation; legacy and
fresh uncacheable scoped rendering keep their previous paths. No new cache,
publication authority or graph writes. The HTTP fixture uses two actual
registered sessions, a genuine saved revision, and a subsequently published
parent body-only edit, requiring the original current-revision proof to be
consumed instead of a forced scoped render. This reduces redundant work and
unnecessary first-view blocking after scope publication, not the unresolved
interval before independent proof is available.
