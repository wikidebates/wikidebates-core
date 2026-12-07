# Native help tooltips (migration candidate)

Use `wk-help-tooltip` with exactly one direct `wk-help-content` child.
For notes and empty icon-only triggers also add `wk-help-icon`. Preserve
all visible help text, images and links. The lazy feature creates a real
button, keeps the original DOM content, and supports pointer hover,
click/touch, Enter/Space and Escape. It uses a browser popover where
supported and a bounded fixed-position panel otherwise. With JS disabled,
malformed or unsupported markup, the original content remains visible.

The FR/EN audit found three templates (Note, parameter help, help banner)
and three forms (quotes, justifications, objections) per wiki that use
the historical SMW help markup. Their revisions must be checked before
source migration. No wiki sources or configuration are changed here.
Keep the legacy SMW tooltip loader during coexistence for old parser
outputs and actual SMW error markers; the new help markup never invokes
it. Remove the legacy loader and obsolete CSS only after the remaining
consumers and cached outputs are accounted for. Do not remove SMW yet.

The DOM test and existing disposable FR/EN Vector/Minerva HTTP lab test
the new implementation without SMW. Actual wiki template migration and
visual review on the live skins are a later release gate.
