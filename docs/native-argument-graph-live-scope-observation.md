# Paired scope observation during actual repair (#403)

When the existing explicitly enabled observation schema is ready, the
ordinary verified repair planner supplies its actual dirty batch and
reference result to a private observer in one MariaDB repeatable-read
transaction. The normal planner remains authoritative for selecting
repair candidates. There is no second full scan, parser run, full index
audit, publication, or change in ordinary repair decisions.

If the completed index generation is current, compare the exact source
and reason sets, not just counts. Partial/stale generations or non-targeted
plans are skipped. Lookup budget refusals do not change ordinary repair
or build synchronization. A proven differing scope or invalid index row
suppresses optional index synchronization for the rest of the pass.
Ordinary verified repairs still commit; the real epoch advance naturally
leaves the old index stale. No automatic reset or adoption occurs.
Unexpected database errors remain errors, not an ordinary proof refusal.

Private existing observation receipts add planner_matching/different/
unavailable/skipped counts, last status/reason, aggregate scan/index
microseconds and examined states/edges/index rows for paired candidate
results only. index_write_attempts and index_write_us measure the actual
optional transaction-bound synchronization, including bounded refusals,
not the full ordinary repair. No title, identity, token or reason set is
exported. Zero comparisons on an idle pass is not parity evidence.

The observation requires the existing reviewed CLI installation and does
not enable a new mode, schema, cron, reader, cache or index authority.
Tests use real isolated MariaDB trigger-captured editorial edits, live
partial builds, complete matching generations, row-budget refusals,
same-epoch missing reasons and stale generations. Before selecting the
index as a planner, require full independent audit and production parity
evidence; aggregate timings alone are not coverage or reader proof.
