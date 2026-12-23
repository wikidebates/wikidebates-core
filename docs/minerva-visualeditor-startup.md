# Minerva VisualEditor startup ownership

PageFormsWikidebates owns embedded VisualEditor initialization through its integrated provider (Farm #526 and #525). Historical ResourceLoader names remain unchanged. Core no longer preloads article-editor modules or aliases MobileWindowManager. Reader idle preload and menu behavior are unchanged.

The disposable public Minerva browser lab uses Farm d20ffb75996a5514b2e9cfe66c1b12e54e670052 and VisualEditor 5d5d9fd73b6f53be3d618d3c097580bac8905565, without standalone VEForAll. It checks offscreen lazy startup, actual mobile window manager, source/visual conversion and save. Public Minerva does not certify the private skin; separate FR/EN private validation is required before release. No performance gain is claimed.
