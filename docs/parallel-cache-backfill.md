# Remplissage HTML parallele exceptionnel

**Commande opt-in, sans effet sur les crons ordinaires.** Ne pas utiliser avant
validation de la PR et des tests. Ne pas supprimer les caches, les verrous, les
curseurs ou les modifications locales pour repartir de zero.

## Architecture et securite

- Un seul superviseur par wiki detient le verrou exclusif habituel de
  CachePreparationQueue. Le balayage quotidien refuse un journal parallele
  inacheve.
- Les processus travailleurs detiennent chacun un verrou de plage independant,
  balayent les page_id en ordre croissant et publient un checkpoint atomique
  apres la verification de leurs phases Vector, Minerva et Lecture.
- Le curseur global reste en retrait de toute plage inachevee. Il n'est remis
  a zero que lorsque toutes les plages du cycle ont ete epuisees.
- Une reprise conserve les plages et refuse les anciens jetons de processus.
  Elle refuse egalement une signature de configuration des caches differente.
- Les mutations de pages continuent d'ecrire dans la file, avec generation
  et confirmation semantique. Les pages non pretes ne sont pas acquittees.
- La protection anti-doublon de rendu par page ne prend PAS le verrou de courte
  duree reserve aux hooks d'edition.
- Les fichiers HTML sont toujours prepares par les commandes deja securisees.
  Les controles d'identite publique et de revision sont inchanges.
- Les erreurs HTTP et les retours inconnus ne sont jamais des succes.

## Prerequis

MediaWiki 1.43 / PHP 8.4, extension cURL, proc_open, Linux /proc/meminfo,
stockage prive de preparation par wiki et commandes existantes Vector, Minerva
et Lecture operationnelles.

Verifier au prealable les modifications Git locales, la configuration du
repertoire prive et la reponse HTTP du site public depuis le serveur. Ne
jamais desactiver Cloudflare ou CrawlerBurstProtection pour accelerer les GET.

## Lancement explicite

Depuis la racine MediaWiki :

    php maintenance/run.php Wikidebates:prepareParallelCaches \
    	--wiki=fr \
    	--execute \
    	--workers=4 \
    	--minerva-devices=android,iphone \
    	--minerva-delay-ms=250 \
    	--max-load=10 \
    	--reserve-mb=2048 \
    	--max-health-ms=2500 \
    	--max-db-ms=500 \
    	--max-seconds=28800 \
    	--health-title="Titre public existant"

Commencer par un seul wiki, puis etudier le second. Le superviseur lance
ses propres enfants : ne pas lancer plusieurs exemplaires concurrents de
backfillDailyCaches.sh.

Les permissions de debut de nouveaux rendus sont ajustees en fonction de la
charge sur une minute, de la memoire disponible, du code HTTP, de la latence
publique et de la latence d'une requete SQL indexee sur la base primaire. Une degradation importante donne zero permission sans abandonner les
phases deja en cours. La reprise est progressive.

Pour prendre egalement en compte la file d'attente PHP-FPM, fournir
l'option --fpm-status-url=http://127.0.0.1:PORT/STATUS?json. Le statut doit
etre expose uniquement en loopback et fournir la sortie JSON standard de
PHP-FPM. S'il a ete configure mais devient illisible, les nouveaux rendus
sont suspendus. Sans endpoint disponible, la charge FPM est estimee
indirectement par la latence publique, pas par un compteur PHP-FPM.

Une erreur HTTP 429 ou 500/502/503/504 de rendu peut donner lieu a deux
nouvelles tentatives maximum. Une pause partagee entre les travailleurs
empeche d'amplifier une surcharge. Chaque tentative reverifie la revision
et la visibilite anonyme. HTTP 403, NO_HEADER et les sorties inconnues
restent des echecs a inspecter ; ils ne font pas avancer les curseurs.

## Titres depassant la taille d'un fichier Vector natif

MediaWiki 1.43 encode le titre entier dans un composant du nom de fichier
HTMLFileCache, suivi de .html ou .html.gz. Sur Linux, le composant du nom
ne peut normalement pas depasser 255 octets. Un titre valide dans MediaWiki
peut franchir ce seuil apres encodage URL (notamment les accents).

L'outil Vector verifie la longueur du composant natif avant tout rendu ou
ecriture. Il rapporte SKIPPED_FILENAME_TOO_LONG, qui n'est pas une erreur
et n'invente pas de fichier Vector. Les phases Minerva et Lecture restent
soumises a leurs propres controles normaux : elles peuvent toujours utiliser
leurs caches s'ils sont compatibles avec le titre. Aucun chemin de cache
natif n'est renomme ou raccourci artificiellement.

Une veritable erreur de stockage (WRITE_FAILED) ou de rendu reste bloquante,
et une commande enfant Vector qui quitte avec un code 1 conserve desormais
un diagnostic interne connu, sans exposer ses messages d'erreur arbitraires.

## Sortie imprevisible d'un processus enfant

Le superviseur distingue desormais l'etat reelement termine d'une plage
(checkpoint `done` confirme) du code de sortie rapporte par PHP. Sur PHP 8.4,
`proc_get_status()` peut rendre `exitcode=-1` (signal ou code non disponible).
`proc_close()` est egalement examine et le signal est rapporte explicitement.

Si la plage n'est PAS terminee et que l'etat global est sain, le superviseur
relance au plus deux fois ce processus avec la meme session et la meme plage
de pages. Il ne valide ni fichiers ni pages en cas de sortie inconnue.
La file des editions peut elle aussi etre relancee si une autre plage reste
a traiter. Si la plage est deja terminee (ou si l'arret global est demande),
un code de sortie indisponible ne transforme plus un travail reussi en echec.

Chaque terminaison produit un evenement `worker-exit` comprenant `worker`,
`exit_code`, `signal`, `action`, et `restarts` sans exposer de titre, URL ou
sortie du sous-processus. Apres epuisement des reprises, le checkpoint passe
en `failed` et retient la cause et le nom de la plage. Les controles HTTP,
base de donnees, ressources et ACL restent inchanges.

## Erreurs locales : poursuivre sans masquer les lacunes

Une erreur sur une page ne doit pas immobiliser tout un wiki. Si la
preparation echoue apres les tentatives bornees, le balayage :

- conserve la cause dans un dossier prive /parallel/page-errors (ID, revision,
  code interne uniquement, jamais de titre, URL, sortie HTML ni message PHP) ;
- ajoute la page a la file persistante des reprises, sans effacer ou remplacer
  une generation de modification plus recente ;
- n'avance son checkpoint de plage qu'APRES preuve de cette mise en file ;
- journalise un evenement scan-deferred avec le motif et comptabilise une
  page deferred, distincte des caches crees, des pages terminees et des
  exclusions de politique de cache ;
- poursuit les pages suivantes. Au bout de 12 erreurs consecutives dans
  une meme plage, l'erreur est consideree comme potentiellement generale et
  provoque un arret de securite pour investigation.

Une erreur du travailleur de la file de modifications ne supprime aucun
element de cette file et ne stoppe plus tout le superviseur. Les reprises
sont espacees et les generations plus recentes restent prioritaires.

Les arrets globaux existants (indisponibilite HTTP de controle, ressources,
configurations incoherentes, acces et protections) restent actifs. Le
remplissage peut se terminer avec des pages deferred : ces pages ne sont
PAS declarees cachees. Le cron quotidien reprend la file lorsque FR et EN
sont termines. Il n'interrompt plus son lot complet pour une erreur isolee
sur une page deja en attente.

Pour lister les erreurs et leur etat, sans declencher de rendu :

    php maintenance/run.php Wikidebates:prepareParallelCaches --wiki=fr --report-errors
    php maintenance/run.php Wikidebates:prepareParallelCaches --wiki=en --report-errors

Pour envoyer un recapitulatif deduplique au maximum une fois par heure,
au destinataire fixe erreurcache@wikidebats.org :

    php maintenance/run.php Wikidebates:prepareParallelCaches \
    	--wiki=fr --report-errors --mail-errors

L'envoi utilise le Mailer MediaWiki configure sur le serveur. Il n'est
jamais effectue par les travailleurs de rendu. Une erreur d'envoi ne
supprime pas les evenements ni ne bloque la preparation. La premiere alerte
et les nouveaux problemes sont resumes avec le nombre de pages affectees
et jusqu'a trente identifiants, revisons et motifs ; les rapports inchanges
ne sont pas renvoyes. Aucun email n'est envoye sans planification explicite
de cette commande.

## Pages explicitement non cacheables

Une page dont la sortie anonyme refuse la mise en cache, notamment par le mot
magique __NOCACHE__, ne doit pas bloquer le balayage. Lorsque Vector a
explicitement ignore le cache et que toutes les variantes Minerva demandee
renvoient BYPASS-parser-expiry, la phase Lecture est ignoree, et la page est
journalisee comme skipped-cache-policy au lieu de complete. La source wikitexte
n'est pas lue pour faire une recherche naive du mot magique : le refus repose
sur la politique effective du parseur.

Si page_touched change pendant ces requetes, la page est revalidee contre
PRIMARY (identite publique et revision inchangée) avant tout saut. Aucun
fichier n'est declare cree sur la base d'un simple BYPASS. Cette meme
regle est appliquee au coordinateur quotidien pour qu'il n'arrete pas le
curseur apres une exclusion NOCACHE verifiee. Les erreurs HTTP,
les refus ACL et les pages avec des fichiers Vector ou Minerva effectivement
crees ou reutilises n'entrent pas dans cette exception. L'etat du balayage et
la file de modifications ne sont jamais remis a zero.

Quand une page change d'identite pendant la creation (revision ou page_touched),
le balayage reinterroge la base PRIMARY et refait toutes les phases de la
page avec la nouvelle revision. Au plus deux nouvelles tentatives courtes
sont autorisees par page, sans relacher les controles ACL/RevDel. Les refus
explicites de cache (par exemple SKIPPED_NONCONTENT et BYPASS-parser-expiry)
restent des exclusions normales et ne sont pas forces. Si l'identite demeure
instable, le journal s'arrete sans marquer la page terminee ; consulter
le premier evenement scan-error dans le journal avant une nouvelle reprise.


## Journaux et commandes de controle

    umask 077
    mkdir -p -m 700 /home/users/webmaster/files/cache-preparation/wikidebates/logs

    nohup php maintenance/run.php Wikidebates:prepareParallelCaches \
    	--wiki=fr --execute --workers=4 \
    	--minerva-devices=android,iphone --minerva-delay-ms=250 \
    	--max-load=10 --reserve-mb=2048 --max-health-ms=2500 \
    	--max-db-ms=500 \
    	--max-seconds=28800 \
    	--health-title="Titre public existant" \
    	> "/home/users/webmaster/files/cache-preparation/wikidebates/logs/parallel-fr-$(date -u +%Y%m%dT%H%M%SZ).jsonl" 2>&1 < /dev/null &
    echo "Superviseur PID : $!"

    php maintenance/run.php Wikidebates:prepareParallelCaches --wiki=fr --status
    php maintenance/run.php Wikidebates:prepareParallelCaches --wiki=fr --stop

L'arret propre est traite a la frontiere des pages. Pour reprendre, relancer
avec les memes options --workers et la meme configuration des caches. Le
checkpoint persiste les phases terminees, les erreurs, les creations et
reutilisations Vector/Minerva/Lecture et les debits observes. Les identifiants
de page etant discontinus, un ETA fonde seulement sur leur maximum serait
trompeur : ne pas inventer de nombre de pages restantes.

Le mode --queue-only du coordinateur ordinaire peut servir les edits directs
pendant une pause, lorsque le verrou du superviseur est libere. Un cycle
entierement termine autorise un nouveau cycle explicite avec --new-cycle.

## Limites de validation

Les tests d'integration GitHub utilisent un environnement MediaWiki 1.43.11
jetable sous PHP 8.4, SQLite, plusieurs processus PHP et de vrais caches
Vector, Minerva et Lecture. Ils ne remplacent PAS une mesure A/B du debit,
du temps de reponse et de la saturation PHP-FPM/MariaDB sur le serveur 12
coeurs. La borne optimale de travailleurs doit etre etablie lors de ces
mesures sans perturber les sites publics.


## Candidat expérimental avec graphe SQL certifié

La préparation parallèle avec lecteur SQL nécessite maintenant l'option
explicite `--reviewed-graph`. Ce mode a passé les essais indépendants MariaDB et HTTP FR/EN avec
Minerva amont et le fork privé. Il reste **à valider en production sur un
périmètre borné**. Ne pas l'ajouter aux crons
ni l'utiliser sur la production tant que la procédure de reprise et les
mesures de santé ne sont pas validées.

Le superviseur réserve le contrat et la génération propre actuels, sans
lier le travail à l'ancienne date d'expiration du bail. Chaque travailleur
ouvre cette même fenêtre avant les phases de chaque page ; le coordinateur
conserve les contrôles de génération, de révision, de visibilité et de preuve
propres aux caches. Un renouvellement du même bail reste compatible.
Une transition, un contrat différent ou une fenêtre indisponible demande
l'arrêt de toute la session, sauf pour la reconstruction intégrale non expérimentale décrite ci-dessous. Une page reportée pour le graphe ne consomme
pas de retry, ne crée pas d'erreur locale et n'avance pas sa plage.

Les permis démarrent à zéro avant le premier contrôle de santé. Le mode
expérimental exige 2 ou 3 permis maximum, un seuil de charge de 4 au plus,
2048 Mio de RAM disponible au minimum, un contrôle HTTP de 2500 ms au plus
et un contrôle SQL de 500 ms au plus. Un permis est réservé au consommateur
des modifications directes. Avec trois permis sains, deux plages historiques
peuvent donc travailler en plus du consommateur de la file. Le contrôleur
ne redémarre pas après une pause dure lorsque la charge reste au-dessus du
seuil. Ces seuils sont des bornes prudentes de test, pas une preuve de
capacité du serveur.

Après collecte effective de tous les enfants, un arrêt incomplet devient
`paused`, avec `pause_reason: graph-deferred` ou `stop-requested`.
Il conserve toutes les plages, ne marque pas le cycle terminé et ne
déclenche pas de fausse alerte de superviseur abandonné. Une disparition
du superviseur avant collecte reste détectée comme incident. Un ancien
jeton ne peut ni modifier le checkpoint ni interrompre une nouvelle session.

Une reprise explicite ouvre une nouvelle génération propre, mais exige
les mêmes plages, paramètres d'identité des caches, contrat, certification
HTML, environnement de rendu et variantes mobiles. Si ces derniers ont
changé, la reprise est refusée. Le retrait contrôlé ci-dessous permet de reprendre
le balayage ordinaire sans hériter de la progression obsolète. La file
directe reste disponible en `--queue-only` lorsqu'aucun superviseur ne
détient le verrou. Ne pas transformer manuellement un journal inachevé en
cycle terminé. Un balayage terminé indique un parcours, pas une garantie
de couverture admissible de toutes les pages après des éditions ultérieures.

Validation du candidat : les campagnes Ferme 48388626002 et Minerva privé
48389766276 ont confirmé sur les deux langues la modification réelle d'un
ancêtre pendant un rendu HTTP, le renouvellement du même bail, l'exclusion
du travailleur ordinaire, la suspension sans avancer le curseur, le refus
de reprendre sur le graphe sale, la reprise après réparation/certification,
les HIT HTTP et CLI des trois variantes et la réutilisation Lecture.
Ce scénario fait partie du laboratoire HTTP ordinaire.
Le test CLI de retrait a également réussi ; la sonde de stockage 48388548002
confirme les liens physiques non écrasants FR/EN en production.
Il reste à observer l'arrêt sur budget temporel en mode certifié, et à mesurer
le débit et les ressources, notamment la latence publique et la contention
SQL/PHP, sur des essais bornés avant toute planification permanente.
Aucune activation, modification de TTL ou installation de cron n'est
incluse dans ce candidat.


### Retrait explicite d'un cycle incompatible

Un changement de contrat, de profil ou de configuration peut rendre le
checkpoint incompatible avec la reprise. Ne pas supprimer le journal,
modifier manuellement les plages ni annoncer un cycle terminé.

1. Demander l'arrêt avec `--stop`, puis contrôler la disparition des
   travailleurs. Lire `--status` : un checkpoint inachevé expose une
   `retirement_reference` de 64 caractères qui identifie son état exact.
2. Appeler séparément `--retire-cycle=<retirement_reference>`. La commande
   refuse un état modifié depuis l'inspection, une session encore active,
   ou un verrou de travailleur encore détenu, y compris par un orphelin.
3. Le checkpoint d'origine est archivé dans le répertoire privé parallel
   sans écraser d'archive existante. Le curseur quotidien revient à zéro,
   puis le journal passe à `retired`, jamais à `complete`.
4. Le parcours ordinaire peut repartir de zéro avec les vérifications
   d'admissibilité normales. Un nouveau parcours parallèle exige encore
   `--new-cycle` et les validations du mode concerné.

Aucun fichier HTML, fragment, enregistrement de file ni journal d'erreur
n'est supprimé. Les caches encore admissibles restent réutilisables.
L'opération est relançable après interruption : tant que le dernier
checkpoint n'est pas publié, l'ancien verrou logique bloque le scan
ordinaire. Répéter une retraite déjà réussie ne recule pas un curseur
quotidien qui a avancé depuis. La présence d'un état `retired` indique
un abandon explicite de la progression ancienne, pas une couverture
complète. Les liens physiques du stockage privé ont été vérifiés par des fichiers
jetables, sans toucher les checkpoints réels. Le scénario CLI de retrait
est testé en laboratoire ; ne pas retirer un cycle réel sans nécessité.


### Essai borné distinct du remplissage intégral

Le mode expérimental `--trial` est réservé au superviseur `--execute
--reviewed-graph`, avec un budget explicite de 600 à 1800 secondes. Il
requiert un checkpoint historique préexistant ; un nouveau test exige
`--new-cycle` sur un checkpoint terminal. Les verrous, les seuils de santé,
les preuves et la priorité des éditions restent identiques. Ne pas ajouter
ce mode aux crons avant validation de production.

Après arrêt propre et collecte de tous les enfants, le journal passe à
`trial-ended` (motif `stop-requested`, `graph-deferred` ou `range-exhausted`).
Il conserve les compteurs et les plages mais ne publie **aucune** progression
du test dans le curseur quotidien, même si toutes les plages sont épuisées.
Le balayage normal peut reprendre au curseur initial et vérifier à nouveau
les fichiers créés. Un échec ou un superviseur disparu reste bloquant, avec
les mêmes procédures de reprise ou retrait explicite ; ne pas maquiller un
échec en fin de test. Une reprise d'un test inachevé exige toujours `--trial`
et les mêmes plages et signature. Archiver les rapports avant un nouvel
essai ; les pages déjà préparées peuvent influencer la comparaison.

Vérifier également les consommateurs externes de `--status` avant livraison :
ils doivent distinguer un test terminé du remplissage complet. Aucun
changement d'ordonnancement privé, de TTL ou de profil HTML n'est fourni.

### Deux régimes, plafond actif indépendant des plages (candidat expérimental)

Le nombre `--workers` fixe les plages du journal. Un superviseur SQL certifié
peut désormais préciser `--regime=maintenance --active-workers=2` (ou 3)
avec un nombre de plages plus élevé, sans repartitionner les checkpoints.
Sans ces options explicites, les limites du pilote restent inchangées.

Le régime massif est réservé à `--regime=massive --trial` ou à une
reconstruction intégrale manuelle `--regime=massive --full-sweep` (sans `--trial`).
Il exige des valeurs explicites pour `--workers`, `--active-workers`,
`--max-load` et `--max-seconds`. Le superviseur borne la capacité CPU
par l'affinité et les quotas cgroup v2 observables, conserve deux CPU logiques
de marge, limite les permis aux plages existantes (16 au maximum), et garde
les mêmes seuils RAM, HTTP, SQL et le permis réservé aux modifications.
Une observation CPU indisponible ou incohérente interdit le régime massif.
Les processus de plages inactives peuvent toutefois rester en mémoire ;
les permis ne sont pas une réservation CPU ni une isolation des visiteurs.

Les plafonds locaux 2, 3, 4, 6, 8, 9 doivent être étudiés successivement
sur le serveur à 12 CPU logiques, avec arrêt dès dégradation ou refus HTTP.
Le dernier plafond représente 10 préparations pour la ferme lorsque le
coordinateur de l'autre wiki travaille également. Ne pas
lancer deux superviseurs massifs simultanément. L'intégration au dispatcher,
le budget commun FR/EN, le contrôle des processus orphelins inter-wikis,
la pression PHP-FPM et le choix automatique du régime par couverture restent
des conditions préalables à l'activation permanente. Cette branche ne doit
pas être déployée ni fusionnée avant ces validations et la résolution du
blocage du dispatcher privé. Aucun TTL ni cache n'est supprimé.

#### Budget commun FR/EN (candidat, non activé)

Configurer le même répertoire privé existant (0700), hors racine web, via
`WikidebatesCachePreparationFarmDirectory` sur les deux wikis, après preuve
que les deux chemins désignent le même inode et que les anciens processus
ont été collectés. La valeur par défaut `false` conserve le comportement
antérieur, mais interdit le régime massif.

Un seul superviseur parallèle peut détenir le verrou commun. Au démarrage,
il vérifie que les gardes FR et EN sont libres avant de créer ou reprendre
un journal. Après publication de sa session, il libère la garde de l'autre
wiki, qui peut servir ses modifications par le coordinateur quotidien.
Les enfants conservent leur garde locale partagée jusqu'à leur sortie ;
les coordinateurs quotidiens prennent cette garde en exclusif. Une ancienne
session ne peut rejoindre un nouveau superviseur. Une disparition du parent
ne libère pas les gardes détenues par les enfants. Un démarrage concurrent
ou une garde occupée refuse la préparation sans avancer le curseur.

Sur 12 CPU logiques, la première politique réserve deux CPU aux autres
services et un permis au coordinateur ordinaire de l'autre wiki : plafond
local 9, dont 1 pour les modifications et 8 historiques ; plafond commun
10, sans affectation exclusive de CPU. Le plafond de 10 décrit désormais
le budget de la ferme, pas celui d'un seul superviseur. Les outils de rendu
manuels hors coordinateurs ne participent pas à cette garantie et doivent
être exclus pendant les essais. L'activation sur un seul wiki ne prouve
pas l'exclusion inter-wikis : la vérification coordonnée du réglage est
obligatoire avant toute mise en service. Les crons et le dispatcher privé
restent inchangés.

Les descripteurs du superviseur sont fermés lors des exec des enfants.
Les gardes effectivement acquises par un coordinateur quotidien ou un
travailleur restent en revanche héritables par ses sous-processus de rendu :
une disparition du travailleur ne doit pas rendre son rendu orphelin invisible
au prochain superviseur. Ce comportement est vérifié sur de vrais processus
PHP jetables et dépend du modèle Linux/exec testé ; aucune promesse de
compatibilité avec un autre système d'exploitation n'est faite.

#### Choix du régime à partir de la couverture (prévisualisation seulement)

Le calcul est partagé dans `ParallelBackfillRegimePolicy`. Il n'exécute
aucun rendu, ne modifie aucun journal et ne choisit pas un nombre de workers.
Les deux commandes de diagnostic du superviseur utilisent `--reviewed-graph`
et ne peuvent pas être combinées avec `--execute` ni avec les options de
préparation. `--regime-context` rapporte la signature du contexte et la
génération propre. Un collecteur local de confiance doit vérifier la même
version exacte du logiciel, capturer ce contexte avant et après chaque audit,
et ne transmettre que des observations complètes avec contexte inchangé.
Le contexte n'est ni une preuve de provenance du rapport, ni une autorisation
de rendu. Le collecteur de production reste à raccorder et valider.

`--regime-preview` lit au maximum 64 Kio de JSON sur stdin :
`current_regime` (`maintenance` ou `massive`) et `observations`, une liste
ordonnée de deux objets. Chaque objet contient `context` (le contexte exact),
`started_at`, `finished_at` (secondes Unix), `seed` (distinct d'un audit à
l'autre), `mode: html`, `complete: true`, `profile_aware: true`, `groups`
(les deux strates du rapport d'admissibilité conjointe, avec `population`,
`selected`, `checked`, `excluded_or_changed`, `variants` et `joint`), et
`queues` (totaux FR/EN par identifiant de wiki). Les audits doivent porter
sur 200 pages par strate, ou toute la strate si elle est plus petite.
Ils sont séparés d'au moins une minute, durent au plus cinq minutes chacun,
remontent à moins de 30 minutes et le dernier à moins de cinq minutes.

La politique pondère les strates par leur population, garde les exclusions
et les observations incertaines dans le dénominateur, et soustrait une borne
supérieure des refus de preuve SQL des pages présentant une lacune. Une
lacune candidate n'est pas une garantie de cacheabilité. Deux observations
avec au moins 60 % de lacunes candidates et une estimation d'au moins 1 000
pages candidates permettent de recommander le régime massif ; deux mesures
avec au moins 90 % de pages entièrement admises recommandent le retour à
l'entretien. Entre les seuils, conserver le régime déclaré. Des refus de
preuve ou autres observations douteuses dépassant 5 %, une augmentation
marquée de l'une des files, une preuve périmée ou une pression sur les
ressources ramènent la recommandation à l'entretien. Les estimations ne sont
ni un recensement ni des HIT visiteurs ; ne pas additionner files et lacunes.

La prévisualisation réutilise les lectures CPU, RAM et latence SQL du
superviseur, sans lancer de GET HTTP. Elle est destinée aux frontières de
lots collectés, pas à l'augmentation des permis d'un superviseur actif.
Les seuils sont des valeurs initiales prudentes à calibrer. Les contrôles
HTTP/PHP-FPM et le budget commun des deux wikis restent obligatoires pour
une exécution réelle ; ce rapport ne peut jamais l'autoriser. Le passage
automatique effectif, la provenance durable des observations, l'intégration
au collecteur et au dispatcher restent à valider avant activation.

#### Périmètre intégral des essais de reconstruction

Avec `--trial`, `--full-sweep` crée les plages depuis l'identifiant zéro
au lieu de prendre pour origine le curseur ordinaire, sans modifier ce dernier.
Les nouveaux cycles indépendants `--full-sweep` ciblent uniquement les pages
non redirigées de l'espace principal, comme l'échantillon de couverture.
La borne supérieure initiale est calculée sur ce même ensemble.
Le journal indique `historical_scope: main-v1` et la signature inclut ce
périmètre ; les anciens journaux sans ce champ restent tous espaces.
Une reprise d'un ancien cycle intégral inachevé avec le nouveau périmètre
est refusée : ne jamais adopter ses anciennes positions sous une autre
signature. Une page déplacée hors du périmètre entre le lot SQL et le
traitement est reportée à la frontière du graphe, sans acquittement.
La file directe conserve tous les espaces et les mêmes contrôles ; les
caches techniques restent à traiter par l'entretien ordinaire. Les refus
hors espace principal ne doivent pas être confondus avec un échec du
benchmark historique. Les rapports indiquent le périmètre historique
séparément des opérations de file directe. Le journal conserve séparément
`start_after` (origine des plages) et `trial_cursor_before` (curseur ordinaire
à préserver). Une reprise doit conserver le même périmètre, la même géométrie
et le même curseur ordinaire ; une divergence interdit la fin normale de
l'essai. Les anciens journaux sans ce champ conservent leur sémantique.
Un essai borné peut s'arrêter avant la fin des plages : il ne constitue pas
une reconstruction intégrale terminée. Aucun changement de la politique
de reprise ou de retraite explicite d'un essai échoué n'est introduit.
La reconstruction permanente et le choix automatique des cycles restent
soumis aux validations du dispatcher et aux mesures en production.

#### Mesure des pages distinctes durant un essai

Le superviseur collecte sur les pipes stdout existants des événements privés
après chaque validation durable d'une page historique ou acquittement de
file directe. Il ne conserve ni ne publie la liste des identifiants dans
son rapport : seuls les agrégats sont exportés. Les autres diagnostics
continuent à être transmis. Cette instrumentation est limitée aux essais.

`page_measurements.status=reconciled` signifie que les quatre compteurs
observés correspondent exactement aux deltas du journal pour cette session
(`completed`, `skipped`, `deferred`, `queue_acknowledged`). Les plages sont
contrôlées et les événements du balayage doivent être croissants. Les
acquittements répétés et communs aux deux sources comptent plusieurs
opérations mais une seule page distincte. Un événement perdu (par exemple
après la mise à jour durable et avant l'écriture du pipe), incohérent,
incomplet ou au-delà du budget de 200 000 événements invalide uniquement
la mesure, pas le checkpoint. `unavailable` ne doit jamais être interprété
comme zéro page. Les comptes distincts sont limités à la session observée,
non cumulables entre reprises sans déduplication et ne démontrent ni la
couverture ni l'admissibilité persistante des caches. Les compteurs de
créations et de réutilisations par phase restent distincts.

Le laboratoire HTTP MariaDB FR/EN conserve l'essai collecté ordinaire et
ajoute un essai depuis zéro avec arrêt après progression, puis contrôle
la reprise réelle du curseur ordinaire. Les témoins
`full_sweep_preserved_cursor` et `distinct_page_measurements` doivent
être présents dans les validations publiques et privées du candidat exact.
Ces tests ne requièrent pas une reconstruction complète de la production.

#### Production d'une observation de régime (candidat, lecture seule)

`prepareParallelCaches --reviewed-graph --regime-observation --wiki=fr`
(ou `en`) produit une observation ou `observation: null`. Réutilise la
mesure passive précédemment exercée, maintenant dans le candidat : lecture
des mêmes clés de profil que le préchauffage, verrous existants non bloquants,
validation exacte des entrées, preuve SQL, échantillon de 200 par strate.
Les empreintes Git des validateurs privés directement réutilisés sont
figées pour ce candidat (Core et MinervaFileCache de la Ferme #694) ; une
version inconnue refuse la mesure, ne doit pas être acceptée en modifiant
simplement les empreintes sans revue et tests. Aucun appel de rendu, de
publication HTML ou d'acquittement. Les deux totaux de file sont mesurés
par le diagnostic existant et son lanceur borné, avec les effets ordinaires
des verrous de cette inspection, pas des écritures de contenu. Les mesures
restent non atomiques ; elles ne sont pas un taux de HIT visiteurs.

Exécuter uniquement sous le verrou partagé de déploiement existant. Le
collecteur vérifie le contexte SQL et la signature avant/après et refuse
les observations incomplètes ; la graine est aléatoire et distincte. Un
producteur de confiance doit conserver deux observations séparées d'au
moins une minute et les transmettre à `--regime-preview` sur le même
runtime exact. Le résultat ne déclenche jamais une préparation. La
persistance et le raccordement au dispatcher restent à réaliser ; aucune
nouvelle cron ou activation de régime ne fait partie de ce candidat.

Le laboratoire HTTP doit aussi attester `passive_paired_coverage` : le
collecteur observe un argument dont les trois variantes HTTP et Lecture
ont déjà été admis, sans modifier le checkpoint, changer le contexte SQL
ni déclencher de nouveau rendu. Ce test porte sur le lecteur d'audit réel,
pas encore sur le passage automatique du régime en production.


#### Conservation des observations (candidat, conseil uniquement)

Sous le même verrou partagé de déploiement, `prepareParallelCaches
--wiki=fr --reviewed-graph --regime-refresh` conserve au plus deux
observations dans le répertoire parallèle privé du wiki. Une nouvelle
collecte ne démarre pas moins d'une minute après la précédente, même entre
processus. Une mesure échouée, un contexte indisponible, une signature
ou un wiki différent casse la chaîne de preuves. Deux observations complètes
peuvent provenir de générations propres successives du même contrat de
collecte, dans l'ordre non décroissant et sans génération future. Chaque
collecte et le contrôle final de santé gardent leur contexte exact ; cette
souplesse ne confère aucune autorité de lecture ou de publication. Un verrou non bloquant empêche les collectes concurrentes ;
l'état est publié par remplacement atomique et ne modifie ni le checkpoint
ni le curseur ordinaire. Une interruption pendant la collecte laisse
une tentative persistante sans recommandation massive. Les ressources et
le contexte sont vérifiés à nouveau avant toute recommandation.
L'état ne contient aucune autorisation d'exécution. Ce mode reste
explicitement demandé ; aucun cron, benchmark ou régime massif automatique
n'est activé par ce candidat.


La signature des observations inclut également les sources du collecteur,
de la politique et de son état persistant, avec revalidation des empreintes
des validateurs et des services de cache activés. Un déploiement modifiant
ces sources ne peut donc pas réutiliser une ancienne paire.

Le balayage existant dispose d'un pilote de collecte explicite :
`WD_CACHE_WINDOW_REGIME_OBSERVATIONS=1` avec
`WD_CACHE_WINDOW_DEPLOYMENT_LOCK=1`. Avant un lot, s'il reste au moins
1200 secondes dans la fenêtre, il peut actualiser le conseil sous le verrou
partagé par commande. Le résultat est réduit à des champs autorisés ; une
observation indisponible ne bloque pas l'entretien ordinaire. Le conseil
n'est jamais utilisé pour lancer un superviseur parallèle par ce script.
Le défaut reste 0 ; aucune modification de crontab n'est prévue ici.


#### Reconstruction intégrale reprenable (pilote explicite)

`--full-sweep` sans `--trial` est désormais un cycle de reconstruction
distinct et reprenable. Le régime maintenance conserve 2–3 préparations
et un maximum de 1800 secondes. Le régime massif manuel accepte un plafond
explicite dans l’enveloppe CPU existante et un budget de 600 à 86400 secondes;
il exige le helper partagé de déploiement. Le verrou commun FR/EN est obligatoire. Une nouvelle
reconstruction requiert un checkpoint historique précédent et
`--new-cycle` ; une reprise ne doit pas comporter `--new-cycle`.
La géométrie des plages, le seuil supérieur initial des IDs, la signature,
le périmètre `historical_scope` et `reconstruction_cursor_before` doivent correspondre.
Les observations et le plan de reconstruction automatique utilisent la même
signature principale, jamais les anciennes preuves tous espaces. Le curseur ordinaire
reste inchangé même après épuisement de la reconstruction. Les traitements
directs continuent avec les protections existantes. Ce n'est pas un essai
collecté : un arrêt laisse un checkpoint reprenable, jamais un succès
intégral. Une modification de signature refuse la reprise et exige la
procédure de retrait explicite existante ; aucune adoption de l'ancien
frontier n'est permise. Les nouveaux IDs restent à la charge de la file
directe et des cycles ultérieurs.

Pour cette reconstruction uniquement, la génération propre est épinglée
par page et non plus pour toute la session. Une transition ordinaire du
graphe ne retire pas le checkpoint : les nouvelles préparations attendent,
les préparations interrompues ne franchissent pas leur frontière et le
superviseur publie `graph_waiting` avec zéro permis. Une nouvelle
génération propre du même contrat permet la reprise des mêmes plages.
Une indisponibilité continue de 180 secondes déclenche l'arrêt protégé.
Les preuves de publication, la visibilité, les révisions, la signature
de cache et les contrôles de santé ne sont pas assouplis. Les essais
et le balayage historique strict restent épinglés par session.

Exemple de reprise manuelle (adapter 8 plages à la géométrie du checkpoint;
6 permis nécessitent au moins 9 CPU effectifs) :

```sh
python3 maintenance/withFarmDeploymentLock.py --shared --wait 0 -- \
  php maintenance/run.php Wikidebates:prepareParallelCaches --wiki=fr \
  --execute --reviewed-graph --full-sweep --regime=massive \
  --workers=8 --active-workers=6 --max-load=6 --reserve-mb=2048 \
  --max-health-ms=2500 --max-db-ms=500 --max-seconds=28800
```

La progression du journal manuel compatible est conservée. Le régulateur
n’accorde pas six permis immédiatement et arrête les nouvelles préparations
si l’enveloppe CPU est perdue. Le planificateur reste en maintenance bornée;
aucun cron ni autorisation automatique de régime massif n’est modifié ici.
Les benchmarks de production et le suivi de couverture restent nécessaires.


#### Coexistence des deux wikis

Le statut exporte `farm_gate_identity` (empreinte de l'identité
du répertoire commun, sans chemin privé). Avant une reconstruction ou un
essai massif, le superviseur exige que le statut de l'autre wiki confirme
la même identité. Une configuration locale seule ne suffit pas.

Le balayage ordinaire de l'autre wiki peut continuer pendant une
reconstruction explicite à l'état running ou paused, uniquement lorsque
son propre checkpoint est terminal et que les deux identités correspondent.
Les anciens remplissages, échecs et configurations inconnues conservent
le blocage historique. La file directe conserve ses verrous existants.
Ce changement ne modifie pas le dispatcher privé et ne suffit pas à autoriser
le déploiement.


#### Laboratoire avec deux identifiants de wiki réels

La campagne HTTP CI peut créer les deux bases nommées uniquement dans
le conteneur MariaDB jetable sans réseau, sans aucune base utilisateur
préexistante. Les processus descendants vérifient le marqueur privé du
laboratoire, le socket et leur liste de commandes. Le second wiki ne
permet ici que le diagnostic de statut fixe et le coordinateur direct
sur sa file vide, pour vérifier la coexistence réelle sous le verrou commun. Les tests locaux ordinaires conservent leurs bases à
identifiant aléatoire. Aucun changement de contrat de production.


La campagne impose un refus avec deux répertoires de verrou différents,
puis lance une reconstruction non expérimentale explicite à deux permis.
Un rendu HTTP réel est suspendu à la barrière du laboratoire, le
coordinateur direct du second wiki doit s'exécuter, puis le superviseur
est arrêté et collecté. La reprise à trois permis, sans nouvelle
géométrie de plages, doit couvrir exactement les IDs non redirigés du
jeu de données. Le curseur ordinaire reste intact, y compris au terme
du cycle. Le témoin `durable_reconstruction_resumed` identifie ce test ;
il ne constitue pas un benchmark de production.


#### Mémoire de la dernière reconstruction terminée

Le checkpoint conserve `last_reconstruction` après la fin réelle d'un
balayage intégral. Il contient seulement une identité de cycle dérivée,
la signature du cache et l'instant de fin. Un essai, une interruption
ou un nouveau cycle non terminé ne remplace pas cette mémoire. Les anciens
checkpoints de reconstruction terminés restent lisibles. Cette information
doit permettre à la planification de distinguer un cache à reconstruire
d'un balayage déjà effectué dont certains fichiers restent inéligibles.


#### Planification sans boucle de reconstruction

Le conseil de lancement exige deux observations indépendantes de manque
important, et non le simple maintien du régime par hystérésis. Après
une reconstruction intégrale terminée, les observations doivent être
postérieures à sa fin. Avec la même signature de cache, une nouvelle
reconstruction exige en outre une preuve intermédiaire de couverture
restaurée (deux observations à au moins 90 %), puis deux nouvelles
observations de manque important. Un changement de signature peut
justifier un nouveau cycle avec des preuves récentes. La preuve de
rétablissement est propre au cycle terminé et à la version des validateurs.

Les cycles planifiés portent un marqueur distinct. Une reprise automatique
ne peut adopter un cycle manuel, en échec, retiré, incompatible ou
explicitement arrêté par l'opérateur. Un battement de coeur récent interdit
la reprise automatique. Ce code exprime un conseil ; les verrous et les
autres conditions de lancement restent obligatoires.


La preuve de rétablissement est conservée dans le fichier privé des
observations (schéma 2, migration du schéma 1 sans preuve inventée).
Le diagnostic `--regime-refresh` publie également `schedule.action`
(start, resume, maintenance, wait), toujours avec
`execution_authorized=false`. L'admission peut relire ces mesures
localement en recalculant la décision, sans accepter de preuve fournie
sur stdin ni écrire le journal des travaux. Le diagnostic ne déclenche
aucune exécution.


#### Admission du pilote planifié

L'option `--scheduled-reconstruction` est une autorisation explicite
d'essayer le pilote à 2–3 permis, sous le helper partagé de déploiement,
avec toutes les options de reconstruction reviewed habituelles et sans
`--new-cycle`. Le superviseur détermine lui-même si un nouveau cycle
ou une reprise est justifié, en relisant les observations privées sous
les verrous réels, sans collecter de nouveaux échantillons pendant
l'admission. Il refuse un second cycle si l'autre wiki n'a pas un
checkpoint terminal et le même verrou commun. Les ressources et le
contexte reviewed sont vérifiés à nouveau. La reprise conserve les
plages existantes et exige les mêmes options de géométrie. Un résultat
`schedule-deferred` ne change aucun checkpoint. Le pilote reste
explicitement demandé ; aucun cron n'est encore modifié.


La campagne HTTP nommée vérifie également le refus du pilote sans
helper partagé, le refus de `--new-cycle` imposé par l'appelant, le
refus d'un pair non terminé et l'absence de nouveau checkpoint lorsque
le pair est terminal mais que les preuves locales sont insuffisantes.
Elle invoque la véritable fonction `run_locked` du helper Farm sur
un répertoire jetable uniquement. Aucun seuil de production n'est
abaissé dans ce test. Les décisions positives et le réarmement sont
couverts par les tests de politique et de persistance ; un lancement
automatique positif reste à vérifier avec des mesures réelles.


#### Raccordement opt-in à la fenêtre historique

Le script `scanCacheWindow.sh` accepte désormais
`WD_CACHE_WINDOW_SCHEDULED_RECONSTRUCTION=1`, uniquement avec
`WD_CACHE_WINDOW_REGIME_OBSERVATIONS=1` et
`WD_CACHE_WINDOW_DEPLOYMENT_LOCK=1`. Le défaut reste désactivé.
Il n'ajoute aucun cron. Le pilote utilise trois plages et au plus
trois permis, une session de 900 secondes maximum avant demande
d'arrêt, et exige au moins 1200 secondes de fenêtre restante
(marge de collecte, pas une échéance de terminaison forcée).
Une seule tentative planifiée est permise par fenêtre.

Un conseil de démarrage n'est jamais une autorisation : le superviseur
relit les preuves et les deux checkpoints sous les verrous existants.
Un cycle planifié inachevé peut reprendre sans nouvelle observation de
cache froid ; il ne peut jamais retomber sur son propre balayage
ordinaire. Seul un nouveau cycle refusé avec décision maintenance
peut laisser la fenêtre continuer normalement. La contention, le
manque de temps, un arrêt opérateur ou un rapport invalide n'avancent
pas le curseur. L'option JSON du superviseur planifié ne publie que le
rapport final ; les journaux d'incidents durables restent actifs.
Les traces arbitraires des enfants ne sont pas diffusées dans le cron.
Le pilote planifié ne permet pas encore le régime massif; la reconstruction
massive manuelle est distincte.


La contention normale sur le verrou commun ou le worker local renvoie
un rapport JSON de report sans erreur et sans mutation du checkpoint.
La campagne HTTP vérifie ce comportement avec un véritable verrou du
wiki pair, et le test shell utilise aussi le helper Farm réel sur un
répertoire temporaire pour le chemin de reprise planifiée.


#### Contrôle CPU pendant les essais et reconstructions massifs

Le plafond local et le seuil de charge restent liés à la capacité CPU
observée, non au nombre déclaré de processeurs de la machine.
À chaque contrôle des ressources du superviseur massif, l'affinité et
les quotas cgroup v2 sont relus. Une capacité devenue insuffisante ou
inobservable donne immédiatement zéro nouveau permis et demande l'arrêt
collecté de l'essai. Les opérations déjà en cours conservent leurs
protections et sont drainées ; aucune interruption forcée n'est ajoutée.
Le journal de l'essai reste distinct du curseur ordinaire. Les essais et reconstructions massifs restent explicitement demandés et
ne peuvent pas être lancés par le pilote planifié.

Le rapport final d'un essai inclut désormais
`trial_resource_measurements` : nombre de mesures, distribution des
permis échantillonnés (indice = nombre de permis), maximum échantillonné,
capacité CPU minimale effectivement observée (null en l'absence de
mesure), indicateur de perte de l'enveloppe CPU. Ces mesures ne sont
pas pondérées par le temps et ne prouvent ni le nombre de rendus
effectivement simultanés ni l'utilisation CPU. Un essai avec perte
d'enveloppe ne constitue pas un benchmark concluant, même si sa collecte
est terminée. Aucun seuil d'admission n'est abaissé.


#### Analyse reproductible des essais

Le rapporteur hors ligne `tests/readingFragments/summarizeReviewedCacheCanary.cjs`,
initialement préparé sur la branche de test séparée, est intégré au
candidat et à son CI. Il ne lance aucune maintenance et ne modifie aucun
fichier de cache. Il lit le statut avant, le journal d'une seule session
collectée, le statut après, et facultativement les deux prévisualisations
du curseur ordinaire. Pour analyser un essai massif :

```sh
node tests/readingFragments/summarizeReviewedCacheCanary.cjs \
	BEFORE.json RUN.log AFTER.json CURSOR_BEFORE.json CURSOR_AFTER.json
```

Le rapport confronte les compteurs d'opérations, les pages distinctes
réconciliées, les échantillons de ressources et le bilan final des permis.
Les anciens journaux sans observation CPU restent analysables mais sont
signalés comme non observés sur ce point. Un rapport moderne incomplet ou
contradictoire est refusé. Une capacité CPU perdue est explicitement
visible dans le rapport, même après un arrêt collecté réussi.
Les essais récents associent chaque échantillon de ressources et le
rapport final à une empreinte SHA-256 de la session privée du journal.
Le rapporteur vérifie cette empreinte contre le statut après l’essai et
la séquence des échantillons, sans exporter l’empreinte ni l’identifiant
privé du worker. Un ancien journal sans cette liaison reste lisible mais
ne constitue pas une attestation de session. Les échantillons mélangés,
dupliqués ou réordonnés sont refusés.

Pour comparer les essais, garder le même déploiement, les mêmes variantes,
les mêmes règles d'admission et des plages comparables ; relever la
couverture et les files des deux wikis avant et après. Ne pas purger les
caches pour fabriquer une charge et ne pas assimiler des réutilisations
à des créations. Les résultats d'un wiki chaud et d'un wiki froid ne
sont pas directement comparables. La progression vers le palier suivant
reste une décision explicite fondée également sur la latence visiteur,
la pression FPM/SQL et la préservation des modifications directes.
Aucun rapport ne vaut autorisation de déploiement.


### Yield to a prepared Farm deployment

The installed production Farm's reviewed full reconstruction under the shared
deployment lock observes only the presence of the existing private updater
`pending.json` journal. An existing or unobservable journal directory defers
optional work conservatively. New reconstructions defer before activation;
a running reconstruction requests the existing non-sticky graceful stop at
the next safe page boundary and collects its children before releasing the
shared lock. The report exposes `deployment-deferred` (or the existing scheduled
`schedule-deferred` / `wait` envelope) or `deployment_yield`.
The scheduler retains its existing resume and identity rules; no manual stop,
cursor advance, forced kill, cache purge or deletion of the update journal.
Normal graph renewal and separate direct-edit processing do not use this gate.
A page already in progress may take longer than the updater's 60-second
wait; resume the exact pending deployment, never unlink the lock.
A refused or abandoned update remains an operator-recoverable pending
journal and can defer full reconstruction until resolved. This is not a
general writer-fairness guarantee for unrelated shared lock holders.
