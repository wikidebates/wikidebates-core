# Native argument graph: staging foundation

This is the first implementation increment, not a cutover. No renderer,
API, runtime hook, schema updater registration, new setting, cron entry or
maintenance entry point is introduced in this increment. Nothing calls
the writer on ordinary wiki requests. SMW remains unchanged.

## Physical contract

Two wiki-local tables follow the compact benchmark layout. Relation types:
1 pro, 2 con, 3 justification, 4 objection. Page kinds: 1 debate, 2 argument.
Position is one-based within a role. Duplicates are retained. The edge
stores the projected page target, not its displayed label; this is not
necessarily the exact literal field in the source. Literal/source audit
evidence remains a separate concern. Titles use local MediaWiki DB keys.
Missing, invalid, inaccessible, wrong-kind, unresolved and redirect
observations are not silently promoted to arguments. Direct observations
need no JSON trace; redirect chains retain their consulted identities.

The page row ties the candidate to a revision, title, touched timestamp,
public identity, projection format, expiry and template dependencies.
A present zero-edge candidate is different from absent coverage.
The staging writer serializes replacements with the source page lock
and revalidates the source/dependencies. An unchanged edge payload avoids
rewriting edges. It does not repair arbitrary existing index corruption.
No automatic reparse is attempted on cache misses.

## Required before any consumer can read this index

- Use the existing native projection on trusted current anonymous parser
  outputs; add explicit, bounded backfill and reconciliation (including
  nonargument pages, missing coverage and ambiguous projections).
- Replace conservative target classification with a jointly certified
  resolution model, including intermediate redirect identity and visibility.
  Recheck negative resolutions and target changes. This increment records
  observations; its source fence is not a target or global coverage fence.
- Handle save, move (both names and redirects), delete, restore, revision
  visibility, import/merge, template/dependency changes and recovery from
  interrupted workers. Old candidate rows after an unavailable refresh
  are not authoritative; cleanup/invalidation must be implemented.
- Establish a database-consistent coverage barrier before trusting an
  empty reverse query. Validating only returned parents misses absent new
  parents. Deferred work alone cannot guarantee this. Design the barrier
  and concurrent reads/writes before enabling any native reader; fall back
  to SMW while the graph is incomplete. Do not silently drop uncertain rows.
- Port the benchmark's deduplicated recursive CTE plus deterministic PHP
  BFS, including cycle guards, root selection and path tie comparisons.
- Preserve the existing page-owned HTML cache contract. Review descendant
  render freshness separately: existing regression tests explicitly
  prohibit reintroducing indiscriminate dependent-page semantic purges.
- Validate on MediaWiki 1.43/PHP 8.4 with MariaDB and concurrent edits.
  Audit all consumers, compare contemporaneous graphs and SMW queries,
  measure end-to-end rendering/save costs and only then plan the cutover.

This first increment ships MySQL/MariaDB and SQLite staging DDL. Other
database adapters and schema-updater integration are deliberately deferred.
No copy of the production wiki is required; CI uses synthetic fixtures.
