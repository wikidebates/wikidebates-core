# Freshness boundary for navigation-impact reference (#403)

Stacked experiment after the observation delivery, not a production
publisher. Only a fresh dedicated CLI primary observation may mint the
in-process reference from the strict independent preparation. It retains
the original reviewed checkpoint/expiry, exact entire dirty identity
and token set, completed index generation, impact and the shortest
proof deadline (maximum 30 seconds from preparation start). No external
caller can supply a replacement impact or deserialize a reference.

A later fresh primary diagnostic SELECT observes an unaffected stored
subject only if the exact original seal, epoch, entire dirty set and
completed index generation still match in that same statement, and the
subject state and deadline are valid. A 101-row sentinel bounds the
dirty cardinality check. Same cardinality, same epoch, or successful
earlier preflight alone does not suffice. Existing transactions refuse.
No raw graph data or reader authority is returned.

Tests extend the actual FR/EN SQLite/MariaDB fixtures: independent versus
impacted/absent subject, preexisting transaction refusal, same-identity
replacement token with unchanged cardinality/epoch, a later actual
editorial bridge, stale generation and global quarantine. This exercises
the freshness guard, not a permission check, complete capture audit,
persisted publication, concurrent writer stress test or HTTP reader.
The next boundary must atomically publish a reviewed proof and bind
every consuming navigation statement to the published bytes and current
runtime/installation. No production table, CLI command, cron, renderer,
cache or normal repair changes.
