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
python3 maintenance/withFarmDeploymentLock.py --shared --wait 0 -- \
  php maintenance/run.php Wikidebates:MigrateRedundantDisplayedTitles \
  --wiki=fr --expected-wiki=frwikidebates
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
python3 maintenance/withFarmDeploymentLock.py --shared --wait 0 -- \
  php maintenance/run.php Wikidebates:MigrateRedundantDisplayedTitles \
  --wiki=fr --expected-wiki=frwikidebates --after=0 --limit=1 \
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
   et --expected-wiki=frwikidebates par --expected-wiki=enwikidebates. Le
   registre EN est indépendant. Aucun script de boucle aveugle ne doit
   réapprouver les empreintes.

## Arrêt, reprise et preuve

En cas de refus avant sauvegarde, si le statut indique pending=null, ne pas
lancer --recover : aucune tentative native n'est en suspens. Diagnostiquer
le lot exact sans autorisation ni édition (exemple du pilote bloqué,
curseur 27) :

~~~sh
python3 maintenance/withFarmDeploymentLock.py --shared --wait 0 -- \
  php maintenance/run.php Wikidebates:MigrateRedundantDisplayedTitles \
  --wiki=fr --expected-wiki=frwikidebates --after=27 --limit=1 --diagnose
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
le record, modifier le curseur, ni relancer un lot précédent. Avec le même
code installé, lancer une récupération (lecture des preuves ; aucune nouvelle
révision) :

~~~sh
python3 maintenance/withFarmDeploymentLock.py --shared --wait 0 -- \
  php maintenance/run.php Wikidebates:MigrateRedundantDisplayedTitles \
  --wiki=fr --expected-wiki=frwikidebates --recover
~~~

Si la révision d'origine est toujours exactement courante et qu'aucun résultat
n'atteste une sauvegarde, l'intention est close sans modification, et une
nouvelle prévisualisation/approbation est requise. Si une révision est
effectivement enregistrée, le récupérateur contrôle les deux hashes, parent,
auteur, commentaire, RC bot, la preuve de graphe conservée et le record cache.
Il n'avance qu'après preuve. Une révision concurrente, un RC manquant, un
record cache non observé ou un journal incomplet est un incident à analyser,
jamais une invitation à recréer du RC, forcer une révision, purger ou modifier
les tables. Maintenir le système ordinaire et conserver les preuves.

Après fin des deux parcours, refaire les recensements de l'étape 1 et vérifier
les cas refusés. Une fois un parcours terminé, une future opération explicite
--restart-scan crée une nouvelle séquence à partir de 0 sans effacer le
registre précédent. Il faut ensuite une nouvelle prévisualisation et une
nouvelle approbation par lot.

Les commandes et la documentation sont versionnées dans le checkout Core :
elles survivent aux prochaines mises à jour Farm. Elles ne constituent pas
une permission permanente d'exécuter un nettoyage sans revue.
