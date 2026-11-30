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

## Required before public rollout

1. Inspect the live FR/EN PageForms creation forms and verify the exact title
   handoff, including creation-only behavior on races and redirect handling.
   The current legacy link preserves the known relation and parent ID, but not
   the title. Do not switch production buttons until the creation path is ready.
2. Run the new native MW 1.43.12 / PHP 8.4 attachment and browser tests and
   exercise the full HTTP flow with real user sessions, edit filters, and
   multiple concurrent requests. Check actual production graph syntax and
   measure traversal limits before activation.
3. Benchmark the production search backend, then switch the four render
   buttons and update render/cache contracts deliberately.
4. Define other content-language relation schemas before enabling them.
   Semantic embeddings are not part of this stage.

No schema migration, SMW or Lua dependency is introduced.
