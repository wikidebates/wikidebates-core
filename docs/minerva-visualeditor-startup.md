# Minerva VisualEditor startup ownership

The farm at `ede8c61fc9889979088e580a4f4321f729ed5eb3`
pins VisualEditor `2776e03e7edfb086897bbfeca9913df6770aeed0`
and VEForAll `87ce2e44c73cf14f2602bec24dcacd30c7d8488c`.
PageForms requests `ext.veforall.main` for actual rich textareas. VEForAll
owns per-field lazy startup, platform initialization, plugin loading and
save integrity. It requests `ext.veforall.core` and
`ext.veforall.core.mobile` on Minerva.

The VisualEditor dependency closure covers six of the seven former
explicit Core preload requests: targetLoader, core, core.mobile, mediawiki,
mwcore and base. The mobileArticleTarget module is outside that closure
and serves full-page mobile article editing; VEForAll creates its own
embedded target. The pinned core.mobile module includes the actual
ve.ui.MobileWindowManager implementation. Remove the redundant Core
preload and the obsolete class alias, rather than moving them to another
global startup function.

The reader's idle-loading policy, menu compatibility code, PageForms
save logic, rich toolbar, and normal VisualEditor full-page editing
are not changed. The extension remains separately pinned, even though
its initialization is integrated with PageForms.

Unit regression: booting any recognized Minerva name on a FormEdit page
with a rich textarea must neither request VE modules nor install a
replacement window manager. Real integration additionally needs a
disposable wiki with the actual PageForms, VEForAll, VisualEditor and
private Minerva skin. Check offscreen fields, first focus, rich toolbar,
source/visual conversion and save. Public upstream Minerva tests are
not proof of the private skin. Do not remove any VEForAll dependency
merely because Core no longer requests it. No latency gain is claimed
until paired browser measurements are available.
