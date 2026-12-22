# Wikidebates — DebatePHP 0.8.0

Wikidebates intègre les moteurs natifs Débat et Argument de DebatePHP 0.8.0,
tout en conservant les interfaces de lecture, contributions récentes, liens
parentaux et hooks d’authentification existants.

La cible est **MediaWiki 1.43.x**, avec PHP 8.1 ou supérieur. Le manifeste reprend
la borne supérieure du paquet 0.8 ; MediaWiki 1.44 n’est pas annoncé compatible
sans validation de ses API internes.

## Chargement et dépendances

Un seul chargement enregistre `#debate:render`, `#argument:render` et
`#recentdebatechanges` :

```php
wfLoadExtension( 'Wikidebates' );
```

Ne pas charger en plus le paquet autonome DebatePHP. Le composant `debatephp/`
n’a pas de manifeste indépendant. Les trois moteurs Argument, Debate et
ArgumentMap sont exclusivement natifs. Aucun interpréteur ni adaptateur
d’exécution Lua n’est requis. Sur les wikis historiques FR/EN, Wikidebates
conserve la lecture des révisions archivées sans exécuter leur source.
Voir [le gestionnaire de contenu historique](docs/lua-archive.md).

| Fonction tierce | Extensions nécessaires à cette fonction |
| --- | --- |
| Relations, navigation, métadonnées et portails | Lecteurs SQL et PHP natifs de Wikidebates |
| Formulaires et boutons `#autoedit` | Page Forms |
| Descriptions | ShortDescription |
| Métadonnées SEO | WikiSEO |
| Variables partagées | Variables |

Le chargement unique ne remplace pas les extensions fonctionnelles du site.
Le profil de production FR/EN utilise MediaWiki 1.43 et PHP 8.4, sans Semantic
MediaWiki (SMW) ni Semantic Result Formats (SRF). Ces extensions sont retirées :
ne pas les installer, les charger ou les réintroduire dans les tests actifs.
Les lecteurs du graphe SQL conservent leurs contrôles de certification,
de visibilité et de fraîcheur. Une lecture non certifiée ne doit pas être
présentée comme complète. La recherche sémantique E5 est indépendante de SMW
et reste utilisée. Voir [le contrat CI natif](docs/native-ci-after-smw.md).

## Configuration

| Paramètre historique | Défaut | Rôle |
| --- | --- | --- |
| `$wgDebatePHPProfiling` | `false` | Durées et compteurs, canal privé `DebatePHP` |
| `$wgDebatePHPDiagnostics` | `false` | Erreurs d’intégration sans leurs valeurs sensibles |

Le moteur PHP construit directement les liens de navigation et les scripts
JSON-LD non exécutables. Wikidebates ne déclare plus le hook `htmltag` et
n'hérite plus de `$wgHTMLTagsAttributes`. Les anciens usages de cette balise
présents dans les pages wiki doivent être vérifiés et migrés avant de désactiver
HTML Tags sur le serveur (voir `docs/html-tags-retirement.md`).

`ArgumentRenderer`, `DebateRenderer` et `ArgumentMap` sont les trois moteurs
PHP canoniques. Argument et Debate utilisent la mémorisation
des traductions limitée au rendu. Le paramètre historique `$wgDebatePHPMode`
n’est plus utilisé et peut être retiré de la configuration locale après déploiement.
Le JSON-LD conserve ses valeurs et protège les
fermetures de script, sans réinterpréter ses chaînes comme du wiki.

Le profilage fournit `preprocess_executed`, `preprocess_cache_hits`,
`native_cache_hits` et `literal_fields`, ainsi que les durées par origine.
Il compte les entrées supplémentaires déclenchées par DebatePHP après cache,
pas le développement initial des paramètres par MediaWiki. Un zéro est explicite.
Les durées imbriquées ne doivent pas être additionnées.

## Cache sémantique historique

Cette section décrit uniquement le retrait de l'ancien suivi des dépendances SMW.
Les caches HTML et Lecture restent soumis aux garanties natives de visibilité,
d'identité, de conservation et de fraîcheur du graphe SQL. Les décisions actives
sont suivies dans [Core #398](https://github.com/wikidebates/wikidebates-core/issues/398).
Ne pas réactiver les anciens mécanismes de purge SMW.
L'ancien registre de révisions et le validateur de dépendances SMW ont été retirés ;
les anciennes études de `docs/smw-semantic-*` restent des documents historiques.
La commande `CheckSemanticCache` constate désormais le retrait, et
`InspectSemanticPurgeQueue` reste disponible en lecture seule. La commande
`AuditSemanticCacheSources` conserve ses diagnostics de sources.
`MeasureSemanticCacheGuard` et les tests de l'ancien pilote sont consultables
dans l'historique Git, mais ne s'exécutent plus sur la branche actuelle.

L'ancien type de job `wikidebatesSemanticCachePurge` est toujours enregistré :
il peut être acquitté sans invalider de cache. Les anciens journaux de préparation
de schéma 3 restent lisibles pour inspection avec
`inspectCachePreparationQueue --summary --json`, mais ne déclenchent plus
de préparation via la file, ne sont plus acquittés et ne peuvent plus être
créés ou réactivés par l'extension. Seule une révision strictement
plus récente peut les remplacer normalement. Les anciens outils de récupération
et les quatre paramètres du pilote ont été retirés. Vérifier l'absence de
processus de l'ancien pilote avant le déploiement ; ne supprimer manuellement
aucun journal et ne réactiver aucune purge de dépendances.
Les diagnostics historiques restent consultables dans Git. Aucune table ni
donnée de production n'est supprimée.

## Tests

Le contrôle de compilation couvre tous les fichiers PHP suivis par Git,
y compris MinervaFileCache, les archives de contenu, les outils et les tests.
Il échoue aussi lorsqu'une dépréciation est émise alors que `php -l` retourne
zéro. La CI le lance sous PHP 8.3 et 8.4 ; les tests d'intégration restent
nécessaires pour les dépréciations et erreurs qui ne se produisent qu'à l'exécution.

```sh
bash tests/checkPhpLint.sh
```

Sans MediaWiki, y compris les tests amont isolés dans des processus séparés :

```sh
php tests/run.php
```

Avec un checkout MediaWiki 1.43 et son `vendor/` correspondant :

```sh
MW_INSTALL_PATH=/path/to/mediawiki-1.43 php tests/mediawiki.php
WD_TEST_EXTENSIONS=PageForms,ShortDescription,WikiSEO,Variables MW_INSTALL_PATH=/path/to/mediawiki-1.43 php tests/mediawiki.php
WD_TEST_EXTENSIONS=Scribunto,PageForms,ShortDescription,WikiSEO,Variables MW_INSTALL_PATH=/path/to/mediawiki-1.43 php tests/mediawiki.php
```

Le banc utilise `MW_CONFIG_CALLBACK` et une base SQLite temporaire supprimée en
fin d’exécution. Il ne lit ni n’écrit `LocalSettings.php` et n’utilise aucune base
existante. PDO SQLite et les extensions PHP normales de MediaWiki sont requis.
Sans `WD_TEST_EXTENSIONS`, il vérifie que seule Wikidebates est chargée.

Pour le corpus complet de rendu et les projections natives, utiliser le
laboratoire jetable configuré par
[`native-fullstack-modern.yml`](.github/workflows/native-fullstack-modern.yml),
avec les dépendances épinglées par ce workflow (MediaWiki 1.43 / PHP 8.4).
Avec ces dépendances déjà installées :

```sh
MW_INSTALL_PATH=/path/to/mediawiki-1.43 php tests/fullstackNative.php
MW_INSTALL_PATH=/path/to/mediawiki-1.43 php tests/fullstackDebatePortalNative.php fr
MW_INSTALL_PATH=/path/to/mediawiki-1.43 php tests/fullstackDebatePortalNative.php en
MW_INSTALL_PATH=/path/to/mediawiki-1.43 php tests/metadataIndexMediaWiki.php fr
MW_INSTALL_PATH=/path/to/mediawiki-1.43 php tests/metadataIndexMediaWiki.php en
```

Le corpus de 144 rendus reste testé ; la carte d'arguments, les transactions
PageForms FR/EN et le graphe SQL certifié disposent de workflows natifs séparés.
Voir [le périmètre et les références CI actuels](docs/native-ci-after-smw.md).
Les rapports anciens avec SMW, SRF, Lua et snapshots du store restent des
archives de migration, non des instructions d'installation actuelles.

La phase d'optimisation native et de fiabilisation SQL de la PR #3 est documentée
dans [son rapport dédié](docs/native-php-optimizations.md), avec les comparaisons
avant/après sous PHP 8.3 et les variantes SQLite/MariaDB isolées.
La [suite en six points](docs/native-php-followup.md) détaille les parcours
sans copie, le FIFO natif, la préparation commune et la réduction des captures.
Les [cinq optimisations complémentaires](docs/native-php-further-optimizations.md)
traitent les clés SMW, les fragments HTML, le JSON-LD, les records natifs et le
budget du cache CSV, avec leurs mesures et compromis.
La [suite sur les lectures natives](docs/native-php-read-optimizations.md)
réduit les replis SMW prouvés inutiles et les allocations HTML, CSV et JSON-LD,
avec les comparaisons fonctionnelles et les mesures par scénario.
La [sélection mesurée des optimisations restantes](docs/native-php-measured-optimizations.md)
présente les parcours fusionnés, les titres natifs et les essais de cache,
avec les compromis de temps et de mémoire. Le [plafond des références a été retiré](docs/native-php-reference-cache.md) ; le cache existant est conservé.

Le PHP de `debatephp/src/` est désormais la source de référence des deux moteurs.
Les générateurs historiques et leurs tests propres sont archivés dans Git ;
voir [la méthode de migration native](debatephp/docs/native-php-migration-baseline.md).
Le contrôle PHP natif utilise des contrats figés, sans extraire de version historique
ni régénérer les références. Les comparaisons avec les moteurs historiques sont
archivées dans Git. Les benchmarks actifs comparent exclusivement du PHP natif.
Les tests de rendu Argument, de texte et de traduction ne nécessitent plus Lua
ni `lupa` :

```sh
python3 debatephp/tests/checkNativeCorpus.py
python3 debatephp/tests/argument_contract.py php
python3 debatephp/tests/serialized_contract.py php
python3 debatephp/tests/i18n_contract.py php
```

Voir [le contrat Argument](docs/argument-native-contract.md) et
[les contrats de texte et de traduction](docs/native-text-contracts.md).

La comparaison historique, les mesures et leurs commandes de reproduction sont
détaillées dans [le bilan de migration](docs/debatephp-upgrade.md). Les doubles
sémantiques et outils de test ne sont jamais chargés par le manifeste.

## Traductions, outils et provenance

Les textes affichés sont centralisés dans `i18n/en.json`, `i18n/fr.json` et
documentés dans `i18n/qqq.json`. PHP et JavaScript utilisent les messages
MediaWiki. Les identifiants du wiki sont séparés dans
`resources/wiki-names.json` et restent indépendants de la langue du visiteur.
`debatephp/resources/I18nData.php` reconstruit le format de données attendu par
les tests et benchmarks PHP. Les catalogues JSON sont les seules sources
éditables ; les anciennes sources Lua et les outils d’import sont archivés
dans Git.

Voir [l’organisation et le bilan de migration i18n](docs/i18n-harmonization.md).

```sh
php tools/buildI18n.php --check
python3 tests/checkI18n.py
node tests/i18n.js
MW_INSTALL_PATH=/path/to/mediawiki-1.43 php tests/mediawikiI18n.php
```

Les anciens oracles et commandes d’import ne sont plus présents dans `main`.
Pour reproduire les mesures historiques, utiliser le [commit archivé](https://github.com/wikidebates/wikidebates-core/tree/3e2d4fa7d83fbe3476696c7fdd65ca50cbd6cd49) (ou le commit indiqué par le rapport correspondant).
Les références figées et les vérifications Schema.org restent actives.

Voir les [empreintes recalculées](debatephp/UPSTREAM.json), la
[notice conservée](debatephp/NOTICE) et la [licence GPLv3](debatephp/LICENSE).
La distribution combinée est GPL-3.0-or-later ; les sources Wikidebates
préexistantes conservent leur licence MIT. Les snapshots conservent leurs
licences et attributions. Les révisions historiques sont maintenant conservées
dans `debatephp/tests/fixtures/revisions.json`.

## Optimisations de lecture et des formulaires

Le partage des requêtes, le cache des modifications récentes et les commandes
de mise à jour serveur sont décrits dans
[la note sur les optimisations](docs/optimisations-lecture-formulaires.md).

L'[étude des caches de lecture](docs/reading-cache-study.md) décrit les clés
partagées entre réponses et extraits, les mesures locales facultatives et la
comparaison avant/après dans Chromium. Les extraits restent conservés sans
limite ; les plafonds éventuels sont seulement simulés hors du parcours de lecture.

L'[étude des transferts d'arguments](docs/argument-transfer-study.md) compare les
volumes gzip sur les deux wikis et examine les chemins du parser cache MediaWiki.
Elle conserve la requête de lecture actuelle ; aucune API d'extraits n'est activée.

L'[étude du cache fichier Minerva](docs/minerva-file-cache-study.md) fournit un
prototype isolé, ses mesures avec parser cache chaud et les tests d'invalidation.
Ce prototype n'est pas chargé par l'extension et n'active aucun cache sur le site.

L'extension autonome [MinervaFileCache](extensions/MinervaFileCache/README.md)
fournit l'intégration installable séparément pour MediaWiki 1.43 et MobileFrontend.
Son activation couvre toutes les vues mobiles éligibles, avec un stockage distinct
du cache desktop ; la notice donne les réglages et la procédure de désactivation.

Le [cache d'extraits du mode lecture](docs/reading-fragment-cache.md) est intégré
à Wikidebates et actif par défaut. Il prépare le HTML utile, partage sa réponse
entre ordinateur et téléphone, navigation, préchargement et aperçus. En cas
d’absence, il réutilise d’abord les fichiers Vector, puis Minerva, avant le rendu
MediaWiki. La notice décrit les durées, les invalidations et la commande quotidienne.

## Maintenance des titres affichés

Le [lanceur permanent de suppression des titres redondants](docs/redundant-displayed-title-migration.md) documente le recensement, la prévisualisation, l'exécution native par Wikirobot et la reprise sur preuves durables.
