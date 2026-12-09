# Entretien autonome des caches anonymes : après le remplissage FR et EN

Cette procédure concerne MediaWiki 1.43 / PHP 8.4 sur la ferme Wikidébats.
Elle n'est **pas** un nouveau remplissage initial. Ne jamais supprimer les
caches HTML, le dossier privé de préparation, les fichiers d'erreur ou les
checkpoints. Ne pas lancer d'autre superviseur pendant le backfill existant.

## Pendant le remplissage initial

Ne pas changer les quatre tâches cron existantes ni les deux scripts de
supervision installés dans le répertoire personnel. Le nouveau balayage
refuse lui-même de travailler si le checkpoint parallèle FR **ou** EN
n'annonce pas `state=complete`.

Contrôles en lecture seule, à exécuter depuis la racine de MediaWiki :

~~~sh
php maintenance/run.php Wikidebates:prepareParallelCaches --wiki=fr --status
php maintenance/run.php Wikidebates:prepareParallelCaches --wiki=en --status
php maintenance/run.php Wikidebates:prepareParallelCaches --wiki=fr --report-errors
php maintenance/run.php Wikidebates:prepareParallelCaches --wiki=en --report-errors
~~~

L'état `running` avec heartbeat récent, curseurs progressant et
`last_failure=null` ne nécessite aucune intervention. `checkpoint=null`
sur EN est normal **tant que FR n'est pas terminé**. Les créations de
fragments Lecture peuvent être rares si des fragments valides existaient
déjà : contrôler des URLs et des fichiers réels avant toute conclusion.

## Balayage historique par fenêtre de temps

Le script `maintenance/scanCacheWindow.sh` traite un wiki pendant une
fenêtre maximale de 45 minutes (2700 secondes), en répétant les lots
`Wikidebates:prepareDailyCaches --limit=100`, ce qui contourne **sans
changer** la borne de 100 pages imposée par la commande PHP.

- Aucun lot ne commence s'il reste moins de 900 secondes dans la fenêtre.
- Chaque lot conserve le curseur atomique de `prepareDailyCaches` et
  garde l'ordre Vector, Minerva Android/iPhone, Lecture.
- Les paramètres sont initialement **identiques au cron de production** :
  charge maximale 6, pause entre variantes Minerva 1500 ms, temporisation
  après rendu 1000 ms et file prioritaire de 30 pages. Ces valeurs sont
  personnalisables par `WD_CACHE_WINDOW_MAX_LOAD`,
  `WD_CACHE_WINDOW_MINERVA_DELAY_MS`, `WD_CACHE_WINDOW_PAGE_DELAY_MS` et
  `WD_CACHE_WINDOW_QUEUE_LIMIT`, sous les bornes MediaWiki habituelles.
- Le résultat JSON est validé (type, wiki, état, compteurs). Les sorties
  inconnues, erreurs ou `retry-required` ne sont jamais traitées comme un
  succès ; la boucle cesse. En cas d'échec, le code de sortie et, lorsque
  le rapport est valide, l'arrêt `retry-required` / `systemic-page-errors`,
  la phase et un code technique explicitement autorisé sont conservés.
  Aucun texte brut du sous-processus n'est journalisé. Un rapport absent
  ou incohérent reste une erreur, sans reprise automatique.
- `system-load` met fin au travail jusqu'au prochain créneau, sans
  relance en boucle. Le plafond par défaut est de 6 de charge moyenne
  Linux sur une minute, comme dans le cron existant ; à ajuster uniquement
  après mesure.
- Un verrou privé `flock` empêche deux fenêtres du même wiki de se
  chevaucher. Le verrou du coordinateur PHP protège également les
  opérations concurrentes avec le cron horaire.
- Le script journalise des agrégats courts et des curseurs numériques,
  pas des réponses HTML, titres ou URL. Le préchauffage HTTP reste soumis
  à Cloudflare, CrawlerBurstProtection et aux ACL habituels.

Pour une page défaillante dans le balayage ordinaire, le nouveau
`DailyCacheDeferral` relit sa révision sur PRIMARY, enregistre d'abord
une reprise dans la file durable et une erreur privée, puis seulement
autorise le curseur à avancer. Une barrière sémantique non résolue ou une
révision absente ne sont pas converties en reprise directe artificielle.
Douze pages consécutives différées au même lot provoquent un arrêt de
précaution. Le lot du cron suivant pourra reprendre au même curseur.

La reprise des erreurs individuelles appartient à la **file des éditions**
et reste prioritaire. Les pages valides ne sont pas régénérées si les
commandes Vector/Minerva/Lecture constatent leurs fichiers valides.

## Réparation progressive des sommaires Vector 2022 anonymes

L'ancien préchauffage Vector 2022 pouvait cloner un Skin dont les composants
conservaient une référence à l'ancien contexte. Les fichiers HTML étaient
complets, mais le sommaire `#mw-panel-toc` y manquait sur les pages avec
plusieurs titres de section. La mise à jour du générateur ne modifie pas
les anciens fichiers tant qu'ils sont considérés comme valides.

La commande ciblée peut identifier puis remplacer **uniquement** un cache
Vector qui omet un sommaire pourtant présent dans le ParserOutput courant :

~~~sh
php maintenance/run.php Wikidebates:prepareVectorViewCache \
	--wiki=fr --page-id=34700 --repair-missing-toc --dry-run --json
php maintenance/run.php Wikidebates:prepareVectorViewCache \
	--wiki=fr --page-id=34700 --repair-missing-toc --json
~~~

Le premier passage ne modifie aucun fichier. Il rend `MISSING_TOC`
uniquement si la révision publique est stable, le fichier existant est
valide, il annonce `vector-toc-not-available`, et le ParserOutput de la
page contient réellement un sommaire autorisé. `REUSED` indique soit
un fichier déjà corrigé, soit une page sans sommaire requis. Le second
passage peut reconstruire un fichier ; il ne modifie ni Minerva ni Lecture.

Le coordinateur des modifications et le balayage nocturne passent
désormais automatiquement cette option. Ils corrigent donc
progressivement les anciens fichiers affectés, dans leurs budgets de
charge et de temps. Aucune suppression générale de caches ni modification
du `CacheEpoch` ne sont nécessaires. Vérifier le résultat sur des pages
avec au moins quatre sections avant d'estimer la couverture globale.

## Migration des descriptions courtes Vector

ShortDescription 4.1.0 produit le sous-titre directement en PHP. Les fichiers
Vector valides créés avec la version précédente peuvent encore contenir la
clé JavaScript `wgShortDesc`. Le coordinateur des éditions et le balayage
ordinaire demandent désormais aussi `--repair-legacy-shortdesc` à la commande
Vector. La détection est active seulement avec ShortDescription >= 4.1.0 et
réutilise la lecture du HTML déjà faite pour la réparation du TOC sur Vector
2022. Elle ne déclenche pas un nouveau cycle, ne touche pas Minerva ni Lecture
et ne demande ni nouveau cron ni changement du CacheEpoch.

~~~sh
php maintenance/run.php Wikidebates:prepareVectorViewCache \
	--wiki=fr --page-id=1 --repair-legacy-shortdesc --dry-run --json
~~~

`LEGACY_SHORTDESC` signale un ancien fichier valide ; `REUSED` signifie
qu'aucune réparation n'est nécessaire. Sans `--dry-run`, le remplacement
ciblé est atomique et le résultat `CREATED` indique `repaired_shortdesc=true`.
Les protections de visibilité et de stabilité de révision restent actives.
Une nouvelle sortie encore obsolète, ou dépourvue de sous-titre malgré une
description active, est refusée. Ne pas lancer de second travailleur pendant
une reconstruction en cours. Coordonner le déploiement avec la migration SEO
pour éviter des rendus supplémentaires.

## Reconstruction ponctuelle des anciens fichiers Vector uniquement

**Ne pas utiliser `rebuildFileCache.php --overwrite` pour cette migration :**
la commande native reconstruit également `history`. Le cache d'historique
MediaWiki doit rester disponible et se remplir à la demande, indépendamment
de la page de consultation `view`.

La commande `Wikidebates:rebuildVectorViews` est une opération **manuelle
et opt-in** destinée à renouveler une seule fois les fichiers HTML
`view` déjà présents sur le disque. Elle ne crée pas de fichiers là où
Vector n'en avait pas, ne touche jamais aux fichiers `history`, et ne
sollicite ni Minerva ni les fragments Lecture. Le rendu et le stockage
s'appuient sur `Article::view()`, `OutputPage` et `HTMLFileCache`
natifs, avec le contexte corrigé et les protections de visibilité des
pages, de stabilité de révision et de politique de cache. Lors d'une
reconstruction forcée, le fichier déjà valide est remplacé par renommage
atomique d'un fichier temporaire situé dans le même dossier : la lecture
anonyme ne voit pas un HTML tronqué pendant le remplacement.

**Lecture seule (premier essai) :**

~~~sh
php maintenance/run.php Wikidebates:rebuildVectorViews --wiki=fr --status
php maintenance/run.php Wikidebates:rebuildVectorViews --wiki=fr --limit=20
php maintenance/run.php Wikidebates:rebuildVectorViews --wiki=en --status
php maintenance/run.php Wikidebates:rebuildVectorViews --wiki=en --limit=20
~~~

Le seul moyen d'autoriser la reconstruction est d'ajouter `--execute` :

~~~sh
php maintenance/run.php Wikidebates:rebuildVectorViews --wiki=fr \
	--execute --limit=20 --max-seconds=480 --delay-ms=1000 \
	--max-load=6 --json
~~~

Chaque invocation traite **au plus 20 pages** ici ; la limite absolue est
100. Le plafond de charge Linux sur une minute est 6, les traitements sont
temporisés, et le temps total est borné. Une erreur interrompt la passe à
la page concernée : le curseur n'est alors **pas avancé** pour cette
page. Il suffit de relancer exactement la même commande pour reprendre.
L'opération demande le verrou du travailleur par wiki, puis les verrous
de préparation par page ; le cron horaire/nocturne ou le superviseur
parallèle déjà actif peuvent donc l'empêcher de démarrer. La présence
de modifications directes en attente interrompt également la passe pour
laisser la priorité au renouvellement des trois caches.

Un checkpoint privé distinct, `vector-rebuild-checkpoint.json`, fixe
la borne supérieure des identifiants au début de la passe et conserve
`after`, `high_watermark`, `state`. **Il ne modifie ni le curseur du
balayage quotidien, ni le checkpoint parallèle, ni la file des éditions.**
Après `state=complete`, toute nouvelle passe demande explicitement
`--new-cycle --execute`; ne pas relancer aveuglément la reconstruction.

Pour inspecter ou reconstruire **une page précise** sans changer le
checkpoint du lot :

~~~sh
php maintenance/run.php Wikidebates:prepareVectorViewCache \
	--wiki=fr --page-id=34700 --force-view --existing-only \
	--dry-run --json
php maintenance/run.php Wikidebates:prepareVectorViewCache \
	--wiki=fr --page-id=34700 --force-view --existing-only --json
~~~

La prévisualisation retourne `WOULD_REBUILD_VIEW` pour un ancien fichier
existant, `SKIPPED_MISSING_VIEW` s'il n'existe pas, et le vrai
renouvellement retourne `CREATED` avec `rebuilt_view=true`.
Le préchauffage automatique habituel reste inchangé et n'emploie **pas**
`--force-view`.

Cette reconstruction est facultative : la réparation ciblée des sommaires
reste active dans les crons ordinaires. Avant toute série FR/EN sur
`dialectica`, valider les workflows CI, déployer le gitlink de la ferme
puis confirmer la disponibilité et la charge du serveur. Ne jamais
exécuter les deux wikis en parallèle ni augmenter les paramètres sans
mesures.

## Supervision et courriels

`--report-errors` affiche maintenant les erreurs individuelles et un
éventuel incident de superviseur, même si le nombre d'erreurs de pages est
zéro. Les incidents détectés sont :

- état parallèle `failed`, avec code interne borné ;
- état `running` dont le heartbeat n'a pas été renouvelé depuis plus
  de 15 minutes (un arrêt gracieux récent n'est pas une erreur) ;
- pour EN : absence de checkpoint plus d'une heure après la fin
  observée du checkpoint FR, afin de détecter un enchaînement qui n'a
  jamais lancé la seconde langue.
- arrêt du balayage quotidien sur une révision impossible à reprendre ou sur
  douze erreurs consécutives, même si aucune erreur individuelle n'a pu
  être enregistrée ; le problème est conservé dans un fichier privé distinct.

`--report-errors --mail-errors` regroupe les incidents et les erreurs de
pages, déduplique par session/signature et limite les envois à un
maximum d'un nouveau résumé par heure et par wiki. Un échec de livraison
n'acquitte pas un incident. Les noms de pages, URL, traces et contenu HTML
ne sont pas inclus.

Pour tester réellement la **livraison**, après déploiement :

~~~sh
php maintenance/run.php Wikidebates:prepareParallelCaches \
	--wiki=fr --report-errors --mail-errors --test-mail
~~~

Le résultat attendu est `mail_status=test-sent`, puis la réception
effective sur **erreurcache@wikidebats.org** doit être confirmée.
Cette option explicite n'est jamais utilisée par les crons et ne
modifie ni le cache, ni le checkpoint, ni la signature des alertes.

## Mise en production des crons (seulement après validation)

**Attendre la fin réelle de FR et EN**, la réussite des workflows GitHub,
la synchronisation du sous-module dans la ferme et le déploiement contrôlé.
Sur le serveur existant, les crons d'entretien utilisent déjà le script
`$HOME/wikidebates-cache-logs/daily-cache-cron.sh`, qui détient un verrou
`flock` par wiki, crée un journal daté et vérifie les deux checkpoints.
**Conserver exactement les quatre lignes cron actuelles** (deux éditions
horaires et deux balayages nocturnes) : on ne doit pas court-circuiter
leurs protections en lançant `scanCacheWindow.sh` directement du crontab.

Après sauvegarde du fichier local `daily-cache-cron.sh` et vérification
de sa version, garder tout le préambule, les verrous, la branche
`mode=queue` et la journalisation existants. Modifier **uniquement la
branche `else` du balayage**, qui devient :

~~~sh
else
	/bin/sh "$ROOT/extensions/Wikidebates/maintenance/scanCacheWindow.sh" "$wiki"
fi
~~~

La branche `queue` garde son rythme horaire, son plafond de 50 éditions,
les limites de charge et ses pauses existantes. Le nouveau balayage
est lui-même verrouillé et reste soumis au verrou partagé du
coordinateur MediaWiki. Les paramètres prudents du cron d'origine sont
conservés par défaut. Les logs `cron-$wiki-$mode-YYYYMMDD.log` et le
verrou `cron-$wiki.lock` continuent de fonctionner normalement.

Ajouter deux commandes horaires de notification (sans `--test-mail`) :

~~~cron
10 * * * * cd /home/users/webmaster/www/farm.wikidebates.org/w && /usr/bin/php maintenance/run.php Wikidebates:prepareParallelCaches --wiki=fr --report-errors --mail-errors >> /home/users/webmaster/wikidebates-cache-logs/errors-fr.log 2>&1
25 * * * * cd /home/users/webmaster/www/farm.wikidebates.org/w && /usr/bin/php maintenance/run.php Wikidebates:prepareParallelCaches --wiki=en --report-errors --mail-errors >> /home/users/webmaster/wikidebates-cache-logs/errors-en.log 2>&1
~~~

Chaque exécution écrit son résultat JSON dans un journal privé.
Une panne du Mailer MediaWiki doit être recherchée dans ces journaux ;
la présence du code d'envoi ne prouve jamais la réception du courrier.
La rotation des journaux doit être vérifiée avec les autres journaux
d'exploitation, sans purge intempestive des états privés.

Après la première nuit, contrôler les lignes `CACHE_WINDOW_BATCH`,
`cursor`, `scan_deferred`, `stop_reason`, la file d'erreurs, la
charge machine et les vrais HIT sur des pages anonymes. Ajuster
`WD_CACHE_WINDOW_MAX_LOAD` et `WD_CACHE_WINDOW_SECONDS` en fonction
des mesures, sans supprimer les protections ni agrandir aveuglément le
nombre de travailleurs. La fenêtre de 45 minutes évite par défaut le chevauchement des balayages
FR/EN prévus à 02:45 et 03:45 par les crons conservés.

## Limites de cette procédure

Ce script ne remplace ni la validation publique des trois variantes ni
les tests d'invalidation et de confidentialité. Les tests GitHub sont
jetables, tandis que les performances, la réception mail et le coût réel
de balayage doivent être mesurés sur `dialectica`.

Le courrier de monitoring dépend du Mailer MediaWiki et d'un cron actif :
un incident qui empêcherait simultanément PHP et le Mailer de fonctionner
nécessiterait une supervision externe indépendante.

### Refus de la préparation Vector certifiée

Le code générique `RETRY_REVIEWED_RESPONSE` reste un échec. Lorsque le
serveur fournit un diagnostic de refus reconnu, la préparation distingue
les preuves de graphe ou de parseur, l'expiration, le stockage, l'absence
d'en-tête et le refus `header-set-cookie`. Pour ce dernier, les codes
`RETRY_REVIEWED_COOKIE_CHRONOLOGY`, `RETRY_REVIEWED_COOKIE_OTHER` et
`RETRY_REVIEWED_COOKIE_UNOBSERVED` décrivent seulement les en-têtes reçus
par le client HTTP (marqueur de chronologie reconnaissable, autres ou
multiples cookies, ou aucun cookie visible). Aucun nom inconnu, valeur de
cookie, corps de réponse ou diagnostic libre n'est journalisé. Ces codes
ne permettent ni la mise en cache d'une réponse refusée, ni la suppression
d'un cookie, ni une nouvelle tentative HTTP immédiate. La reprise reste
celle de la file de préparation existante.

### Chronologie native et stockage HTML certifié

La lecture d'un cache existant reste soumise à toutes les protections habituelles.
Lors d'un rendu anonyme sans cookie de requête, le seul en-tête Set-Cookie
émis par la chronologie native de MediaWiki peut être exclu de la copie privée
à stocker si sa provenance native exacte est attestée par la Ferme, si la
factory SQL standard n'a qu'un serveur principal et aucun cluster externe,
et si aucun cookie supplémentaire, session persistante, collision avec les
cookies de variation ou marqueur client dans la représentation n'est constaté.
La réponse HTTP d'origine conserve intégralement son cookie; la copie stockée
et les réponses rejouées ne contiennent jamais cet en-tête. Les refus
ordinaires et les protections du graphe, du parseur et des permissions ne
changent pas. Sans le support natif de la Ferme, le refus existant est conservé.
Le test HTTP isolé WD_TEST_CHRONOLOGY_COLD utilise un MicroStash local au
processus uniquement pour reproduire l'émission native; ne pas adopter cette
configuration en production.
