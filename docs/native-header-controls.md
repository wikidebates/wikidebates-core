# Native header controls (first stage, opt-in)

The existing static tooltip tokenizer can optionally collect the exact source ranges of the three already rendered native header controls: rename, subject, and categories. The final skin template-data adapter consumes those ranges only after its own target fields exist. The body source is removed only after successful placement, and duplicate/ambiguous markers or unsupported markup retain the old source. No second tokenization, parser hook, save hook, SQL, external form lookup, new link generation or change to cache policies.

The public skin capability method `wikidebatesNativeHeaderControls(): bool` is required. Existing skin versions do not opt in. A participating skin calls `NativeHeaderControls::apply($data, $this->getOutput(), $this->getSkinName())` after assembling its complete Mustache data. This first stage deliberately preserves headerButtons.js, language editor, full Minerva edit action, H2 edit links and existing fallback for old caches. The final layout inserts into H1, Vector subtitle / Minerva tagline, and last normal category. It does not change stored title, SEO title, page HTML in ParserCache, fragment parsing, or any section container. Source extraction is limited to native debate/argument output with the already available metadata, in ordinary article views.

Core integration tests verify exact output and source ranges, placement/idempotence, missing target and duplicate fallback, and unchanged section HTML. No private skin or production change is included here. Actual coordinated skin opt-in, authenticated/anonymous visibility, cache validation, and migration of menus/full edit actions must be completed and tested separately before retiring client modules.

## Minerva H2 section editors

The private skin's legacy CSS hides the pencil in collapsed sections. The
opted-in native mobile output now moves the existing editor outside the
.mw-headline toggle label but inside its H2, keeping the immediate
SECTION sibling and all heading IDs. The exact MobileFrontend interim
onclick is guarded against real links; the actual runtime already does
that. The skin's narrowly scoped CSS makes native editors available in
both states. No parser or saved markup change; no second tokenizer. Older
unopted/cached HTML retains the historical CSS behavior. Unsupported or
ambiguous headings retain the existing fallback.

## Native menus and full form pencil

The original language marker is consumed only by a real Vector language
dropdown slot or the authenticated Minerva overflow menu. The existing
URL and accessible title are retained. The private Minerva template data
also explicitly opts into the main pencil adaptation. Only an existing
edit entry is replaced, never viewsource or an anonymous login action.
The form route uses MediaWiki's FormEdit alias and the confirmed FR/EN
full-form names (Débat/Debate, Argument, configured user-page form).
Use a distinct ID wk-ca-form-edit so MobileFrontend cannot append
section=0 or intercept the real PageForms navigation. The old overflow
wikicode action keeps its destination; only its icon changes.
The legacy JS recognizes native full edit and does not wait for the old
pencil. No new parser/save hooks, SQL lookup or cache policy.

Fully placed output receives a final H1 data-wk-native-header-ready marker.
Only those pages skip loading the legacy headerButtons ResourceLoader module.
Older full-page files, missing destinations and partially migrated pages
retain the old JS; no forced invalidation. The Minerva readiness marker
also requires an actual native full-form toolbar entry. The marker is
request-local template data, never persisted in ParserOutput or wikitext.
