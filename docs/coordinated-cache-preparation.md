# Préparation coordonnée des caches HTML anonymes

L'architecture vise trois caches distincts, sans durée maximale implicite : le HTML Vector natif, le HTML mobile MinervaFileCache et les fragments de lecture Wikidebates. Les consultations anonymes peuvent remplir leurs caches indépendamment du cron.

## Consultation et préparation anticipée

- Lors d'une consultation, Vector et Minerva continuent à créer leur propre fichier sur une absence admissible. Le fragment Lecture recherche son propre cache, puis un fichier Vector valide, puis Minerva, et utilise en dernier recours le parseur MediaWiki. **Ne pas supprimer ce fallback utilisateur.**
- Lors d'un préchauffage Lecture, le parseur n'est **pas** utilisé pour construire artificiellement un fragment si aucun HTML complet valide et exploitable n'existe. Le résultat `deferred-no-html` reporte cette préparation sans bloquer les autres pages.
- La préparation coordonnée depuis la file suit l'ordre **Vector → Minerva → Lecture**, avec vérifications de révision et d'accès anonyme entre les phases.
- Chaque cache reste responsable de sa propre validation. Vector annonce `REUSED` si son fichier est valide ; Minerva annonce `HIT` sur son HTTP de préchauffage ; Lecture annonce `already-valid`. Ces résultats ne signifient pas que les autres caches de la page sont valides.
- Les fichiers ne doivent pas être renouvelés en raison d'une modification SMW indirecte. Les invalidations directes et les contrôles de confidentialité demeurent nécessaires.

## Périmètre des trois caches et catégories localisées

- **Lecture** prépare uniquement les pages non redirigées de l'espace principal
  qui sont membres **directs** de la catégorie des arguments.
  L'identifiant `categorylinks.cl_to` provient du message dédié
  `wikidebates-reading-argument-category` dans la langue **du contenu** du wiki,
  sans préfixe de namespace. L'ancien paramètre de configuration
  `WikidebatesReadingArgumentCategory` reste prioritaire s'il est renseigné,
  afin de prendre en charge les noms de catégorie personnalisés.
  Ne pas confondre ce nom de catégorie avec le libellé d'interface « Arguments ».
- Le coordinateur vérifie cette appartenance sur la base primaire via la table
  indexée `categorylinks` avant de lancer l'étape Lecture. Les autres pages
  renvoient `not-an-argument` **sans nouveau sous-processus PHP**. Les
  contrôles de révision et de visibilité continuent avant et après la phase.
- Lors d'une visite anonyme avec un véritable rendu de page, l'extraction
  opportuniste ne se déclenche que pour une page de l'espace principal dont le
  `ParserOutput::getCategoryNames()` contient la catégorie des arguments.
  Cela évite à la fois une nouvelle requête SQL et une analyse DOM inutile des
  pages de débats, de projet, de catégorie et des messages MediaWiki.
- **MinervaFileCache** n'est pas limité à l'espace principal : les pages de
  projet, d'aide, de catégories, de discussion et de descriptions de fichiers
  peuvent être préparées. Chaque réponse reste soumise aux vérifications
  publiques, aux permissions, aux en-têtes (y compris Set-Cookie) et à la
  cacheabilité de MediaWiki. Un BYPASS justifié **ne crée aucun fichier**.
- **Vector natif** couvre les pages et actions admises par
  `HTMLFileCache::useFileCache` et `Article::isFileCacheable`, pas
  exclusivement l'espace principal. En revanche, notre commande de
  préchauffage Vector conserve volontairement la sélection des espaces de
  contenu ; elle possède déjà l'option ciblée `--all` pour examiner des
  espaces non contenus dans cette sélection en respectant les règles natives.
  Son extension au préchauffage automatique des catégories requiert une
  validation explicite de l'invalidation des listes de membres, car le cache
  fichier natif ne couvre pas nécessairement ces dépendances indirectes.

## File des éditions directes

`WikidebatesCachePreparationDirectory` est désactivé par défaut. Pour l'activer, choisir un répertoire privé (`0700`) hors de l'arborescence web. Le chemin doit être vérifié sur le serveur. Une modification de `LocalSettings.php` peut aussi faire évoluer `CacheEpoch`.

Aperçu, sans création de cache :

```sh
php maintenance/run.php Wikidebates:preparePendingCaches --wiki=fr --limit=10 --json
php maintenance/run.php Wikidebates:preparePendingCaches --wiki=en --limit=10 --json
```

Après validation du déploiement et sur un lot restreint :

```sh
php maintenance/run.php Wikidebates:preparePendingCaches --wiki=fr --limit=3 --max-seconds=600 --execute --json
```

La commande contrôle la visibilité sur la base primaire, utilise un verrou exclusif par wiki et conserve une entrée si la révision a changé pendant la préparation. Une erreur de stockage ou HTTP arrête le lot.

## Parcours quotidien des pages historiques

La commande `Wikidebates:prepareDailyCaches` réutilise la même file et le même
verrou exclusif que `preparePendingCaches`. Elle consomme d'abord un lot
d'éditions directes, puis parcourt progressivement les pages non redirigées
selon `page_id`, même si elles n'ont jamais été modifiées récemment.

Le curseur atomique `daily-cursor.json` est conservé dans le dossier privé
propre à chaque wiki. Il avance seulement après une préparation terminée
ou une exclusion de sécurité avérée. Une erreur de préparation ou une
modification concurrente interrompt le passage sans avancer le curseur
sur la page concernée. À la fin de la table `page`, le curseur revient à
zéro pour une nouvelle vérification légère au cycle suivant.

Aperçu entièrement en lecture seule :

```sh
php maintenance/run.php Wikidebates:prepareDailyCaches --wiki=fr --limit=10 --json
php maintenance/run.php Wikidebates:prepareDailyCaches --wiki=en --limit=10 --json
```

Exécution limitée, **uniquement après installation des versions coordonnées**
de Wikidebates et MinervaFileCache et vérification des permissions :

```sh
php maintenance/run.php Wikidebates:prepareDailyCaches --wiki=fr \
	--execute --limit=10 --queue-limit=5 --max-seconds=1200 \
	--minerva-devices=android --minerva-delay-ms=6000 --delay-ms=1000 --json
```

Pour préparer aussi iPhone, utiliser `--minerva-devices=android,iphone`.
Chaque variante Minerva est contrôlée localement via `--skip-valid` ;
une clé identique donne `LOCAL_HIT` sans requête HTTP ni écriture.
Une variante manquante passe toujours par le GET anonyme normal.

Le coordinateur Lecture utilise `deferred-no-html` si aucun fichier complet
n'est exploitable. Le parseur direct reste accessible pour l'API de
consultation, mais pas pour le cron. Les pages non éligibles au fragment
sont simplement ignorées.

Le seuil optionnel `--max-load` interrompt le traitement avant une nouvelle
page si la charge moyenne Linux sur une minute le dépasse. La valeur `0`
désactive ce contrôle ; choisir un seuil **après mesure du nombre de CPU et
de la charge habituelle sur le serveur**, par exemple en ajoutant
`--max-load=4` uniquement si cette limite est pertinente. Une interruption
pour `system-load` conserve le curseur et les éditions non traitées.

Le cron n'est **pas** installé par ces commandes. Avant toute programmation,
vérifier les tâches déjà présentes sur le serveur, les versions déployées,
les autorisations `0700` du dossier privé et les éventuelles invalidations
globales de `CacheEpoch` provoquées par `LocalSettings.php`.

## Remplissage initial complet, puis entretien économique

Le préchauffage ciblé `MinervaFileCache:prewarm --page-id` n'attend plus six
secondes après sa seule requête HTTP. La commande autonome **multipages**
conserve sa temporisation par défaut de 6000 ms. Pour la préparation coordonnée,
`--minerva-delay-ms` impose une pause entre deux variantes mobiles qui effectuent
un GET ; `--delay-ms` espace les pages ayant nécessité un rendu ou un GET, y
compris celles ayant reçu un BYPASS de politique. `LOCAL_HIT` n'effectue aucun
GET et ne déclenche pas cette attente.

Le script `maintenance/backfillDailyCaches.sh` constitue un **remplissage unique**,
redémarrable depuis le curseur privé, jusqu'au rapport `cycle-complete`.
Il lance des lots plafonnés à 100 pages, donne la priorité aux éditions,
s'arrête sur un échec, attend 120 secondes après une surcharge et ne remet
jamais le curseur à zéro lui-même. Il refuse un deuxième backfill simultané
du même wiki via un verrou de processus situé dans `$HOME/.cache`.
Exécuter depuis la racine de la ferme MediaWiki, en tant qu'utilisateur qui
exécute normalement la maintenance :

~~~sh
sh extensions/Wikidebates/maintenance/backfillDailyCaches.sh fr android,iphone
sh extensions/Wikidebates/maintenance/backfillDailyCaches.sh en android,iphone
~~~

Ces commandes sont **à lancer séparément**, éventuellement via `nohup` avec
journaux privés. Ne pas programmer les deux instances du même wiki
simultanément ; mettre temporairement en pause le cron de balayage historique
pour éviter les conflits de verrous. Le seuil de charge par défaut est 4 ;
les pauses de préparation sont de 1500 ms entre variantes ayant effectué
un GET et de 1500 ms entre pages ayant eu du travail. Ajustements facultatifs,
uniquement après tests de charge et des limites HTTP :

- `WD_BACKFILL_MAX_LOAD=4`
- `WD_BACKFILL_MINERVA_DELAY_MS=1500`
- `WD_BACKFILL_PAGE_DELAY_MS=1500`

Lorsqu'un cycle est terminé, le curseur revient automatiquement à zéro. Une
exception de stockage ou un HTTP de refus inconnu stoppe le script ; on doit
inspecter le dernier JSON avant de le relancer, sans effacer son état.
`BYPASS-header-set-cookie` est une exclusion documentée **sans fichier Minerva**,
pas un échec ni un fichier créé. Les autres politiques de confidentialité
continuent de s'appliquer. Le terme « complet » s'entend exclusivement des
pages et variantes éligibles ; Vector ne couvre pas les pages non contenues
dans sa politique, Lecture ne couvre que les arguments et Minerva conserve des
clés distinctes pour chaque User-Agent. Les deux User-Agents canoniques
`android,iphone` ne représentent pas toutes les variantes possibles.

Après ce remplissage, l'entretien rapide peut traiter les éditions directes
**sans parcourir toute la table `page`**, grâce à `--queue-only` :

~~~sh
php maintenance/run.php Wikidebates:prepareDailyCaches \
	--wiki=fr --execute --queue-only --limit=40 --queue-limit=40 \
	--max-seconds=900 --max-load=4 \
	--minerva-devices=android,iphone \
	--minerva-delay-ms=1500 --delay-ms=1500 --json
~~~

Un **audit historique à cadence réduite** doit continuer avec le mode
standard (sans `--queue-only`) pour retrouver les fichiers manquants ou
invalidés hors des éditions connues. Cet audit bénéficie des vérifications
locales `REUSED` et `LOCAL_HIT`, mais n'est pas gratuit : chaque page passe
par les contrôles de sécurité et certains sous-processus. La file des éditions
reste prioritaire avant le balayage. Aucun de ces crons n'est installé par le
script de remplissage.

## Limites encore ouvertes

- Des lots réels de préparation ont été validés en production en novembre 2026 sur les deux wikis ; l'optimisation de la pause cible, le mode queue-only et le remplissage intégral doivent encore être validés après déploiement.
- Le contrôle Minerva sans HTTP est réservé au mode ciblé : des variantes issues d'autres User-Agents ne sont pas considérées comme équivalentes.
- L'installation du cron quotidien, le choix des limites de charge et le déploiement ne sont **pas** accomplis par les commandes ci-dessus.
- Les essais jetables MediaWiki 1.43 / PHP 8.4, SQLite et MariaDB, sont nécessaires avant activation automatique. Les tests autonomes ne prouvent pas à eux seuls le comportement en production.

## Sécurité

Le fichier publié peut être ancien, mais ne doit pas devenir accessible après suppression, masquage d'une révision ou retrait des permissions. Les mécanismes existants d'invalidation et les contrôles `AnonymousCacheSafety` doivent être conservés. Aucun rendu ne doit réutiliser les fichiers HTML anonymes pour un utilisateur connecté.

Les anciennes procédures de suivi des dépendances SMW et de réparation des purges sémantiques sont historiques, non requises pour la politique ci-dessus et ne doivent pas être réactivées dans ce chantier.


## Préchauffage après le retrait de SMW

En mode SQL certifié, les consommateurs bornés de la file directe et du
balayage quotidien ouvrent une fenêtre de travail sur la génération
courante, auprès de la base primaire en autocommit. Ils vérifient que le
certificat dispose d'au moins quinze secondes de validité avant une page,
puis contrôlent la même génération avant et après chaque phase et avant
l'acquittement. Un renouvellement de certificat pour la même génération
n'interrompt pas le travail. La vérification est un contrôle de
planification, pas une autorisation de réutiliser un résultat : chaque
cache continue à appliquer intégralement ses propres preuves et permissions.

`stop_reason: graph-deferred` est une interruption temporaire normale :
le cron ne consomme ni la demande concernée ni le curseur historique, et
ne la transforme pas en échec propre à la page. Les phases déjà réalisées
ne sont pas détruites. Une exécution ultérieure reprend le travail dans
une fenêtre propre. Même les pages indépendantes du graphe sont reportées
par ce garde de *préchauffage* conservateur ; leur consultation ordinaire
et leurs HIT publics restent inchangés.

Le backfill parallèle historique possède depuis Core #412 un mode
expérimental explicite `--reviewed-graph` qui gère les interruptions de
génération. Il ne doit pas être planifié automatiquement sans validation
des coûts en production. Voir [le protocole de reprise](parallel-cache-backfill.md).
Pour la première réactivation, privilégier des lots bornés.
La génération peut changer après une édition ou un renouvellement de
projections ; les fichiers ne sont pas déclarés valides pour cette
raison. Aucun cron de production n'est installé par ce changement.


Les résultats Vector `HTTP_HIT` correspondent à un vrai GET ayant obtenu
un HIT certifié ; contrairement à l'ancien `REUSED` local, ces résultats
déclenchent la temporisation inter-pages. Les tests de fenêtre comprennent
également une vraie base MariaDB FR/EN (certificat absent, expiration
imminente, renouvellement à génération constante, édition, réparation et
nouvelle certification). Le test de la file simule la coordination, et
ne constitue pas une mesure de charge de production.

Le préchauffage Vector consulte d'abord la variante locale exacte du GET
canonique (origine, URI, habillage, langue et en-têtes). Le résultat
`LOCAL_HIT` ne provoque aucune requête HTTP ; une absence ou une preuve
non admise retombe sur le GET ordinaire. Le contrôle réutilise le format,
l'identité, l'intégrité et le prédicat SQL de GraphHtmlCache, sans jamais
émettre du HTML ni autoriser une requête publique. La permission courante
de la page et de chaque nœud du témoin reste obligatoire. La variante
Minerva pourra employer la même méthode après livraison coordonnée.

Le préchauffage Lecture réutilise le contenu de la région de parseur du
fichier HTML certifié, en essayant d'abord Vector puis les variantes Minerva
Android/iPhone. Il n'effectue ni GET supplémentaire ni nouvelle analyse.
Un fragment dérivé conserve séparément le témoin original `page-view`,
le SHA-256 de la source, le SHA-256 du fragment et l'expiration de la
source ; aucun témoin API n'est fabriqué. La réutilisation revalide le
témoin SQL et les permissions, et refuse le fragment après expiration ou
désactivation du cache HTML certifié. Les fragments API existants gardent
leur provenance et leur politique de durée. Une absence de HTML admissible
(`deferred-reviewed-html`) laisse la demande dans la file et empêche le
balayage Lecture autonome d'avancer sur cette page. Le rendu API à froid
reste disponible pour les consultations ordinaires.

### Entretien du stockage et arrêt de la fenêtre

La fenêtre historique reconnaît `graph-deferred` comme une pause normale :
elle journalise le résultat puis termine sans relancer en boucle ni modifier
le curseur. Le verrou, les limites de charge et la vérification des anciens
checkpoints parallèles restent en place. Ne pas déclarer artificiellement
un ancien backfill terminé pour contourner cette vérification.

Avec un TTL Lecture illimité, le nettoyage ordinaire reste un no-op. Pour
inspecter les fragments dérivés et supprimer ceux dont le délai réel est
écoulé, utiliser explicitement :

~~~sh
php maintenance/run.php Wikidebates:pruneReadingCache --wiki=fr --reviewed
php maintenance/run.php Wikidebates:pruneReadingCache --wiki=en --reviewed
~~~

Cette inspection parcourt le stockage privé ; ne pas l'ajouter à un cron
fréquent sans mesurer son coût. Elle conserve les fragments anciens et API
sans date limite, les verrous et les fichiers encore valides. Avec un TTL
positif, le nettoyage normal respecte également le délai plus court des
fragments dérivés. Aucun changement de configuration n'est effectué.

Après découplage du bail SQL (preuves de rendu v2), la date d'expiration
indépendante du ParserOutput ou du fichier source continue à borner le
HTML dérivé ; la date du certificat de graphe lors de sa création n'est
plus une limite de conservation. Une réutilisation exige toujours un
certificat courant et la même génération, avec les contrôles de contenu
et de permissions existants. Le renouvellement des projections et les
changements de génération restent un chantier distinct (#398).


### Coordination des lots historiques avec les livraisons

L'option `WD_CACHE_WINDOW_DEPLOYMENT_LOCK=1` de `scanCacheWindow.sh`
utilise le helper partagé `maintenance/withFarmDeploymentLock.py` de
la Ferme pour chaque invocation de maintenance (lectures des checkpoints
et lots du coordinateur). Le helper doit être présent et le script ne
doit pas être lancé à l'intérieur d'un autre verrou de déploiement.
L'option est désactivée par défaut, notamment dans les laboratoires
MediaWiki autonomes.

Le verrou propre à la fenêtre historique reste acquis jusqu'à sa fin.
En revanche, le verrou partagé de déploiement est libéré à la fin de
chaque commande PHP de maintenance, avant l'analyse JSON locale et avant
le lot suivant. Un déploiement peut ainsi prendre le verrou exclusif entre
deux lots, sans attendre la totalité de la fenêtre historique.

Une contention signalée par le helper (code 75 et message exact
`Farm deployment/maintenance lock busy; no command executed.`) devient
une interruption normale `deployment-lock-busy`. Le script n'avance
pas le curseur, ne relance pas en boucle et ne modifie aucun journal
de page. Tout autre échec, même avec le code 75, reste un échec.
Un helper absent ou un verrou déjà hérité provoque un refus explicite.

Avant activation, adapter uniquement le dispatcher existant : envelopper
le consommateur direct de la file dans le même helper partagé et activer
cette option pour la fenêtre historique. Conserver les horaires, les
verrous locaux et les temporisations jusqu'à validation des mesures de
charge. Les commandes de diagnostic PHP sans chargement de MediaWiki
n'ont pas besoin du verrou. Cette livraison n'installe ni cron ni
dispatcher et n'active pas le remplissage parallèle.

### Temporisation conditionnelle des profils mobiles

Le coordinateur conserve les deux validations ciblées. Si Ferme expose
`TargetedHttpPacing::VERSION === 1`, après un premier GET il transmet
`--pace-before-http` à la variante suivante, avec le même `--delay-ms`.
La commande contrôle d'abord l'admission locale exacte. Un `LOCAL_HIT`
Android/iPhone partagé n'attend pas ; un GET nécessaire conserve le délai
complet et une relecture PRIMARY du titre et de la révision après attente.
Sans cette capacité, le délai reste dans le coordinateur comme avant.
Aucun délai inter-pages, seuil de charge, profil, preuve ou TTL n'est changé.
Les mesures synthétiques de routage ne sont pas un benchmark de production.
