# Suppression rétrospective des titres de relation redondants

Outil permanent de maintenance de Core, issue #479. Ne pas l'ajouter au cron.
L'autorisation est le lancement explicite par le propriétaire du serveur,
et l'approbation séparée du SHA256 de chaque prévisualisation. Aucun accès
en écriture via le catalogue MCP en lecture seule n'est ajouté.

## Préparation

Déployer d'abord Core par la procédure Farm ordinaire (PR coordonnées,
CI et preflight FR/EN, recette privée, puis updateWikidebates.py), et
Wikidéb'IA avec son garde-fou de réintroduction. Vérifier les commits réellement
installés. Suspendre les publications éditoriales concurrentes ; ne pas relancer
un espace de travail scellé ancien sans nouvelle importation ou rapprochement
vérifié des révisions. Ne pas arrêter les crons ordinaires du graphe et de cache.
Les travaux parallèles de backfill doivent avoir terminé ; cet outil ne les
arrête ni ne les démarre.

Sous le compte webmaster, depuis la racine Farm :

~~~sh
cd /home/users/webmaster/www/farm.wikidebates.org/w
python3 maintenance/updateWikidebates.py --check
python3 maintenance/updateWikidebates.py --rehearse
python3 maintenance/updateWikidebates.py
python3 maintenance/inspectGraphRelease.py --cron-health
~~~

Conserver les journaux de déploiement. Ni git pull, ni mise à jour des
sous-modules à la main. En cas de refus, suivre la procédure Farm documentée.

## Configuration CLI permanente

Utiliser le lanceur `extensions/Wikidebates/maintenance/runRedundantTitleMigration.py`
pour le statut, le diagnostic, l'écriture et la récupération. Il acquiert le
verrou partagé natif, sélectionne l'identité wiki exacte et transmet
automatiquement `ArgumentGraphSettings.php` comme configuration privée,
avec le LocalSettings.php installé comme base. Le wrapper revu active
uniquement `EnableParserLimitReporting=true` dans le processus PHP, avant
l'initialisation du parseur. Il ne modifie ni les limites de ressources,
ni la configuration Web, ni la configuration des crons. Le script PHP
refuse explicitement les opérations nécessitant une preuve si les rapports
sont désactivés.

Incident #479, production 20 décembre 2026 : au curseur 27, page 58,
la preuve fraîche était refusée par `parser-limit`, malgré l'accord
du graphe littéral et du stockage. Le même diagnostic avec le wrapper
a déclaré la page prête, sans changement de révision ni de review_sha256.
Ce n'était pas un dépassement de budget. Ne pas augmenter les limites,
ignorer les rapports manquants, ni modifier la configuration globale.

## Deux commandes distinctes, FR puis EN

1. Recensement en lecture seule, sans limite globale cachée. Chaque appel
   examine au plus 1000 pages et rapporte le curseur after, les exclusions et
   end_reached. Reprendre au curseur rapporté jusqu'à la fin, puis refaire
   intégralement le recensement après le nettoyage. Conserver les rapports
   privés et distinguer nombres de pages et de paramètres.

~~~sh
php maintenance/run.php Wikidebates:AuditRedundantDisplayedTitles --wiki=fr \
  --expected-wiki=frwikidebates --after=0 --limit=1000 --summary-only
~~~

2. Consulter le curseur durable de l'outil d'écriture. Les exemples ci-dessous
   utilisent le verrou partagé natif (compatible avec le cron mais excluant un
   déploiement). Un registre par wiki et un verrou commun FR/EN sont conservés
   sous ~/files/wikidebates-redundant-title-migration, mode 0700, fichiers 0600.
   Le SHA256 du journal est chaîné ; ne jamais supprimer ni éditer le registre.

~~~sh
python3 extensions/Wikidebates/maintenance/runRedundantTitleMigration.py \
  --wiki=fr
~~~

3. Prévisualiser le premier lot (une page inspectée pour le pilote, jusqu'à 25
   après validation). Le curseur doit être exactement celui indiqué par le
   registre. La prévisualisation ne confère aucune autorisation de modification.

~~~sh
python3 maintenance/withFarmDeploymentLock.py --shared --wait 0 -- \
  php maintenance/run.php Wikidebates:PreviewRedundantDisplayedTitles \
  --wiki=fr --expected-wiki=frwikidebates --actor=Wikirobot --after=0 --limit=1
~~~

4. Examiner le résultat review : wiki, acteur, révision, empreintes des octets
   avant/après, cibles directes, types de paramètres supprimés et refus. Copier
   review_sha256 après vérification ; ne pas automatiser l'approbation aveugle.

~~~sh
read -r REVIEW_SHA256
python3 extensions/Wikidebates/maintenance/runRedundantTitleMigration.py \
  --wiki=fr --after=0 --limit=1 \
  --apply="$REVIEW_SHA256"
~~~

Cette commande refuse toute autre identité que le compte MediaWiki existant
Wikirobot, inscrit et doté du droit bot. Elle utilise PageUpdater avec
EDIT_FORCE_BOT. La révision native et l'enregistrement RecentChanges doivent
avoir exact auteur, prédécesseur, commentaire et rc_bot=1. Les commentaires
d'édition sont :

- FR : Suppression du paramètre « titre-affiché » identique au nom de la page (simplification du wikicode)
- EN : Removal of the "displayed-title" parameter identical to the page name (wikitext simplification)

Les seuls octets supprimés sont ceux du paramètre littéral redondant,
identique à une cible Argument canonique directe, publique et vérifiée.
Aucun alias, redirect, label personnalisé, markup, champ ambigu, paramètre
nom/name de premier niveau ou autre octet n'est réécrit. Le nombre de pages
inspectées n'est pas le nombre de modifications. Chaque prévisualisation est
refaite avant l'écriture et chaque CAS revalide les révisions source/cibles.

La commande exige une charge 1 min <= 6, le renouvellement ordinaire du graphe
FR/EN, un état terminal des deux backfills parallèles et au maximum 100
inscriptions dans la file cache du wiki sans inscription legacy bloquée.
Avant chaque sauvegarde, elle exige un graphe certifié et une file cache
sans inscription pour cette page. Elle écrit et synchronise l'intention
avant le CAS. Ensuite elle attend jusqu'à 180 secondes (les commandes de
santé disposent chacune d'une limite propre de 30 secondes) une preuve
indépendante du graphe, l'observation suivie de la disparition du record
cache exact de cette révision et la santé ordinaire, puis revalide les
métadonnées natives et le graphe. Ce n'est pas une purge ni une preuve
globale de couverture des caches HTTP : le premier pilote réel doit être
vérifié sur les vues publiques Vector et Minerva. Toute preuve absente ou
ambiguë, même un record cache parti avant d'avoir pu être observé, bloque
la suite. Ne pas réduire les contrôles pour accélérer.

5. Si le résultat est complete, reprendre le curseur durable de la
   commande de statut et prévisualiser le lot suivant. Passer progressivement
   à 5 puis 25 pages inspectées après observation du pilote. Répéter jusqu'à
   end_reached. Un résultat complete avec zéro candidat est normal et avance
   le curseur. Exécuter séparément EN en remplaçant --wiki=fr par --wiki=en
   dans le lanceur (qui fixe automatiquement --expected-wiki), et utiliser
   --expected-wiki=enwikidebates pour les deux commandes de lecture natives. Le
   registre EN est indépendant. Aucun script de boucle aveugle ne doit
   réapprouver les empreintes.

## Arrêt, reprise et preuve

En cas de refus avant sauvegarde, si le statut indique pending=null, ne pas
lancer --recover : aucune tentative native n'est en suspens. Diagnostiquer
le lot exact sans autorisation ni édition (exemple du pilote bloqué,
curseur 27) :

~~~sh
python3 extensions/Wikidebates/maintenance/runRedundantTitleMigration.py \
  --wiki=fr --after=27 --limit=1 --diagnose
~~~

La commande utilise le même contrôle avant écriture que --apply, sans
ajouter d'événement de migration ni avancer le curseur. Elle s'arrête au
premier candidat refusé ; ready=true est une observation ponctuelle, pas
une autorisation. Les sorties health-refusal (journalisées pour les lots
approuvés) distinguent charge, cron, backfill, volume de file,
page-cache-pending (révision et code de retry éventuel), graph-before-refused
et son motif précis : contrat, transaction, clôture, source, modèles,
audit littéral/parseur/stockage ou projection. Les preuves après sauvegarde
ont également leurs motifs. Ne pas purger, supprimer un record ou forcer
une révision pour transformer un refus en réussite.

En cas de code non nul, lire le statut et le journal. Tant qu'une tentative
est en suspens, aucun autre lot ne peut écrire dans ce wiki. Ne pas effacer
le record, modifier le curseur, ni relancer un lot précédent. Lancer une
récupération avec le code installé (lecture des preuves ; aucune nouvelle
révision) :

~~~sh
python3 extensions/Wikidebates/maintenance/runRedundantTitleMigration.py \
  --wiki=fr --recover
~~~

Si la révision d'origine est toujours exactement courante et qu'aucun résultat
n'atteste une sauvegarde, l'intention est close sans modification, et une
nouvelle prévisualisation/approbation est requise. Si une révision est
effectivement enregistrée, le récupérateur contrôle les deux hashes, parent,
auteur, commentaire, RC bot, la preuve de graphe conservée et le record cache.
Il n'avance qu'après preuve. Le contrat de lecture est propre à chaque
déploiement : il doit être valide pour chaque observation indépendante,
mais son empreinte peut différer de celle conservée avant la sauvegarde.
Les identités source, modèles, relations ordonnées (révisions et traces
des cibles comprises), la progression de la révision et de l'époque,
ainsi que les preuves natives et cache, restent contrôlées. La récupération
ne réécrit ni l'ancien contrat ni le registre. Une divergence réelle
reste bloquante.

Incident du 20 décembre 2026 : page FR 2481, révision 298505, curseur 2480.
Après un déploiement, seul le contrat avait changé ; les empreintes des
modèles et des relations étaient identiques. La comparaison de la projection
ne dépend plus de cette identité de déploiement.

Une révision concurrente, un RC manquant, un
record cache non observé ou un journal incomplet est un incident à analyser,
jamais une invitation à recréer du RC, forcer une révision, purger ou modifier
les tables. Maintenir le système ordinaire et conserver les preuves.

Après fin des deux parcours, refaire les recensements de l'étape 1 et vérifier
les cas refusés. Une fois un parcours terminé, une future opération explicite
--restart-scan crée une nouvelle séquence à partir de 0 sans effacer le
registre précédent. Il faut ensuite une nouvelle prévisualisation et une
nouvelle approbation par lot.

Le [lanceur de campagnes approuvées](redundant-displayed-title-campaign.md)
permet, après le pilote et les vues publiques vérifiés, d'approuver une seule
fois jusqu'à 250 pages inspectées. En mode --auto-cache sur lots unitaires,
il déclenche uniquement le worker ordinaire de file après un reçu de
sauvegarde, avec une attente de preuve bornée à 900 secondes par page.
Les contrôles et les règles de récupération restent inchangés.

Le même lanceur offre aussi le mode autonome `--run-all`, avec une autorisation
explicite de politique limitée à la suppression native des titres littéraux
redondants sur un wiki. Les groupes de 250 pages sont enchaînés, chaque lot
étant prévisualisé et approuvé par SHA256 juste avant son exécution native.
Ce mode distinct ne réapprouve aucun refus et n'affaiblit aucune preuve.

Les commandes et la documentation sont versionnées dans le checkout Core :
elles survivent aux prochaines mises à jour Farm. Elles ne constituent pas
une permission permanente d'exécuter un nettoyage sans revue.
