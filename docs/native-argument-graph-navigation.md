# Native argument graph navigation

This document complements [the graph foundation](native-argument-graph.md).


### Optional native navigation renderer boundary (separate draft)

`GraphParentNavigation::observe` converts the existing indexed reverse
CTE into the four direct parent lists and the selected breadcrumb chains
and debates. It retains the current near-root/deep-root selection rule,
deduplicates relation occurrences within each role, and uses canonical
DB-key titles rather than custom relation labels. Its result is always
a candidate, never authoritative, including when a synthetic fence
matches or all six lists are empty.

`NativeParentNavigationContext` is an optional renderer capability.
One complete result can populate the existing per-render ParentRelations
cache, retaining the current banners, orphan handling, long-chain
category, bottom navigation, SEO and remaining semantic writes. Null
falls back to the existing SMW path. No production MediaWikiContext
implements the capability yet. A production provider must independently
establish freshness, permissions, cache invalidation and a real
checkpoint; it cannot unwrap an experimental candidate into a successful
read. The displayed-title projection and map reader are unchanged.

This separate branch deliberately changes renderer/runtime source bytes.
Do not run the periodic worker from it against the earlier private
migration binding. Continue using the maintenance-only #308 revision
until a reviewed runtime transition is available. Deterministic path ties
and complete native parent lists can differ from legacy SMW's ordering
and 200-result cap; actual bilingual parity and intentional differences
must be assessed before enabling the provider.


### Current checkpoint-bound navigation observation

The optional current reader obtains the MW 1.43 primary autocommit
connection pool, never the parser's existing RR transaction. It rejects
any transaction or transaction-round flag on that handle. The existing
reverse CTE is tied to a single repair epoch and expected contract.
In bounded indexed batches it verifies all reached node identities
against current page/revision rows, expiry, format and anonymous read
permission. A changed subject title or revision, missing or hidden
ancestor, unavailable graph or incomplete result rejects the entire
observation. A final same-epoch fence check vetoes edits and repairs
committed during the multi-statement observation.

The result remains explicitly non-authoritative. The actual web
provider, complete capture/permission/runtime contract, global minimum
expiry, controlled first publication and cache contract are still
required. Do not expose this candidate as a renderer result just because
the matching test fence and current-node checks succeeded.


### Bounded cache isolation (not production reader activation)

The checkpoint-bound reader emits a prospective cache stamp with subject
page ID, canonical DB key, revision, exact repair epoch, expected contract
and deadline bounded by both the checkpoint and every observed node's
expiry. It still returns `authoritative:false`. A separate reviewed
provider must authorize the result before recording any stamp.

`GraphNavigationCache` records this metadata in ParserOutput and caps its
expiry. An actual MW 1.43 RejectParserCacheValue hook rejects expired,
wrong-epoch, dirty, malformed or wrong-subject entries. Its query uses a
fresh primary autocommit handle and current subject visibility. No
queries are added for ordinary unmarked/non-pilot output. Turning the
pilot off also rejects any marked output. Unmarked legacy/fallback
entries for the pilot are refused rather than reused indefinitely.
No page_touched write, automatic purge or cache-wide invalidation.

The two new settings specify exact main-namespace DB keys (keep the pilot
small) and the expected reviewed contract. Both default off; neither
enables native readers. Existing IsFileCacheable gates also veto the
Vector and Minerva full HTML caches for those titles; the reading API
bypasses shared fragment and file reads and publication there. Normal
OutputPage rendering lowers CDN age to zero and disables client caching
for the pilot. The parser cache remains available with a matching stamp.

Before any actual pilot, the farm must also bypass pre-existing upstream
HTTP cache entries and the early core If-Modified-Since/304 path for the
pilot URLs. MW 1.43 checkLastModified ignores the return value of the
timestamp hook, so this is not solved by that hook or by late OutputPage
headers. Audit REST/API/transclusion paths and enforce that an authorized
provider can only render the selected current top-level subject.
Do not enable the pilot configuration or grant graph read authority yet.

A global repair epoch invalidates all *marked pilot* entries when any
capture/repair advances it. This conservative policy is suitable for a
limited experiment, not yet a full-wiki cache performance strategy.
For general rollout investigate a durable per-descendant navigation
generation covering both removed and added paths, without feeding
ordinary cache invalidations back into the capture journal.


### Owned experimental checkpoint lifecycle

The navigation draft now has an explicit, optional maintenance setting
`--experimental-checkpoint-seconds` (1–3600). It derives a distinct
experimental contract from the exact completed migration binding
(campaign, language, runtime, database, schema and capture digests).
It cannot be supplied by an arbitrary command-line hash. The default
maintenance path remains unsealed and refuses existing checkpoints.
Every opted-in pass checks the exact installation and initialized
runtime, performs ordinary verified repairs, repeats the compact
terminal/coverage/expiry audit, and publishes at the clean epoch.
A pending or failed pass must not extend the checkpoint. An explicit
zero revokes only the same owned checkpoint, preserving journal and
graph rows; ordinary repair options are refused with zero.
The exceptional cleanup path first rolls back any failed transaction,
rechecks installation ownership and metadata, then revokes. If the
installation itself changed, cleanup may refuse and must be investigated;
the old deadline is still bounded. No production reader may accept
this experimental contract. Do not schedule it on the existing real
installation before reviewing and explicitly binding the new runtime.

The MariaDB installation fixture covers first publication, idle renewal,
dirty-token veto, verified repair and republication, incomplete pass,
foreign checkpoint refusal and idempotent revocation. The bilingual
launcher checks option validation, forwarding and blocked results.
This branch incorporates current main and the foundation; the validated
maintenance-only foundation remains available for the old runtime.


### Read-only transition and SMW comparison

The bilingual launcher mode `transition` uses the existing completed
migration and owned unsealed installation, but deliberately does not
require the candidate runtime hash to match the old one. It verifies
that installation metadata is unchanged, samples up to 10 sources per
kind (1–30 configurable), and checks fresh private projection, literal
evidence and storage evidence using the existing auditor. For sampled
arguments it invokes the actual legacy renderer's parent/breadcrumb
selection methods against SMW, without rendering the article or writing
its semantic data. It compares all six ordered lists, separating
membership differences, ordering-only changes, query errors and
truncation. Timings are diagnostic (SMW may return cached results);
no page titles or raw query errors are exported. Source mutations or
repair epochs observed during the sample invalidate it. Other parser
hooks and SMW may use their normal caches during these private reads.
No state cursor, graph row, checkpoint, deployment or reader activation
is changed. A clean sample is not a proof of universal runtime
equivalence; never automatically rebind the migration on that basis.


### Early conditional HTTP response

Farm draft [#456](https://github.com/wikidebates/wikidebates-mediawiki-farm/pull/456)
implements the documented `OutputPageCheckLastModified` abort return and
respects `disableClientCache()` before a 304. The registered graph hook
uses that veto for the selected pilot titles only and sets no-cache
headers, without changing `page_touched` or inventing a future timestamp.
The extension test covers the actual registered hook; the farm test
covers `OutputPage::checkLastModified()` itself. Both changes are required
before the pilot. Upstream Cloudflare/server cache bypass remains a
separate deployment prerequisite, not something the PHP hook proves.


### Focused discrepancy evidence

The first real FR/EN transition sample (50 sources, 309 outgoing
occurrences) had zero projection discrepancies. All 20 direct parent
memberships matched; FR page IDs 11763 and 15660 had ordering-only
differences, EN 9424 had a different selected debate and chain.
Use `transition --focus-fr 11763,15660 --focus-en 9424` (both required
when focusing; no sample-per-kind). Only the selected argument sources
are initially audited. When navigation differs, bounded ID-only evidence
distinguishes public current title resolution, missing staged edges,
valid staged shortest/longer paths, and an unavailable path. It includes
the observed root distance and a fresh audit of up to 40 involved public
sources. No titles or raw SMW values are exported. This is diagnostic
evidence, not a production permission decision or proof of freshness.
The maintenance state, index and checkpoint remain unchanged.


### Real discrepancy review and first reader wiring (disabled)

The focused bilingual report from 2026-12-07 confirms:
- FR 11763: same two objection parents, reverse order.
- FR 15660: same four debate paths, different order.
- EN 9424: both paths are valid; legacy chooses root 8505 at six
  edges, while native chooses root 8535 at five. All ten involved
  source projections match. This is the intended closest-debate rule,
  not a projection fault. Keep stable native page-ID ordering for
  equally valid lists and true shortest distance for deep fallback.

The actual MediaWikiContext now implements the optional navigation
interface. Its first pilot is deliberately limited to exact configured
main-namespace titles, current anonymous GET page views, the Argument
template directly expanded from the root frame, and one observed
argument projection. Historical views, edit/preview/LinksUpdate,
nested argument frames, repeated invocation and missing/expired/dirty
or wrong-contract results keep the legacy path. The default does no
graph query. Successful pilot output is explicitly uncacheable and
volatile; the earlier cache-stamp work is retained for later reviewed
shared-cache use.

`WikidebatesNativeGraphNavigationReview` defaults to false. Its exact
descriptor includes language, campaign ID, original producer runtime,
database, capture and schema digests, reviewed deployment digest and
review digest. The reader derives a distinct production-domain hash
which must match the configured cache contract and live SQL fence.
This descriptor is an administrator approval input, not a self-certifying
manifest. NO actual production publisher exists yet, and a campaign's
experimental checkpoint cannot authorize the reader. A disposable
fixture exercises the gate with a synthetic reviewed-domain seal.

Before enabling, review the exact producer-to-deployment transition,
verify the production publication binding and the actual permission
and SMW coexistence/LinksUpdate behavior, and bypass upstream HTTP
caches for the pilot. Uncacheable first-pilot output trades cache reuse
for checking all current ancestor permissions. This changes reader
runtime bytes; keep the validated private maintenance checkout for the
existing index until a deliberate transition is approved.


### Bounded reviewed-domain publisher (first pilot only)

The descriptor now also includes the exact ordered list `pilot_titles`
(1–10 canonical main-namespace DB keys). The web reader requires the
configured title list to equal the approved list. Widening the scope
changes the v2 production-domain hash and invalidates the old seal.

The dedicated PHP campaign mode `navigation-checkpoint` is separate
from the experimental bilingual launcher. It requires the original
private completed state, expected database, campaign ID, an explicit
private 0600 review descriptor JSON in a canonical 0700 directory, and
`--navigation-checkpoint-seconds` (1–300 with
`--confirm publish-navigation-pilot`, or 0 with
`--confirm revoke-navigation-pilot`). The review file has exactly the
same fields as the configured descriptor, including the independent
administrative review digest. It is not created by the CLI.

Publication checks the owned live tables and all 21 capture triggers
against both saved producer provenance and the review; the initialized
candidate runtime must match the reviewed deployment digest. The exact
configured descriptor, contract and title scope must match. It checks
canonical indexed argument subjects, performs the compact coverage and
global minimum expiry assessment under the existing clean-epoch
publication boundary, and repeats the guard. A blocked or failed
publication attempts exact owned revocation, never acknowledges pending
tokens, changes the scan cursor, or performs DDL. Expiry is always
bounded by the shorter of 300 seconds, the requested duration and the
earliest source deadline.

This is not a continuous maintenance transition. For a first short
pilot, pause the old private worker, verify a clean current installation,
perform the separately reviewed deployment and upstream cache bypass,
publish only from the actual reviewed deployment, and revoke with the
retained descriptor before restarting the original worker. Zero-second
revocation does not require the reader to remain configured or the
deployment runtime to still match, but refuses a foreign installation
or checkpoint. Expiry alone is not sufficient to resume the old worker
because it also refuses expired foreign contracts. Do not run this
mode against production until the deployment, permissions, SMW write
coexistence and HTTP path have been reviewed. The CLI cannot attest the
bytes executed by existing PHP-FPM/OPcache processes or CDN behavior.
No real review descriptor or checkpoint has been issued.

The disposable MariaDB test covers exact binding, wrong runtime and
scope, production-domain publication, dirty-token refusal, owned
revocation, resuming the old repair path and post-publication drift.


### Isolate legacy semantic persistence during coexistence

The actual native SMW set parser function can arrange deferred semantic
persistence. An uncached page-view output and a LinksUpdate render-reason
gate alone are therefore not sufficient to guarantee that native parent
selection never changes the legacy store. When SMW remains loaded and
native navigation succeeds, the argument renderer now uses a separate
legacy-only ParentRelations instance for SMW's property payload. The
HTML, parent cards, breadcrumbs and SEO continue to use the native
observation. No additional read or changed payload occurs on disabled or
fallback paths, and no SMW reads or writes occur when SMW is absent.

This deliberately retains the legacy navigation queries during the first
coexistence pilot. Do not treat its page-view latency as the final
SMW-free performance. Once semantic consumers and persistence are retired,
remove the legacy write path rather than keeping two navigation readers.
The bilingual fixture compares the complete SMW property payload even
when native and legacy choose different roots and argument parents.


### Combined navigation and edit guard candidate

The combined draft starts at validated #334 commit `36ce7a8`, which
already incorporates main `715d357` and the complete newer graph
maintenance implementation. It replays only the cycle-specific changes
from #324 commit `76a8e16` (the edit guard, attachment/automatic parent
handling, redirect read proofs, messages, fixtures and CI). It does not
replace newer graph, metadata, parser or unrelated main code with the
older integrated branch. The bilingual MariaDB graph/cycle integration
fixture is included in the existing native graph workflow.

Navigation checkpoint authority is for the bounded current-view reader
only; it does not authorize an edit. The literal guard remains the sole
cycle decision and retains its transaction-bound primary observations.
Its known move, restore, import and low-level unguarded write coverage
gaps remain explicit. No certified negative SQL save shortcut or global
cycle guarantee is introduced. Installation, data, configuration,
original maintenance checkout and migration cursor remain unchanged.


### Real coexistence laboratory

The combined candidate adds a separate bilingual MariaDB/SMW 7.4.1
fixture to the existing isolated map-performance workflow. It loads the
actual renderer with the reviewed-domain configuration, stages three
real synthetic sources, and exercises an anonymous page-view through
MediaWiki's parser. The deliberately SMW-only parent must disappear from
native HTML, not from the semantic payload. It compares all user SMW
properties before/after deferred updates, checks the LinksUpdate reason,
and performs a real subsequent save to verify changed keywords persist
and the capture journal vetoes the old seal. The fixture seal is synthetic
and is not evidence that production has been certified. No new runtime
configuration or production behavior is introduced by this test.


### Recent debate convergence (candidate batch, not a live reader)

The existing modified/active portals use 150/250 distinct human-edited
sources and SMW's selected parent-debate annotations. Created mode is
already native. The new diagnostic uses the same revision timeline and
one deduplicating multi-source reverse closure. Every source uses the
same near/deep root rule as article navigation (a debate contributes
itself, an orphan contributes zero only after a complete observation).
The candidate refuses the whole sample if any identity, visibility,
permission, node, closure, resource budget or fence is unavailable.
It checks the actual current revision and touched value, not the older
human revision used for ordering. Both rankings share one epoch and
ordered 250-source sample. Active counts and ties and modified first
appearance reuse the existing portal ranking code. Within-source
canonical title collation is explicit; compare historical SMW sort keys
and any intentional shortest-path differences before cutover.

This is not yet a new portal configuration or a permanent checkpoint
publisher. The live render and preview/extra/pagination code is unchanged.
The current private producer must remain pinned. A continuous reviewed
maintenance binding, permission/cache contract and live error behavior
when SMW is absent are still required. Do not use a historical report
or an empty candidate as a certificate.

Write-path follow-up: the existing 21 SQL triggers capture committed
page identity, revision and related mutations. The repair scope already
resolves old and new names, aliases and affected dependency inputs;
it must remain the authority for incremental repair, rather than a
new parallel index or SMW-derived list. AutoParentLink and ArgumentRename
still schedule SMW refreshes; ArgumentDescendantRefreshJob currently
recomputes descendant semantic data and purges cached pages. Separate
native invalidation and journal repair from these semantic writes.
In a continuously fenced reader, inverse traversal derives descendant
ancestry without writing a copied breadcrumb to each descendant.
Retain existing edit authorization, literal cycle checks, rename
proposals and transactional identity checks. Test actual saves, moves,
restore/delete, PageForms and stale parser/reading/HTTP output with and
without SMW before disabling either extension. A global quarantine
must remain blocked until independently repaired/reviewed.

### Reviewed maintenance handoff (no public read authority)

The dedicated campaign mode `maintain-reviewed` runs from the reviewed
deployed Core checkout and uses the existing bounded verified repair
worker. It does not re-run the corpus migration, rewrite the state
cursor, install tables/triggers or silently rebind the original producer
runtime. A private operator-reviewed descriptor must contain exactly
language, campaign_id, database_sha256, capture_sha256, schema_sha256,
producer_runtime_sha256, maintenance_runtime_sha256 and review_sha256.
The original completed verified migration state and live installation
must match the descriptor. The initialized CLI runtime must equal the
separately approved maintenance runtime. The approval digest refers to
the independent review of the producer/deployed projection and capture
contract; the CLI does not create that approval or prove equivalence of
changed projection code. A new runtime requires a new review.

Use the existing CLI-only `ArgumentGraphSettings.php` wrapper for the
deployed checkout (including parser limit reporting). Keep the original
private 0600 state and descriptor in canonical 0700 directories. Retire
the old scheduled private worker before handing off; the named lock
serializes cooperating processes but is not a permanent scheduler lock.
Use one reviewed pass per wiki, with `--mode maintain-reviewed`,
`--confirm maintain-reviewed-graph`, `--reviewed-maintenance-file`
and `--reviewed-checkpoint-seconds` (1-3600), plus the existing
language, campaign-id, expected-database and state arguments. The
existing bounded repair-rounds, renew-limit and renew-before options
remain available. The bilingual launcher now supports the same reviewed mode.
After a clean pass the existing compact SQL coverage and expiry
assessment publishes an owned, separately domain-separated seal. Dirty
or incomplete results fail closed; an owned blocked seal is revoked and
the reviewed CLI returns an error. Acknowledged repair under a changed
runtime uses the existing global quarantine path. The deadline is
bounded by the earliest source expiry. Ordinary wiki edits veto the
seal immediately through the transactional journal.

To revoke, use the same descriptor and `--reviewed-checkpoint-seconds 0`
with `--confirm revoke-reviewed-graph`, without repair options. A foreign
checkpoint must never be adopted or overwritten. Do not schedule or
activate this mode on production until the exact runtime and old-worker
handoff are reviewed. Retaining a completed cursor is not a substitute
for a reviewed projection compatibility decision. The reviewed
maintenance seal is not accepted by GraphNavigationReview or any
existing public reader. Continuous public authority, general cache
admission, scheduling/monitoring and the actual no-SMW cutover remain
separate work. The disposable MariaDB fixture exercises domain
separation, exact binding/refusal, clean publication, dirty veto,
verified repair, new epoch and owned revocation.


### Periodic bilingual orchestration

Run `maintenance/runArgumentGraphCampaign.py` from the official deployed
`extensions/Wikidebates` checkout, with the original campaign directory,
MediaWiki root, PHP 8.4 CLI and exact existing FR/EN selectors. Use
`--mode maintain-reviewed --confirm maintain-reviewed-graph`,
`--reviewed-checkpoint-seconds 300` (or another reviewed bounded lifetime)
and both `--fr-review` and `--en-review` private descriptor paths.
The launcher refuses a different checkout, campaign, database, saved
migration or missing review, and checks both initialized runtime
digests before either positive pass. The PHP command still performs
all transaction/installation/runtime checks under its own named lock.
It never uses preflight as publication authority. A failure on one
wiki returns nonzero and the other pass is still attempted when both
preflights succeeded. Reports remain private and the existing
48-pass retention and launcher lock are reused.

The scheduler must run the same pinned deployed command under the
existing wiki maintenance account, with a bounded process lifetime,
an interval shorter than the checkpoint lifetime, and monitoring of
nonzero exit, backlog, expiry and seal freshness. Stop the old private
producer before starting the reviewed worker; never allow an automatic
review rewrite after a deployment changes the initialized runtime.
Measure both pass durations and renewal throughput before choosing a
production interval. Use explicit revocation (same reviews, zero
seconds and `--confirm revoke-reviewed-graph`) without repair options;
this uses status preflight so drift does not prevent revocation.
No production scheduler is enabled by merging this code.

### General reader contract and conservative cache boundary

A separate reader approval extends the reviewed maintenance descriptor
with exactly two more digests: web_deployment_sha256 and
reader_review_sha256. Both publisher and reader derive a distinct
reviewed-read-v1 seal; a maintenance-only checkpoint, an experimental
checkpoint or an old scoped pilot checkpoint cannot authorize the
general reader. An explicit matching local
`WikidebatesNativeGraphReadReview` setting is required and defaults
to false. The old scoped reader/cache pilot must be disabled. These
digests require an independent review of the web runtime and
permission/cache contract; the CLI does not prove what the HTTP
workers or proxies execute.

The native recent portal materializes the requested ranked identities
on a fresh primary and rechecks the exact epoch before returning.
Incomplete ranking is an error, never a successful empty list. Current
anonymous root argument renders use the existing complete six-list
reader and do not classify a refused read as an orphan. Private
projection parses do not consult the reviewed reader or invalidate
their observation expiry in response to a closed public seal. The
disposable FR/EN MariaDB fixture exercises actual HTML before and after
a real relation edit, not just diagnostic arrays.

**Not ready for production activation.** The general setting uses an
intentionally conservative transition guard: reject old parser-cache
entries, prevent Vector/Minerva file reuse and reading fragment reuse,
and disable early conditional/public cache responses across namespaces.
It must not be used as the permanent cache solution. Historical
revisions, logged-in views, current ApiParse/reading-mode contexts,
permission-aware cache admission, upstream cache invalidation and
ordinary delete/restore quarantine recovery still need end-to-end
validation. No config, trigger, data or schedule changes are included.

### Current saved-page request paths

The general reviewed reader additionally admits ordinary registered-user
page views and full saved-page ApiParse requests. ApiMakeParserOptions
sets a private render-reason marker only after MediaWiki has authorized
a current page/pageid request. Text/revid, oldid, previews, sections
and Parsoid remain outside the reader. Both accepted paths still require
the direct root Argument frame and exact current public revision; all
ancestor identities and anonymous read permissions are checked as before.
During the transition, ApiParse and the reading-fragment endpoint set
private zero-age responses. No permanent parser, HTML or fragment cache
admission is enabled by this change.

The unavailable navigation state retains the hidden structural
Parent_debates boundary with an explicit unavailable marker. It does
not assert orphanhood. The reading fragment extractor can therefore
still return the summary and other reading content during repairs.
The bilingual disposable MariaDB fixture exercises actual ApiParse
with page and pageid, anonymous and registered users, oldid and text
preview refusals, and extraction before, during and after a repair.
This does not replace a full HTTP Vector/Minerva reading-mode test.

### Reviewed parser and reading-fragment cache admission

A separate disabled-by-default setting, WikidebatesNativeGraphCacheReuse,
requires the complete general reader review and neither SMW nor SRF
loaded. Every eligible saved-page render records graph provenance:
the outer namespace/title/revision and trusted render reason, the
review contract, the exact clean graph epoch and deadline for dependent
outputs, and the complete reached-node revision/title witness. Mixed
epochs, missing/refused graph reads and witnesses exceeding 2000 nodes
are uncacheable. Graph-neutral outputs receive an explicit marker only
after an eligible render; unmarked legacy outputs are rejected.

On a hit, validate current outer page identity and public permission
using a fresh primary autocommit handle. For graph-dependent results,
check every witnessed node's exact current public revision, stage
state, expiry and anonymous read permission, and the clean epoch.
Recent portal hits also recheck the ordered human source sample (up to
250 identities) because a permission grant or bot eligibility change
can affect membership without changing the graph. This avoids the
inverse traversal on a portal hit, not the sample validation. No cache
veto writes a page, triggers LinksUpdate or acknowledges journal work.
Neutral page hits do not consult the graph epoch. Graph-dependent
entries still expire on a changed epoch: no unsafe cross-epoch reuse
or promise that frequent edits will leave all graph hits warm.

Current page-view ParserCache is separated from LinksUpdate,
historical, preview, maintenance and internal API output. The private
reading-fragment store obtains an exact witness only from the
synchronous saved-page ApiParse render and checks it before publication
and on every disk hit. The metadata is not exposed to API clients.
The existing page generation lock and publication race checks remain
in force. Legacy fragments and legacy Vector/Minerva sources cannot
supply reviewed proof. HTTP/CDN caching and early 304 remain vetoed.

This is not yet a full HTML-file-cache solution. Vector and Minerva
need exact proof/body binding at their own read and publication
boundaries before permitting their existing files. Keep those file
caches and opportunistic full-HTML capture vetoed in reviewed mode
until that integration passes real HTTP tests. The disposable FR/EN
MariaDB tests run with cache reuse both disabled and enabled, with
actual ParserCache and reading-fragment hits, permission-only veto,
mutation/repair, and graph-neutral hit survival. Production hit
ratios, query cost and concurrent HTTP paths remain to be measured.

### Paired full HTML cache candidate

WikidebatesNativeGraphHtmlCacheReuse is a separate false-by-default
switch requiring the general graph review, parser/fragment reuse and
the compatible Farm #473 boundary. Vector and Minerva use the private
Minerva store's new format, separate skin/request variants, atomic
generation publication and body SHA-256 binding. The same decoded
snapshot is validated and returned; there is no separate readfile
after proof validation. A scoped Article check preserves all other
eligibility vetoes; ordinary native HTML, rebuild and outage fallback
must not replay unmarked files. HTTP transport remains private
no-store with no early 304. Legacy opportunistic HTML-to-fragment
extraction remains disabled in reviewed mode pending safe provenance
handoff. Existing private fragment reuse remains available.

Neither switch is approved for production. The paired disposable
MariaDB FR/EN HTTP fixture must exercise actual HITs, graph mutations,
permission-only changes, external hook vetoes, conditional requests,
skin isolation, cookies and concurrent publication. Warming and
performance must also be measured. A new review requires cache
epoch rotation and explicit upstream cache invalidation; rollback
must rotate/clear old legacy cache domains as well, since those old
files might not reflect mutations performed while native readers
were active. Never reuse a pre-transition legacy full HTML snapshot
merely because its page_touched has not changed.

### Reviewed Vector preparation

The existing targeted Vector command branches before any legacy file access.
In reviewed mode it makes one cookie-free anonymous HTTP GET to the exact
configured wiki origin, using a fixed desktop User-Agent and the content
language. Only a genuine reviewed HIT or successful publication MISS,
private no-store transport, and the expected Vector skin may complete the
queue phase. Bypasses, missing headers, redirects and transport failures
remain retryable. Dry-run performs no HTTP. Legacy force/existing-only
operations refuse to run in reviewed mode; targeted historical repairs
apply only to the legacy domain. No proof is manufactured by maintenance.
This warms the exact HTTP variant, not every possible User-Agent/language.

The farm's low-level native file-cache eligibility is closed in general
reviewed mode except during the exact Article's scoped eligibility check.
This covers the ActionEntryPoint shortcut (before ordinary Article read
authorization), history, outage and legacy rebuild. The HTTP fixture plants
actual old native view/history files before attempting reviewed reads.

ViewAction's early conditional-response hook runs before Article can open
an HTML candidate. On the compatible, explicitly enabled reviewed path,
it closes HTTP transport via forcePrivateCacheResponse without modifying
ordinary local eligibility. Existing extension vetoes are never reset.
The paired fixture checks a late external veto on a cold response and an
early IsFileCacheable veto on an already-warm response, along with cookie
bypass and successful admission after veto removal.


## Exact-epoch cycle guard pilot (argument-to-redirect only)

The native edit guard can request an adaptive SQL reachability proof for a
conversion of an existing literal public argument into a local redirect to
another existing public argument. It asks whether the proposed destination
can already reach the source. It uses both indexed directions and prefers the
smaller frontier. Existing alias retargeting, missing subjects, ordinary edits
and other paths still use the live literal guard. SQL positive, incomplete,
unavailable, dirty and expired candidates also fall back to that guard.

`WikidebatesNativeGraphCycleReview` defaults to false. A general reader
approval alone cannot authorize an edit. Before considering a writer pilot,
observe **the exact lexical edit guard** against every main-namespace page
and its resolved SQL child set, in the deployed runtime with a clean reviewed
reader checkpoint. The dedicated CLI audit is read-only:

```sh
php maintenance/run.php Wikidebates:AuditArgumentGraph --wiki=fr \\
	--cycle-guard-parity --limit=100000 --cycle-guard-seconds=300
php maintenance/run.php Wikidebates:AuditArgumentGraph --wiki=en \\
	--cycle-guard-parity --limit=100000 --cycle-guard-seconds=300
```

A successful `literal-parity-observed` report is **not** an approval. Review
capture completeness (including DDL exclusion), exact database and deployment
binding, immutable revision data, public permissions, and native write races.
Only after that review, a separate administrative descriptor may contain
`format: literal-cycle-epoch-v1`, `language`, `reader_contract`, integer
`epoch`, integer `valid_until` (no later than the report), `audit_sha256`
from the full successful report, and `write_review_sha256` for the independent
write approval. Do not copy fixture hashes or experimental seals.

At the native save boundary, recheck the proposed revision/shape, endpoint
and alias revision identities, the exact approval and generation, and lock
both dirty-key ranges plus the control row in the same MariaDB
REPEATABLE-READ transaction. Never authorize from a negative SQL result alone
or from a stale/partial read. A concurrent mutation or expiry rejects the staged
proof; retry uses the literal fallback if the approval is no longer usable.
This fence can briefly serialize concurrent captured writes, and contention
and transaction ordering must be measured before production use.

The first writer pilot is deliberately tied to **one** audited generation;
ordinary graph repair changes the epoch and cannot silently renew write
authority. There is no automatic production writer activation, durable
incremental writer certification or approval publisher in this change. A
future reviewed producer must validate the exact literal guard for every
changed source before renewable write authority can be considered. Move,
restore, import and low-level write coverage are unchanged.

### Optional maintenance-domain cycle parity observation

The reviewed bilingual launcher accepts `--cycle-guard-audit-seconds N`
on a positive `maintain-reviewed` pass only, with N no greater than the
checkpoint lifetime. After successful maintenance publication it observes
the full literal guard against that exact graph domain and runtime. It can
run before the general reader is enabled; a maintenance-domain result has
a null reader_contract. Reports include elapsed time, the bounded corpus
counts and explicit write_authorized=false, checkpoint_written=false.
A refusal is reported separately from successful maintenance; the CLI
does not revoke the existing maintenance seal solely because the writer
observation fails. No writer descriptor is created or renewed.

Use this option on demand to size an initial audit, not on every normal
two-minute pass. The scan does not hold the dirty-range writer locks,
but the named maintenance lock remains held; ordinary mutations can still
supersede the observation and the other wiki can be delayed. Do not extend
the deadline merely to force a successful scan.

### Requirements for renewable writer authority

Keep writer approval independent from the maintenance/read seal. A
successful full parity audit of one reviewed generation is the initial
baseline, not a portable certificate. For incremental renewal, verify the
exact lexical child set (including alias resolution and missing titles)
for every affected source in the planned repair scope before acknowledging
its exact dirty token. Carry the expected epoch across each committed
verified chunk; reject skipped scopes, global quarantine, runtime drift,
foreign repairs and interrupted chains. Publish a separately bound writer
attestation only for the resulting clean epoch and bound its expiry by the
underlying graph seal. Restart after a lost proof chain requires a new
independent baseline, not adoption of a later epoch. Reader maintenance
must remain useful when writer parity cannot be demonstrated.

Measure full audit duration, incremental verification cost, endpoint
witness count, final lock duration, lock waits and deadlocks on paired
disposable FR/EN databases. No whole-corpus scan or remote I/O belongs
under the originating save's dirty-range locks. Keep missing-source and
alias-retarget edits literal until their changed-name/alias reachability
semantics are proven. Move/restore/import and direct PageUpdater paths
need real entry-point tests and transactional proofs; a pre-move check
alone does not close the race. No default activation or production write
authorization is included here.

The stronger `literal-target-trace-v2` observation compares normalized
literal names, including missing leaves, and every public redirect-chain
identity and revision, not merely the resulting child-ID set. This is
necessary to use the existing repair planner for a future incremental
writer proof: two aliases resolving to the same argument today can have
different dependencies tomorrow. For a prospective local redirect to an
argument, a cycle can only be introduced by reaching the edited name
(including through an alias chain). For an existing argument the current
reverse graph is a useful exact witness only under writer approval. For
a new name or alias retargeting, its affected incoming sources must instead
be derived from complete independently verified direct names and traces.
This change does not authorize either of the latter mutation paths from
SQL. Keep the existing literal fallback and fail closed.

An optional lab-only prepared-candidate observer on `runCampaign` now
measures the cost of the same strict literal target/trace comparison before
the repair transaction. It requires verified private chunks of at most
ten sources. The diagnostic callback receives only the current prepared
chunk, never a new authority or journal-acknowledgement mechanism.
Exclusions without a revision-bound candidate remain explicitly
unverified by this observer. No scheduler invokes it by default. A
positive prepared observation is not a commit receipt or a renewable
attestation. The normal verification, exact dirty-token acknowledgement
and rollback boundaries are unchanged.
