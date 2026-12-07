# Native metadata shadow projection (FR/EN)

Production audit on Farm 8e361f3c / Core cc34ed0b, MW 1.43.12 / PHP 8.4.28,
2026-12-07: 9,185 FR and 5,597 EN current reference rows, equal to the
source-extractor counts (not a hash-level equality proof). 4,191 / 2,506
distinct reference records. 3,009 / 4,107 web references and 585 / 91
video references observed separately. SMW keyword rows 44,107 / 22,365.
All seven old property types are Text. The audit found 16 FR and 15 EN
forms (55 and 52 field declarations respectively). FR Advanced search and
Search by keywords still need author and keyword filtering. The FR Debates
category uses the keyword cloud. The EN Movepage-summary also has old
Debate title / Argument title #ask predicates, not the four retired names;
track this in the final consumer cleanup. Other #set/#show usages unrelated
to these seven fields are not removed here.

## Two different contracts

Keep the existing wk_bibliographic_reference edition index and its
autocompletion, confirmation, editorial audits and reference identity
unchanged. It deliberately omits incomplete, dynamic and web/video sources
and is not an inverted page-facet index. Do not mix site names or incomplete
source rows into its edition grouping or use those rows as complete citation
suggestions. Reuse its FR/EN mappings and literal template helpers.

A separate logical page-value projection serves single-field suggestions,
exact page-level author/keyword filters, related keywords and cloud counts.
This initial candidate is an inactive, pure source extractor, not a new
table, parser hook, API route or changed form. It preserves complete scalar
titles even when they contain commas; only authors and keywords are lists.
It collects explicitly named authors from all four reference types and all
sides, including incomplete literal metadata. It never infers authors from
site names, URLs, excerpts, or credit labels. This intentionally proposes
broader coverage than the historical renderer (argument quotes only;
debate author property only for neutral web references). Validate the
difference explicitly; do not silently reproduce stale SMW data or title
fragmentation. Site values and web page titles remain distinguishable from
work names; video titles do not become article names.

The observation records status and per-field issue codes. Dynamic lists,
invalid metadata, unexpected templates, mixed/ambiguous source wrappers
and multiple canonical roots are not certified. No page is changed. Before
activating any reader, verify canonical sources and current page/category
identity, review exceptions, compare the actual current per-page values
against the native edition index and legacy queries, and measure search
plans. Preserve the existing OR-on-sections for advanced searches,
AND-on-sections for related/cloud, AND-on-selected keywords/authors, and
the historical exclusion of authors in the related-keyword filter.
Keep permission and current-revision checks, no fallback to hidden values.
Use one shared indexed page-value representation if measurements show
the existing edition rows/native tables cannot satisfy these contracts
efficiently; do not add one table per field, a second bibliography edition
catalogue, or a cache. No dependency on graph PR #324.

## Verification boundary

Tests cover both normative language structures, actual comma-separated
author/keyword lists, exact comma-containing titles, web/video/incomplete
references, escaped entities, unsupported syntax, multiple roots,
duplicate named parameters, and unchanged reference-index extraction.
No production switch or SMW write retirement is part of this draft.


## Real-corpus observation and shadow SQL design (2026-12-07)

The supplied metadata-pilot archive completed successfully on both wikis:
29,214 / 8,656 scanned pages, no unreadable pages, changed revisions or
new pages beyond the upper bound. All 31 form revision preconditions
passed. The existing edition index matched every observed source hash:
9,185 / 5,597 rows and zero mismatch pages. Native / legacy keyword
associations match exactly (44,107 FR and 22,365 EN). Native metadata
totals 84,954 / 56,879 page-value pairs. Of 5,402 legacy-only pairs,
5,254 were exact comma-separated fragments of a current native value on
the same page, 145 were on partially extracted pages and three were
article spacing/format-character variants. 26 FR and 31 EN canonical
pages remain partial (not a certified complete projection). Review those
specific revisions, not a new whole-corpus inventory.

One derived table wk_page_metadata is justified: the existing edition
index has intentionally different identity and coverage; page_props
cannot represent an inverted many-valued field efficiently. One row per
exact page/field/value, plus field-zero observation marker per public
source including an empty or partial projection. Exact values are
unchanged; folded prefix spelling is not an identity. Version and
revision prevent stale rows from being served. The schema contains an
exact hash index and a folded prefix index. Reuse the existing
bibliography lifecycle hooks with independent transactions and error
handling. Explicit maintenance backfill (default read-only, --write only
after installing the table); no page saves, reparse, new cache or
configuration. Never mix these rows with complete editions.

The new readers are internal shadow methods only. They join the current
public revision, require direct category membership and anonymous and
requester read permission. Suggestion bounds and exact literal filters
are explicit. A partial marker is not a coverage guarantee; the
candidate may observe independent supported values but is not yet a
production reader. Before activation, resolve or explicitly account for
partial sources, validate current markers, category semantics and
case/accent equality against actual queries, and measure MariaDB plans.
Tests exercise SQLite and isolated MariaDB without SMW, including save,
stale revision, hidden content, redirect, empty/partial markers and
edition-index isolation. No form, API, parser-function or renderer
switch is included.


## Targeted exception review

The read-only metadata-exceptions archive completed on the installed Farm
8e361f3c / Core cc34ed0b: 30 FR and 31 EN pages, with no changed,
unavailable, unparsed or bounded observations. The 62 issue records are:
30 unsupported-value, 28 nonliteral-list, three format variants and one
former-delimiter-in-scalar. The latter four were already complete in the
original projection. No content was modified.

The 28 list cases contain only 24 English collection notes and four
FR/EN italic or bold-labelled editorial comments. Accept the reviewed
note shapes between direct quote templates only, leaving the independent
edition-index extractor untouched. Recognize balanced italics in scalar
reference values and literal, balanced single-bracket title labels;
reject wiki links, URL-like brackets and ambiguous apostrophe runs.
Normalize tabs, hair spaces and the two observed trailing formatting
characters in reference metadata, not keywords. Keep the specific
attested pen name Dr Nozman without accepting other title/credit labels.

Three source values still need separate accounting: the malformed
publisher link on FR page 3992 (revision 258048), the doubled apostrophe
in the work title on FR 34450 (272011), and the combined former-delimiter
work field on FR 3049 (283653). Do not silently guess their intended
bibliographic value or edit the source. The delimiter value remains an
explicitly partial observation. Projection version 2 excludes any version
1 rows from candidate readers. The production corpus has not yet been
rechecked with this code; the new tests use equivalent reduced fixtures.


## Shadow search query engine

The internal MetadataIndex::searchShadow reader is not wired into the
existing search portal. It reads the public, current page/category
universe independently of the value rows, reports missing/partial/other
markers (including an entirely absent backfill), and preserves the
existing Boolean contracts: OR on sections for advanced, AND for
related/cloud, AND on all selected keywords/authors, omission of authors
for related. One exact indexed lookup per filtered field, followed by
distinct per-page keyword counts and selected-keyword exclusion. All
observations are explicitly non-authoritative. Coverage is scoped to the
queried page universe and is not a continuous completeness certificate.
The currently assumed direct category membership, exact byte matching,
binary result ordering and scan cost still need comparison against
actual configured SMW and production MariaDB. No SRF replacement or
form migration is activated by this commit.


## Native presentation model

The validated 9cd30440 full-stack artifact (run 47832208831, artifact
16066080092) contains the actual previous HTML in search-template-parity.json.
The independent presentation model preserves 250-result windows, uses the
MediaWiki category collation for result grouping, and implements the
historical SRF 6.0.2 dimensions, logarithmic font sizing and 1,000 most
frequent tag cap. Reference source: SemanticResultFormats production commit
7c91f61d3cf54fa377de74f69fdb59e03ad52774, formats/tagcloud/TagCloud.php,
getTagSizes/getParamDefinitions. Equal-frequency ties at the cap are
explicitly deterministic; compare real ordering before activation. The
legacy random SVG layout uses the independent d3-cloud algorithm, not a
semantic query requirement. The native renderer still needs that visual
layout (including an accessible link fallback) and a native further-results
route; neither a new endpoint nor a production parser switch is introduced
by this commit. No pixel-equivalence claim.


## Production validation and selective candidate

Production metadata-validation.tar.gz (Farm ca263336 / Core a93a92d6,
2026-12-07) recovered the original 32 query cases. All completed without
errors. Current complete markers cover 24,098 FR arguments and 206 FR
debates; 8,213 EN arguments and 29 EN debates. Zero stale/nonpublic rows,
orphan values, partial/missing markers or invalid hashes/versions. Both
Sanjay Gupta source corrections are current. All observed SMW page IDs
are present in the native results; all 12 keyword-frequency comparisons
on identical legacy page sets match. Broad SMW comparisons are truncated
(5,250 advanced IDs or 50 cloud pages), not exact full-set comparisons.

The measured FR two-keyword argument search returned 58 pages in 411 ms
versus 7 ms for SMW. The full category and permission scan is too costly
for selective searches. Prefix suggestions took 0.4–4.1 ms across both
wikis; EXPLAIN uses wpm_prefix for all four examples and wpm_exact or a
selective category/primary-key join for exact filters. No schema change
or reindex is needed.

Keep searchShadow with its exact readable-universe audit counts. The new
internal searchCandidate shares the exact per-field/page/revision
intersection and keyword aggregation but applies the candidate IDs before
the broad permission scan. A separate scoped incomplete-marker probe
must still detect a missing or partial page outside the result, including
an empty candidate set. Its boolean is an observation, not a continuous
transactional coverage certificate; exact audit counts are deliberately
null in the selective result. Both paths remain non-authoritative.
Recheck result sets and timings before connecting the production portal.
No reader activation, SMW write removal or new table/cache.


## Selective-reader production comparison and portal candidate

The metadata-selective.tar.gz report (Farm ca263336 / Core a93a92d6,
candidate commit 2d41bc7a, blob 034777d0) ran the original 32 query cases
three times per reader: 96/96 exact page/revision/keyword-count comparisons,
no incomplete scoped markers or errors. FR median two-keyword argument
search 375.481 -> 2.710 ms; one keyword 373.850 -> 13.574 ms; author
372.885 -> 9.597 ms; cloud 380.170 -> 17.148 ms. EN two-keyword search
124.737 -> 2.426 ms. Broad unfiltered results remain comparable.

The candidate renderer exposes explicit native-advanced, native-keywords
and native-cloud modes without changing the existing SMW-backed modes.
The current requester and anonymous read checks remain mandatory, and an
incomplete scoped marker observation is an explicit error, not an empty
result. Shared parser caching is disabled on these candidate paths pending
the production permission/freshness review. No new cache or table.
The unlisted MetadataResults special page repeats the complete literal
criteria for each 250-result window, bounds offsets, and disables client
caching. Pagination is live rather than a stored snapshot; an edit can
change subsequent windows. Result links retain the hover-map contract.
Related links keep the existing Page Forms routes and literal keyword
prefixes. English search forms are not created by this candidate.

The SVG cloud uses the same family of independent d3-cloud placement
algorithms, Impact font with fallback, Tableau10 colours, historical
dimensions and logarithmic weights. It deliberately counts all matching
pages instead of the legacy 50-page sample, keeps the 1,000-tag cap, and
uses a responsive viewport. The accessible HTML disclosure always
contains all retained tags even when some do not fit the graphic or
JavaScript is disabled. Upstream d3-cloud v1.2.7 and d3-dispatch v3.0.1
are vendored as small ResourceLoader modules with the upstream licence
texts and blob identities; only CommonJS import/export adapters are
changed in the upstream sources. There is no dependency on SRF or the
full D3 bundle in the candidate paths. Pixel parity is not asserted:
placement is randomized as it was before, and the sample is broader.

The existing FR/EN metadata integration tests now exercise actual parser
output without SMW/SRF, exact links, incomplete-scope rejection and
250/251-result HTML. The disposable HTTP browser fixture exercises the
ResourceLoader SVG, fallback links with/without JavaScript, and the new
special page. These are candidate tests; production forms/templates and
semantic writes remain unchanged until the coordinated migration.

## Production HTTP cutover and retirement candidate

The production migration of 31 forms and two portals completed on
2026-12-07 at Farm 0c742ad8 / Core 3ee51ad1, with all 33 saved sources
verified. The follow-up HTTP report metadata-http-recheck.tar.gz exited
0: all nine checks passed, including ordered 250/250 page windows,
no overlap, correct navigation, 106 French and 105 English Cannabis
results, and the French PageForms query. Earlier suggestion probes
passed for all seven fields in both languages.

Stop sending the seven named metadata properties to SMW at the shared
MediaWikiContext write boundary. The native index owns these fields.
Do not filter the unrelated graph/breadcrumb properties, alter their
ordering, or change article HTML, SEO or source extraction. The renderer
accumulators and old search modes remain during the staged migration;
remove these together with the remaining legacy consumers before
complete SMW retirement. This candidate is not yet a release decision.

The real-render regression test compares every remaining raw property
map, including the 14 persisted snapshots, to the independently
successful pre-retirement run 47844981817 (artifact 16071631734;
native-renders.json SHA-256 db760e58e2b706befc4ec0504f057504ac19247efe0617a4dce367078912bc1b).
Only the seven exact bilingual property names were excluded when
computing the new reference digest; candidate properties are not
filtered. Historical HTML, JSON-LD and other field checks remain
unchanged. Known empty SMW error-marker disappearances are printed for
review before release; new or altered subobjects fail the check.
The current production SQL tables and articles need no rewrite.
Do not merge until the remaining legacy search/metadata consumers
have been accounted for and the new CI results reviewed.

### Historical search aliases

Route advanced, keywords and cloud through the same SQL implementation
as native-advanced, native-keywords and native-cloud. No production
SearchPortal method calls SMW or SRF after this change. Preserve the
old result and cloud-keyword link adapters, which do not query SMW,
for archived or historical wrappers. Keep the exact pre-retirement
SMW/SRF comparison renderer only as an explicitly loaded test fixture
which overrides the wksearch hook only inside the disposable historical
SMW/SRF test processes. The original parity checks still run without
reintroducing a production fallback. The SQLite/MariaDB metadata lab checks all three aliases
against the native modes with SMW and SRF absent.
