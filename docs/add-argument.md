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

It has a single Continue action and progressively enhanced title search
(700 ms debounce, 6 characters, 2 words, cancellation, maximum 5 immediately
visible results), with a native GET fallback. Exact matches are
checked independently of the search index, including bounded redirects. Lexical
candidates are restricted to the argument category and literal Argument template.
Production FR/EN reports confirmed CirrusSearch. REL1_43 does not implement
searchTitle(); its searchText() returns a Status-wrapped result set. Use its
native full-text category filter, a bounded OR query of literal significant
words, and title-overlap ranking of up to 30 candidates. Normalize accents and
conservative plural variants for ranking. Reject multiword candidates unless
at least two significant terms and at least half the query terms match;
require a Dice score of at least 0.35, except for complete containment of a
short query of two or three significant terms. Only then perform category and revision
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
not the default search path. The production comparison (four complete claims
per language, two runs per claim) found no errors in either strategy. The
single-query approach was faster in 12 of 16 comparisons, with mean totals
of 56.1 ms FR / 45.5 ms EN versus 64.3 ms FR / 46.7 ms EN for two queries.
Global medians were 39.4 ms versus 56.0 ms. Both strategies produced useful
and weak candidates; title anchors sometimes lost a relevant reformulation.
Retain one query and the existing conservative PHP ranking. The experiment
remains diagnostic only. This measures search, scoring and candidate checks,
not full API/HTTP latency or recall against a labelled corpus.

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
constraint across all editing and page-move paths. The actual HTTP regression
with SQL-backed cache and sessions exposed a pending SqlBagOStuff CAS write
before getScopedLockAndFlush. After validating the registered session and
CSRF token, the outer attachment POST now ends any pending infrastructure
transaction through LBFactory before acquiring the lock and reading the graph.
The native page edit still runs afterwards, under the same cooperative lock
and the ordinary edit pipeline. This entry point must not be used as a nested
transaction helper. No new database tables.

## Creation handoff

The Continue button checks the final title on the primary; an unreviewed title
also gets its first duplicate search before opening a form. If similar arguments
are found, the contributor can select one or explicitly continue creating.
The form includes a fixed creation intent so Enter and Continue behave alike.
Without JavaScript, the first native GET searches and shows newly found
suggestions, or redirects to FormEdit when none are found. The button must
remain usable without JavaScript after an exact match or invalid title so
the contributor can edit the input; the server still refuses blocked titles.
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

## Validation and release

The 23 checks on 69ba476 succeeded, including real fork FormEdit dispatch,
direct renderer links and attachment regression tests. The additional
tests/argumentHttp/ lab uses genuine loopback HTTP, two independent login
sessions, JSON formatversion=2, Vector and Minerva, the actual PageForms
form fields, preview/save, CSRF and a stale creation interleaving. Its database
and caches are disposable; it neither connects to production nor attempts
to represent the production Elasticsearch index. It does not establish
transactional protection against arbitrary simultaneous ordinary wiki edits.

Before merge/rollout, validate the new HTTP checks and the synchronized main
branch. After deployment, smoke-test the FR/EN UI with an authorized account
and monitor actual API latency, production graph syntax and edit failures.
Do not globally purge existing page caches. Other languages retain the
existing workflow until their schemas are verified. Semantic retrieval is
a separate improvement, not a prerequisite for this lexical first release.

No schema migration, SMW or Lua dependency is introduced. PageForms remains
the existing creation form provider, not a new extension dependency.

## Interface

The special page uses a scoped ResourceLoader stylesheet loaded separately from
JavaScript, a linked parent context, a labeled title field, status panels and
identity-bound candidate actions. Native skin color tokens support light and
dark modes. The result states and markup agree between server rendering and
live updates, including invalid titles. Short unsearched titles do not display a status. The GET form and separate
CSRF-protected POST form still work without JavaScript. No search algorithm,
transaction, attachment or creation logic is changed.

The layout uses the installed MediaWiki 1.43 PHP OOUI ButtonInputWidget
and TextInputWidget, matching the MovePage confirmation, with square
controls and native styles (no OOUI JavaScript dependency added).
The localized visible heading is separate from the special-page alias.
The editorial title note, parent context and numbered recommendations
appear in that order. The inert server-rendered candidate-button template
is cloned for live results, keeping the native markup in one place. Candidate links open a new tab
with an accessible label. There is no separate Search button. With JavaScript,
Continue on an unreviewed title bypasses the minimum length and debounce,
reuses a matching in-flight request or a fresh cached result, and automatically
hands off only when no candidates are found. Newly found suggestions stay on
the page until an explicit second Continue. A failed API search falls back
to the server GET, not a bypass of the exact-title checks. A changed title,
attachment or IME composition cancels a queued handoff; old responses cannot
navigate. A reviewed result uses the native GET immediately. Creation and
attachment still use separate GET and POST forms. Trim-equivalent input
events preserve the existing result and controls. A previously cached title
renders without another debounce.

The focused editorial layout opts in through an OutputPage body class and
page-local CSS targeting the native Vector/Minerva title and action wrappers.
It preserves the real H1, the appearance and site menus, native required-field
validation and an accessible input label; no skin fork or global JS is needed.
The title note and separate context box are replaced by one future-tense parent
banner using the ArgumentRenderer header classes and relation icons. The three
recommendations remain unchanged. Back is the only bottom navigation link,
aligned to the start of the editor, with a 1rem margin above it and no
dividing line. The automatic suggestion help paragraph is removed entirely;
the accessible input label and live search status remain. On desktop the
title field and Continue share a contiguous row, with equal 36px minimum
heights and an intrinsic button width. Their combined width matches the
46rem maximum-width editor, parent banner and all result rows. On narrow
screens the controls stack without a gap, each at full width and with at
least 44px touch height. The primary action stays in the same position
when suggestions appear or disappear. The handoff always uses the localized
Continue label and native primary progressive OOUI flags, even with similar
candidates. JavaScript disables it for exact, occupied or invalid titles;
native submissions without JavaScript are checked on the server.
The UI shows a single search message only when useful and starts loading
feedback when the request begins. Short titles are searched on Continue;
the server-side exact and creation checks are retained.

The production Vector skin adds horizontal padding and a background to the
native titlebar. Keep that wrapper full width and constrain the actual H1
instead; otherwise its text is inset from the editor even when the wrapper
has the correct width. Replace the skin's decorative titlebar line with a
single editor-width H1 separator. Both the associated input label and the
live status use the local screen-reader-only utility, independent of which
accessibility CSS the skin loads. Browser regression fixtures include the
shared skin padding and assert actual H1 coordinates and visually clipped,
still accessible text, rather than assuming a bare header or injecting a
fake utility class. A hard refresh may be needed after deployment because
public ResourceLoader styles are served through unversioned batch URLs.

## Expanded hybrid retrieval and progressive disclosure

The existing E5 socket request still asks for ten hits, with the same FR 0.90
and EN 0.88 defaults, timeout, model and index. Validate up to ten semantic hits
on the primary using current page/revision identity and permissions. Keep up
to five lexical hits. Merge with the existing semantic/lexical interleaving
for the first five slots, then consume the remaining candidates; deduplicate by
page ID and prefer the primary-validated item on overlap. No new query, model,
process or storage is needed.

The first successive E5 score drop of at least 0.02 ends the priority prefix
of validated semantic hits. Union this prefix with the lexical hits, then take
up to five eligible items in the original hybrid order. Other validated hits
remain accessible, not discarded. No score is invented for lexical-only hits.
The API keeps the existing similar array (at most five priority candidates)
and adds additionalSimilar only when there are secondary candidates (total at
most 15). Both lists expose only validated title, URL and revision-bound
selection. Exact/occupied/invalid lookups, lexical-only or unavailable-service
fallback, cacheability and creation/attachment checks are unchanged.

Server GET and live API rendering use the same list markup and native closed
HTML details/summary disclosure, including localized counts, keyboard focus,
mobile layout and the same POST attachment controls. Opening the disclosure
is local, does not search or alter the selected revision, and needs no JS.
The existing debounce, cancellation and cache apply to both lists. A changed
query clears both lists; whitespace-only edits preserve the existing controls.

The maintenance benchmark retains items as the visible list (compatible with
the historical five-result evaluator) and records additional_items separately
so accessible recall is not confused with visible recall. The earlier expanded
100-query experiment measured 48/50 known targets accessible versus 46/50, with
no observed hybrid latency degradation. Its score-gap simulation was based on
recomputed scores (including lexical-only titles) and is not an independent
validation of this implementation. Do not equate accessibility with visibility.
NLI is not part of this phase.

The disclosure is styled as a full-width neutral control, aligned with the
candidate rows. Keep a 0.75rem gap above the secondary group. Its chevron reflects
the native open state; use skin-aware colors and at least 44px touch height
on mobile. Secondary candidates use regular-weight titles and
more compact rows, without reducing link contrast, text size or touch targets.
Reduce vertical padding of both candidate groups by two pixels per side on
desktop only; use a subtle skin-aware neutral background on pointer hover or
keyboard focus within a row. Do not turn the row into a separate action.
No extra script, message or network request is needed. Browser tests assert
actual spacing and alignment, the borderless navigation gap in idle and
result states, light/dark colors, secondary emphasis, the chevron state and
keyboard/pointer interaction. A stale
unversioned ResourceLoader stylesheet can still show the old native summary;
check a fresh browser session after updating before changing global CSS.

## Editorial title punctuation

New argument titles omit one removable final full stop before similarity and
exact-title checks. A shared JSON end-of-title pattern preserves common FR/EN
abbreviations (including etc., initials and dotted acronyms), ellipses and
ambiguous endings. Other punctuation is untouched. The live search uses the
normalized query without rewriting the contributor's field during typing.
Continue corrects the field and exposes a localized, non-blocking status;
a verified correction notice also appears in the destination FormEdit. The
native GET path performs the same normalization without JavaScript.

Canonical title checks still read the primary. If the corrected spelling is
missing, also check the historical spelling with a removable full stop. An
existing argument retains its literal page and revision identity in Reuse;
when both spellings exist the canonical spelling wins. Existing redirects,
attachment identities, ordinary edits and recovery URLs are not renamed.
An already-open marked creation form cannot silently submit to a different
target after deployment. No existing title is changed in bulk.

The native MovePage POST applies the same rule to a new main-namespace
name of a verified Argument or Debate root page. Native move permissions and
identity are unchanged. A correction that would target an existing page or
make no change is stopped with a localized explanation, never an implicit
overwrite. Unrelated pages, API moves and existing-page edits are left alone.
The argument renderer's existing punctuation warning uses the same policy,
so legitimate abbreviations are no longer reported as erroneous final points.

For direct PageForms creation with an explicit target, a readable form whose
first literal for-template declaration is Argument or Debate is eligible. A
missing dotted title redirects to the corrected creation form with the notice;
request-scoped guards retain the corrected target and refuse a stale creation
or collision. A form without an explicit target (a generated page-name
formula) is deliberately not rewritten: its actual production entry point
must be verified separately. Submitting a pre-deployment uncorrected form is
not silently retargeted. Raw action=edit and bulk bot/import paths are not
rewritten by this human-facing convention.

## Short-title recall and renamed titles (Core #585)

The actual FR page 40074 was renamed to a title with very different words.
The full old title resolved through redirect 40107, but a three-word start
and its ellipsis variant missed it entirely. A current-title prefix could
also be hidden by stronger semantic scores. Missing is not evidence that a
partially entered title is an original argument.

Reuse PageTitleSuggestions for a bounded literal prefix lookup of current
argument titles and verified direct aliases; ignore a trailing ellipsis for
this lookup only. Supplement short inputs with a bounded Cirrus title-word
intersection; recheck all significant words on the actual title and validate
current literal argument identity and permissions. The strongest validated textual match is immediately visible first. The
remaining slots keep the original three semantic / two lexical interleaving
when both sources supply eligible hits; up to five literal matches remain
accessible along with all previous lexical and semantic candidates. The
same behavior applies to an almost-complete literal prefix. Semantic thresholds,
score gap, exact-title handling, attachment and creation guards are unchanged.
