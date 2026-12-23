# Campagnes bornées de suppression des titres redondants

Complément de [la procédure native](redundant-displayed-title-migration.md),
ticket #479. Ne pas utiliser avant le succès du pilote réel et la vérification
des vues Vector et Minerva. Cette commande n'est pas un cron et ne fait aucune
écriture wiki par elle-même. La seule voie d'écriture reste
`MigrateRedundantDisplayedTitles`, avec Wikirobot, le CAS, le journal durable,
les preuves de graphe/cache et l'approbation SHA256 de chaque lot.

Depuis le répertoire Farm, au compte webmaster, sans verrou externe global :

~~~sh
umask 077
python3 extensions/Wikidebates/maintenance/runRedundantTitleCampaign.py \
  --prepare fr --limit 1 --batches 250 \
  > "$HOME/files/redundant-titles-fr-plan.json"
~~~

Cette commande prépare jusqu'à 250 lots d'une page inspectée à partir du
curseur durable actuel, sans l'avancer. Le produit limite × lots est borné
à 250 pages. Les lots jusqu'à 25 pages restent possibles sans --auto-cache. Elle affiche MANIFEST_SHA256 sur stderr.
Le manifeste JSON privé (0600) contient les prévisualisations exactes, l'identité
Wikirobot, wiki, révisions et cibles, le nombre de candidats et les deux commits
Git installés. Examiner le fichier intégralement, puis approuver son SHA256
exact. L'approbation du manifeste couvre uniquement ces prévisualisations
ordonnées, jamais une prévisualisation ultérieure. Après le pilote réel :

~~~sh
read -r MANIFEST_SHA256
python3 extensions/Wikidebates/maintenance/runRedundantTitleCampaign.py \
  --apply "$HOME/files/redundant-titles-fr-plan.json" \
  --sha256 "$MANIFEST_SHA256" --pilot-verified --auto-cache
~~~

Toutes les sous-commandes natives utilisent la même configuration privée
`ArgumentGraphSettings.php` que le lanceur unitaire. Elle active les rapports
de limites du parseur dans le processus CLI uniquement, sans relever les
limites. Ne pas modifier le LocalSettings.php global.

Chaque lot acquiert puis relâche le verrou partagé natif (les déploiements
peuvent se faire entre les lots), vérifie les commits installés et le curseur,
compare une nouvelle prévisualisation au manifeste approuvé puis appelle la
commande native avec son SHA256 exact. La commande native répète elle-même
la comparaison et tous ses garde-fous. Les sorties natives sont transmises
en direct. Ne pas interrompre une sauvegarde native.

Dès que l'updater Farm a enregistré son journal durable `pending.json`,
la campagne refuse de commencer un nouveau lot (contrôle avant et après
acquisition du verrou partagé). Un lot déjà admis termine sa preuve et
son worker normalement ; le cron cache et la récupération native restent
indépendants. La campagne s'arrête explicitement au curseur durable, sans
réapprobation ni reprise automatique. Relancer après la livraison et la
vérification de ce curseur ; un ancien manifeste doit être renouvelé.
Le journal indisponible est traité comme une demande de pause. Aucune
priorité FIFO ni durée maximale absolue d'un lot engagé n'est garantie.

Avec `--auto-cache` (lots d'une page uniquement), après le reçu natif
`result/status=saved` correspondant à la page exacte, le lanceur déclenche
une passe ordinaire de `maintenance/runCacheMaintenance.py queue fr|en`,
avec ses verrous et limites de charge normaux. Le PHP attend jusqu'à 900
secondes pour la preuve après sauvegarde, au lieu de 180, sans modifier
un seul critère d'acceptation. Le verrou partagé est conservé pendant
cette preuve et le worker, puis relâché avant le lot suivant. Le code de
retour du worker ne constitue jamais une validation : seul le reçu
natif complet (graphe, cache, RC robot, révision) autorise la suite.
Si le worker est occupé, le cron ordinaire peut fournir la preuve. Si
la preuve reste absente, la campagne s'arrête pour récupération native,
sans réessayer la suppression ni acquitter un cache manuellement.

Incident du 20 décembre 2026 : page FR 72, révision 298047, deux paramètres
supprimés. La première passe du dispatcher s'est arrêtée sur `graph-deferred`
alors que le graphe venait d'être modifié. Le lanceur redéclenche uniquement
le dispatcher ordinaire si celui-ci retourne précisément ce résultat pour
le wiki attendu, après 30 secondes, jusqu'à cinq passes au total, tant que
la vérification native est active. Une passe déjà démarrée se termine sous
ses propres garde-fous ; aucune nouvelle passe n'est lancée après la fin
native. Ni une erreur du dispatcher ni son succès ne valent validation du
lot. Si la preuve n'arrive pas, le registre reste en attente : suivre la
procédure `--recover` après traitement ordinaire de la file.

Incident du 20 décembre 2026 : page FR 58, révision 298046, suppression
réellement enregistrée et récupérée avec reçu `verified` après traitement
de la file cache. Le parcours automatique reproduit cette coordination
sans élargir le périmètre des modifications approuvées.

Le moindre écart, refus de santé, erreur, changement de révision/cible
(y compris causé par un lot antérieur) ou évolution du déploiement arrête
la campagne sans réapprobation, ni réessai, ni saut. Inspecter le statut natif.
Si pending est non nul, suivre exclusivement la procédure native --recover.
Si pending est nul, établir une nouvelle prévisualisation au curseur durable,
et approuver un nouveau manifeste. Les lots déjà vérifiés ne sont pas rejoués.
Le manifeste n'est pas un journal de reprise : la référence est le registre
du script natif.

Après un manifeste entièrement terminé, préparer le suivant depuis le curseur
durable, jusqu'à la fin du scan. Traiter EN séparément (--prepare en et un
fichier privé distinct). Effectuer ensuite le recensement résiduel indépendant
des deux wikis. Aucun arrêt de cron, purge, suppression d'entrée de cache
ou modification manuelle du registre n'est requis ni autorisé par le pilote.

## Parcours autonome explicitement autorisé

Pour un opérateur qui autorise à l'avance l'intégralité du parcours d'un wiki
selon la politique native **strictement** limitée aux titres littéraux redondants,
le mode `--run-all` propose une autre forme d'approbation que le manifeste
manuel. L'option `--approve-policy redundant-literal-titles-v1` est obligatoire,
ainsi que `--pilot-verified` et `--auto-cache`. Elle n'autorise ni d'autres
modifications, ni l'autre wiki, ni un nouveau scan après la fin. Le script
prévisualise chaque page immédiatement avant sa tentative, valide la structure
du reçu, transmet son SHA256 exact au rédacteur natif, qui refait indépendamment
la prévisualisation, puis vérifie la preuve et le registre durable. Les
prévisualisations complètes approuvées sont conservées dans le journal natif.
Il émet un `campaign-complete` toutes les 250 pages inspectées et poursuit
sans intervention jusqu'au `scan-complete` (la dernière campagne peut être
plus courte). Une page sans candidat avance normalement le curseur.

Les versions installées restent épinglées au début de la session ; un changement
de code, de curseur, de robot, un refus natif, une preuve manquante ou une écriture
en suspens arrête la session, sans réessayer la suppression ni sauter une page.
Un refus ne donne jamais lieu à une réapprobation automatique. Le mode manuel
`--prepare`/`--apply` reste inchangé. Le mode autonome est notamment utile lorsque
les pages déjà modifiées pourraient rendre obsolètes les cibles d'un manifeste
préparé longtemps à l'avance.

Sur un serveur sans tmux, depuis Farm, après récupération de toute tentative
en suspens et vérification du pilote :

~~~sh
umask 077
LOG="$HOME/files/redundant-titles-fr-$(date +%Y%m%d-%H%M%S).log"
nohup python3 -u extensions/Wikidebates/maintenance/runRedundantTitleCampaign.py \
  --run-all fr --approve-policy redundant-literal-titles-v1 \
  --pilot-verified --auto-cache > "$LOG" 2>&1 < /dev/null &
echo "PID=$! LOG=$LOG"
~~~

La session reste active après fermeture du terminal SSH. Conserver le PID et
le chemin du journal ; `tail -f "$LOG"` ne fait qu'afficher le suivi. En mode
autonome SIGINT/SIGTERM adressés au lanceur demandent un arrêt à la prochaine
fin de lot : les sous-processus de vérification et de cache sont isolés du
groupe de terminal et peuvent terminer sans interruption. Attendre le reçu
`scan-stopped` et la fin du processus avant de relancer. Ne jamais utiliser
SIGKILL pour un arrêt ordinaire. Le registre natif reste la seule référence
de reprise ; utiliser la récupération documentée si une tentative reste en
suspens. Une session déjà terminée ne redémarre pas le scan.

## Préparation des caches différée aux crons

Après le pilote réel, l'opérateur peut remplacer `--auto-cache` par
`--defer-cache` dans le parcours autonome. Les deux options sont exclusives.
Le rédacteur conserve la prévisualisation exacte, le CAS, Wikirobot, le
journal durable, les preuves indépendantes du graphe avant/après, la santé
du serveur et la vérification native de la révision et du RC bot. Il exige
toujours d'avoir observé le record de cache direct de la nouvelle révision.
Il n'attend toutefois plus sa disparition et ne lance aucun worker de cache.
Le reçu `verified-cache-deferred` signifie que la modification est vérifiée
mais que la préparation du cache est encore confiée aux crons ordinaires.
`verified` conserve son sens précédent si le record a déjà disparu.

La limite historique de 100 records cache ne s'applique pas dans ce mode
explicitement choisi : la file peut croître et se résorber après le scan.
Les records legacy bloqués, les incompatibilités de révision/schema, la
charge, la santé des crons et les refus du graphe restent bloquants. Les
crons ne sont ni arrêtés ni accélérés. Une ancienne demande directe pour
la même page peut être remplacée par la nouvelle révision via le hook
normal, jamais par un acquittement manuel. Les lots restent unitaires et
la cadence dépend toujours du renouvellement du graphe. Ce mode ne garantit
pas une couverture cache complète à la fin du scan.

~~~sh
nohup python3 -u extensions/Wikidebates/maintenance/runRedundantTitleCampaign.py \
	--run-all fr --approve-policy redundant-literal-titles-v1 \
	--pilot-verified --defer-cache \
	>> "$HOME/files/redundant-title.log" 2>&1 < /dev/null &
~~~

Si une tentative est déjà en suspens, l'opérateur peut explicitement adopter
le même mode pour sa récupération, sans rejouer l'édition :

~~~sh
python3 -B extensions/Wikidebates/maintenance/runRedundantTitleMigration.py \
	--wiki fr --recover --defer-cache
~~~

La récupération exige les mêmes preuves natives et de graphe ainsi que le
record cache exact observé. Un échec ne permet pas de sauter la page.
Le mode strict reste disponible sans cette option. Après `scan-complete`,
observer le drainage de la file par les crons et vérifier la couverture
séparément, avant de clôturer le ticket #479.
