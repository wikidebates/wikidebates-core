# Native static help and citation popovers

Existing static help markup uses a wk-help-tooltip wrapper with one direct
wk-help-content child. Use wk-help-icon for the separate icon trigger.
The PHP output enhancement moves safe label markup into a native button,
or adds an accessible help icon without nesting existing interactive links.
Its popovertarget points to the original content, with popover="auto".
No JavaScript tooltip feature or network request is required. Native
click/touch, Enter/Space, Escape and light dismissal are supported. Browsers
without popover support leave the original help content visible. Rich help
is click-activated instead of the previous scripted automatic hover.
Malformed or nested legacy markup is left readable.

Plain edit, keyword and rename tooltips are transferred by the server to
the final anchor title and data-tooltip attributes, preserving the original
MediaWiki link and making icon-only controls accessible. This happens at the
complete output HTML boundary to support old ParserOutput and form content,
without changing wiki source, link tracking, parser contracts or SQL reads.
Reference popovers in Vector use the existing reference-text element as the
native panel: no duplicate bibliography, and a visible reference list when
closed. The old citation anchor remains as fallback and is used by Minerva.
Reader fragments receive the same PHP enhancement before cache publication;
old fragment files are converted when read, without purge. The shared
reader's ID scoping keeps copied cached fragments and swipe previews distinct.

A lightweight CSS-only ResourceLoader module is loaded by the supported
skins. The three dedicated scripted modules are retired. Full HTML files
already cached before deployment can retain their older presentation until
normal refresh; old links and help text remain usable without those scripts.
The remaining SMW error/help markers are not assumed to be static native help:
source migration of actual wiki templates and forms requires a separate
inventory/verification. Dynamic map, Wikipedia and internal-link previews
remain untouched.

The server uses MediaWiki's Remex tokenizer on already sanitized HTML only
when candidate markers exist. Byte-range edits preserve unrelated content,
including JSON-LD. No external link or arbitrary HTML input is introduced.
The real MediaWiki and browser regression tests cover title attributes,
preservation of links and text, fallback, shared citation targets, keyboard
activation and dismissal, and fragment ID isolation.

## Replacement of SMW's #info function

Use `{{#wkinfo:Help with [[a link]]|note}}` in both content languages.
It accepts the historical `message`, `icon` (info, note, warning, error),
`max-width` and `theme` (square-border, square-border-light) parameters.
The message is processed by the ordinary wikitext parser; it is not raw trusted
HTML. No semantic query, additional parser pass, cache-expiry override or
tooltip script is necessary. Icon/theme appearances use the native help CSS;
the default placement is the existing centered native popover, not SMW's
exact Tippy geometry.

With SemanticMediaWiki still loaded, the original #info/#infos handler is
untouched and #wkinfo can be adopted independently. Once SMW is disabled,
Core registers the original FR/EN alias as a compatibility entry point to
the new implementation so old forms and historical source still render.
Explicitly migrate editable wiki source to #wkinfo when reviewing the forms.
Do not globally replace arbitrary strings, validation/error highlighters or
protected historical revisions. No production source edits are included here.

The existing form module scopes native help IDs only when PageForms clones
a repeatable instance (PageForms removes copied span/div IDs), plus one
initial catch-up for a clone made before the module loaded. It is not a
tooltip engine. The browser handles opening and closing without SMW or JS
event handlers for help. Initial complete form markup already has unique IDs
from the PHP output pass.

The retired SMW-specific loader can be deleted at cutover after confirming
the actual FR/EN form sources and old cached help remain usable. Do not
remove the legacy loader while unconverted forms still use SMW #info.
