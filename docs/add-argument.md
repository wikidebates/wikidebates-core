# Native AddArgument special page — draft implementation

The existing four add buttons in ArgumentRenderer and DebateRenderer remain untouched.
The unlisted special page supports FR and EN relation schemas:

- Special:AddArgument?parent=PAGE_ID&relation=Argument%20pour (FR)
- Special:AddArgument?parent=PAGE_ID&relation=Pro%20argument (EN)

It has manual GET search and progressively enhanced title search (700 ms debounce,
15 characters, 3 words, cancellation, maximum 5 results). Exact matches are
checked independently of the search index, including bounded redirects. Lexical
candidates are restricted to the argument category and literal Argument template.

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

The PageForms fork in the farm supports FormEdit's form/target request
parameters, HTMLBeforeForm and WritePageData. Its actual FR/EN wiki form pages
could not be retrieved externally. The source contract and synthetic regression
checks therefore do not constitute a completed production-form test.

## Required before public rollout

1. Test the real FR/EN PageForms creation and attachment flows in an isolated
   wiki or staging environment, including preview and save, ordinary unmarked
   forms, duplicate races and the child/parent history. Verify production
   form names, root template and fields. No live wiki writes from CI.
2. Run the new native MW 1.43.12 / PHP 8.4 attachment and browser tests and
   exercise the full HTTP flow with real user sessions, edit filters, and
   multiple concurrent requests. Check actual production graph syntax and
   measure traversal limits before activation.
3. Benchmark the production search backend, then switch the four render
   buttons and update render/cache contracts deliberately.
4. Define other content-language relation schemas before enabling them.
   Semantic embeddings are not part of this stage.

No schema migration, SMW or Lua dependency is introduced. PageForms remains
the existing creation form provider, not a new extension dependency.
