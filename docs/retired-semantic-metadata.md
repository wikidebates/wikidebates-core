# Retired revision and user metadata

## Production result (2026-11-30)

The FR and EN wikis use SMW 7.4.1 with
`$smwgPageSpecialProperties = []` and SemanticExtraSpecialProperties
unloaded. The DE, ES, IT and PT wikis do not load SMW or SESP; the
five checked tables (`smw_object_ids`, `smw_di_wikipage` and
the three retired fixed tables) are absent there.

The one-time CLI migration introduced in Core #225
(`e5de2cfb27c04782cb6bf5be8e961ba4c70f36b6`) temporarily registered
the old storage definitions and used the native SMW updater to
refresh affected existing non-redirect pages. It did not enable the
retired annotators or edit page revisions.

| Property | FR before | FR after | EN before | EN after |
| --- | ---: | ---: | ---: | ---: |
| `_CDAT` | 27051 | 73 | 6624 | 4 |
| `_MDAT` | 27051 | 73 | 6624 | 4 |
| `_LEDT` | 27051 | 73 | 6624 | 4 |
| `___CUSER` | 27823 | 173 | 7030 | 336 |
| `___USERREG` | 478 | 3 | 5 | 2 |
| `___USERGROUP` | 42 | 0 | 11 | 2 |
| Total | 109496 | 395 | 26918 | 352 |

The final unfiltered inventories report zero ordinary current
subjects on both wikis. In total 135667 of 136414 values were removed
(99.45%, net change). The EN pilot and all EN batches completed.
FR's final strict invariant check reported four additional marked
rows (one subject) compared with its initial inventory, despite
zero remaining ordinary subjects. The post-run residual audit
identified one `:smw-delete` subject with four annotations, matching
the discrepancy in size; its prior identity is not proven.

| Residual reason | FR rows | EN rows |
| --- | ---: | ---: |
| Missing page | 64 | 344 |
| Redirect, local unmarked ID | 261 | 0 |
| Redirect, `:smw-redi` ID | 55 | 8 |
| `:smw-delete` ID | 4 | 0 |
| Missing SMW subject ID | 11 | 0 |
| Total | 395 | 352 |

The 747 residual values are intentionally left in place rather than
risk a broader deletion of semantic identities or live references
for a negligible performance benefit. This is not a zero-residual
migration. Do not truncate tables, delete entity IDs, or manually
edit serialized hashes/count maps. SMW's outdated-entity disposer
has a wider scope than the retired properties. Revisit these rows
only if a future supported migration or SMW retirement requires it.

## Post-migration integrity reference

The read-only production audit of `smw_di_wikipage` excluded the
retired property IDs, counted every remaining row and checked that
both subject and object IDs resolve in `smw_object_ids`.
The digest uses ascending numeric property, subject and object IDs
and hashes one line per row, formatted as `p_id:s_id:o_id\n`.

| Wiki | Rows | Missing subject IDs | Missing object IDs |
| --- | ---: | ---: | ---: |
| FR | 80354 | 0 | 0 |
| EN | 19912 | 0 | 0 |

- FR SHA-256: `512302b5fbf5695ae29f7bbd81d49798bb6eb539398ee01ced22d18610d4e4f3`
- EN SHA-256: `2ca63367d10a42f2a29ad3b601564da2335bf3185856ca480efb9a5c05a6dc0f`

This is a post-migration reference, not a pre/post equivalence proof,
nor a complete audit of every SMW table or the semantic correctness
of each annotation. FR also contains 2868 `_ERRC` and 2866 `_ERRP`
rows; the underlying semantic errors are a separate audit topic.
The number of rows does not establish a count of distinct errors.

## Maintenance lifecycle

The temporary command and its helper have been retired along with
their migration-only fixture. Their implementation and historical
tests remain in Git history at the commit above. The permanent
FR/EN native recent-debate integration tests still verify disabled
automatic revision annotations, absence of the SESP extension,
and functional portal results. No persistent configuration change
or further production database write is required by this retirement.
