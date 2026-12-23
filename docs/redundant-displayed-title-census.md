# Redundant relation display-title census (FR / EN)

Continuation of Core #317, Farm #417 and Wikidéb’IA #343; tracked in #479.
The audit is **read-only**, has no apply option, and uses the existing native
revision-bound maintenance reader. It scans main-namespace nonredirect pages
in ascending page ID order, not a backlink shortlist.

Use the installed MediaWiki 1.43 maintenance entry point for the selected wiki,
with the exact wiki ID. The default reader is anonymous; an optional registered
reader may be supplied. The audit never assumes that a public page is editable.

```sh
php maintenance/run.php extensions/Wikidebates/maintenance/AuditRedundantDisplayedTitles.php --wiki frwikidebates --expected-wiki frwikidebates --summary-only --after 0 --limit 100
```

Use the equivalent EN wiki ID. Do not copy the command into a different
installation or bypass the site's normal maintenance authorization.
`--summary-only` emits one aggregate JSON object, without page names, hashes or
individual target records. Omit it for an operator's per-page review.
Continue from the returned `after` cursor until `end_reached`. A full last
batch requires one more call. The results are an observation across multiple
revisions, not a sealed snapshot or authorization to write.

The candidate is limited to the four literal relation models in their
respective direct relation fields. The target must be an existing direct
public canonical Argument and the displayed title must exactly equal the
literal target. Redirects, missing or hidden targets, self-links, spelling
variants, custom labels, unknown fields, duplicates and ambiguous syntax
are not removed. Only the displayed-title parameter is omitted in the
candidate; every other source byte is preserved. No top-level name/title
metadata is normalized.

The summary reports candidate removals, eligible pages, unavailable pages,
root classification and ambiguous field/relation and unverified-equality
counts. "Outside" is outside this literal parent-template scope; "unparsed"
is not proof of no eligible labels. Review unresolved cases before making
an exhaustive coverage claim. The audit never saves any page or schedules
a purge. A separate native CAS writer, FR/EN integration validation,
fresh health gates, and reconciliation of active Wikidéb’IA imports are
required before production migration.
