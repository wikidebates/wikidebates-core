# Native AddArgument special page — draft implementation

The four add buttons in the native ArgumentRenderer and DebateRenderer now
emit the direct AddArgument URL on saved main-namespace FR/EN parents. A
shared renderer URL helper uses the same strictly validated context as the
legacy RunQuery redirect, which remains only for old parser/reading/CDN cache
URLs and historical links. Other languages, unsaved pages and unrelated
PageForms queries are unchanged. No cache purge or epoch change is needed.
The frozen full-stack comparison projects only the intended English
own-parent navigation URL change back to its historical equivalent; the real
FR/EN renderer tests independently require both direct buttons on each kind
of page. FR and EN relation schemas:

- Special:AddArgument?parent=PAGE_ID&relation=Argument%20pour (FR)
- Special:AddArgument?parent=PAGE_ID&relation=Pro%20argument (EN)

It has manual GET search and progressively enhanced title search (700 ms debounce,
15 characters, 3 words, cancellation, maximum 5 results). Exact matches are
checked independently of the search index, including bounded redirects. Lexical
candidates are restricted to the argument category and literal Argument template.
Production FR/EN reports confirmed CirrusSearch. REL1_43 does not implement
searchTitle(); its searchText() returns a Status-wrapped result set. Use its
native full-text category filter, a bounded OR query of literal significant
words, and title-overlap ranking of up to 30 candidates. Normalize accents and
conservative plural variants for ranking. Reject multiword candidates unless
at least two significant terms and at least half the query terms match;
require a Dice score of at least 0.35. Only then perform category and revision
reads. Revalidate the root template before suggesting at most five results.
Zero suggestions is valid; never pad the list. Opposite claims can be
lexically close, so no result is treated as semantic equivalence.

The initial production read-only probe returned 90.9/88.7 ms on the first
French/English query and 16.1–18.4 ms on the following queries. Basic-income
and freedom-of-expression searches ranked relevant pages, while nuclear
searches included many broad full-text hits, particularly in English.
Those are raw index timings and results, not the end-to-end feature. The
new conservative scoring has regression examples from these observations;
real-world recall and the final API latency still need validation.

The read-only maintenance probe tests/benchmarkArgumentSearch.php compares
the current single 30-hit query with an experimental pair of 15-hit queries
using native intitle filters, applying the same PHP scoring and candidate
checks. It alternates order and runs twice per representative FR/EN claim.
It can be run from a temporary copy of the branch before deployment, by
requiring the script through maintenance/run.php eval. This experiment is
not the default search path; choose a different retrieval strategy only
after comparing production relevance and cost. It is not a full API/HTTP
benchmark because it does not select or authorize a specific parent.

An explicitly selected result can be attached directly, via a POST with a
registered session, CSRF token, and selected page/revision identity. The same
AutoParentLink planner is used for automatic creation and direct attachment.
The native action=edit pipeline saves only the parent, with a base revision,
existing-page requirement, edit-filter guard and localized summary. The child
is never edited. Duplicate links (including redirects) and literal cycles
through justification/objection edges are rejected. Missing pages are treated
as leaves; unreadable, malformed or dynamic graph data and traversal bounds
(250 resolved titles / 1500 edges) fail closed. A database advisory lock
serializes direct attachment requests per wiki; ordinary wiki edits do not use
this lock, so the fresh graph check does not imply a globally transactional DAG
constraint across all editing and page-move paths. No new database tables.

## Creation handoff

The Create button checks the final title on the primary; an unreviewed title
also gets its first lexical search before opening a form. If similar arguments
are found, the contributor can select one or explicitly continue creating.
The known content-language wk-reading-form-name identifier (Nouvel_argument /
New_argument) is reused instead of guessing the historical RunQuery field name.
FormEdit receives its documented form and target parameters. The old RunQuery
title form is not called by the new special page.

The opt-in query marker is checked before FormEdit executes; absent or hidden
form definitions, redirected forms, occupied titles or lost parent/creation
permissions fail closed. Request-scoped PageForms hooks prefill and preserve
the initialization context. WritePageData checks the actual generated argument
template, and inserts the exact AutoParentLink initialization if it is absent
or empty. A conflicting nonempty value fails closed. MultiContentSave requires
EDIT_NEW, rejects an existing title, and verifies the initialized main content
again. Native PageUpdater refuses a conflicting creation after that check.
Unmarked FormEdit requests and ordinary edit paths remain untouched.

The PageForms fork supports FormEdit's form/target request parameters,
HTMLBeforeForm and WritePageData. The production administrator supplied both
actual title and creation form definitions: FR/EN creation uses the Argument
root, the hidden initialisation/initialization field and the existing content
fields. This validates the handoff contract, not the live HTTP save path.
Representative isolated forms exercise both omitted and explicit hidden fields.

## Required before public rollout

1. Run CI for the conservative title ranking and native search-result contract tests.
2. Benchmark production search relevance and latency without writes; exercise
   the full HTTP flow on staging with real sessions, edit filters, preview,
   ordinary unmarked forms and concurrent requests. Check actual graph syntax
   and traversal limits. No live wiki writes from CI.
3. Keep the scoped legacy redirect while historical cached URLs can survive.
   Validate the real FR/EN direct-renderer destination tests before rollout.
4. Define other content-language relation schemas before enabling them.
   Semantic embeddings are not part of this stage.

No schema migration, SMW or Lua dependency is introduced. PageForms remains
the existing creation form provider, not a new extension dependency.
