# Retired revision and user metadata (one-time operation)

Live audit on FR/EN found 136414 residual values after
smwgPageSpecialProperties was set to [] and SESP unloaded.
_CDAT/_MDAT/_LEDT still occupy old fixed tables; the three SESP
properties use shared SQLStore tables. Normal updates no longer know
the old fixed tables. Never truncate shared tables, delete entity IDs
or edit serialized table hashes/count maps manually.

The maintenance command defaults to an inventory. It re-registers
only the exact old storage definitions for the duration of a CLI
apply process, without loading SESP or enabling automatic annotations,
then runs SMW's native forced update on affected existing pages.
This reparses those pages (no new revisions), not the entire store.
The FR selection may be large. Take a consistent backup and stop
concurrent edits and semantic update workers before applying.
It is intentionally limited to SMW 7.4.1, exact known table layouts,
and disabled annotation configuration. A batch that leaves retired
values for any of its selected pages stops with a nonzero exit.
Missing/marked/foreign semantic subjects are counted but not deleted
by this initial migration. Their cleanup is a separate operation.

    php maintenance/run.php Wikidebates:CleanRetiredSemanticMetadata --wiki=en
    php maintenance/run.php Wikidebates:CleanRetiredSemanticMetadata --wiki=en --apply --limit=25

Review result and resume_after, then repeat with --after=CURSOR or
restart from zero. Do not run batches in parallel. The script does not
drop tables, rebuild all data or change persistent configuration.
