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
