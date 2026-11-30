# Native AddArgument special page — first reviewable stage

The existing four add buttons in ArgumentRenderer and DebateRenderer remain untouched.
This draft introduces an unlisted, read-only preview, for FR and EN schemas only:

- `Special:AddArgument?parent=PAGE_ID&relation=Argument%20pour` (FR)
- `Special:AddArgument?parent=PAGE_ID&relation=Pro%20argument` (EN)

It has manual GET search and progressively enhanced title search (700 ms debounce,
15 characters, 3 words, cancellation, maximum 5 results). Exact matches are
checked independently of the search index, including bounded redirects. Lexical
candidates are restricted to the argument category and literal Argument template.
Existing results are links for inspection, not edit controls. No article writes
are performed by the special page or candidate API. The old form link preserves
the known parent/type context; it does not yet prefill the title.

AutoParentLink now uses a pure planLink operation; its existing revision CAS save
path remains in place. The same planner can be reused by an authenticated direct
attachment flow, without a second wikitext insertion implementation.

## Required before public rollout

1. Inspect the live FR/EN PageForms creation forms and verify the exact title
   handoff, including creation-only behavior on races and redirect handling.
2. Implement direct attachment via the standard MediaWiki edit pipeline with
   POST/CSRF, fresh parent/child identity and permissions, conflict handling,
   explicit confirmation, duplicate and bounded cycle checks, and error handling.
   Do not expose a PageUpdater write API that bypasses edit filters.
3. Exercise the preview and real linking in isolated MW 1.43.12 / PHP 8.4,
   including unauthorized access, suppressed revisions, redirects, short titles,
   stale requests, all four relation types and existing child revision identity.
4. Benchmark the actual production search backend, then switch the four render
   buttons and update render/cache contracts deliberately.
5. Define other content-language relation schemas before enabling them.
   Semantic embeddings are not part of this stage.

No schema migration, SMW or Lua dependency is introduced by this feature.
