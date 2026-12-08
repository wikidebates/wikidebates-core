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

## SMW removal cutover (requires farm PR #514)

PageFormsWikidebates owns the explicit #pfinfo/#wkinfo parser function and
legacy FR/EN #info aliases after SMW is unloaded. Its independent final HTML
enhancer and CSS preserve the existing reader popover ID-scoping contract.
The fragment service delegates pending PageForms help to it on fresh and
old cached fragments without changing the cache version or purging files.

This cleanup removes the former SMW-specific ResourceLoader module, scan
selector and form initialization. Do not merge/deploy this candidate until
the corresponding PageForms change is installed, actual FR/EN source is
checked, and SMW is disabled (or all active legacy help migrated). Old full
HTML already containing SMW highlighter data is NOT converted from arbitrary
encoded HTML; allow the normal cache refresh or use reviewed migration
operations. No general SMW error/validation rendering is emulated. Never
purge the wiki just to force this change. Preserve unrelated form and graph
work.
