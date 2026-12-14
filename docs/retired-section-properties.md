# Retirement of redundant semantic section annotations

The 17 explicit-choice form definitions (10 French and 7 English) were migrated
to remove their redundant `property=Rubrique` / `property=Section` parameters.
The site owner confirmed the live migration. The argument renderer no longer
writes either localized property. Native category membership, the sections
field, SEO keywords, all other semantic values and rendered HTML remain unchanged.
The debate renderer already uses native categories.

The earlier lexical inventory detected the redirect `Attribut:Domaine` to
`Attribut:Rubrique`. Verify that no live external/alias consumers remain before
deploying this retirement. The change does not delete the property definitions,
aliases or stored values directly, nor does it request a full rebuild.
Existing semantic data will be updated by ordinary MediaWiki/SMW refresh;
any targeted cleanup must use supported update mechanisms after deployment.

The standalone comparison reconstructs only the exact former values of known
frozen section fixtures after asserting actual absence. The real SMW comparison
uses 51 affected case records extracted from the successful workflow
47716881682, artifact 16015922523, commit e6afc1a8827cd5dd0fc2e91e5aa4f0689ac9ce42.
The original frozen hashes are preserved, including all categories, HTML,
other properties and dependencies. A separate FR/EN integration fixture
checks old stored values disappear on update while native categorylinks remains.
