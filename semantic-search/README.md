# Recherche sémantique locale — service expérimental

Ce service peut compléter la recherche MediaWiki, sur activation explicite de la configuration. Il utilise
les matrices et l'encodeur conformes aux benchmarks E5 Base FP32 (révision d128750597153bb5987e10b1c3493a34e5a4502a).
Ne pas recalculer la matrice existante ni supposer son ordre sans vérifier le
corpus et le code d'origine. Le NLI est absent de cette première étape.

## Protocole interne v1

Une connexion AF_UNIX/SOCK_STREAM par requête, JSON UTF-8 suivi d'un LF.
Requête de 4096 octets maximum, LF inclus. Aucun port TCP.

- Santé : {"version":1,"action":"health"}
- Recherche : {"version":1,"action":"search","wiki":"fr","title":"Exemple","limit":10}
- Réponse : {"ok":true,"candidates":[{"page_id":1,"title":"Exemple","score":0.93}]}
- Erreur : {"ok":false,"error":"busy"} (ou invalid_request, timeout, internal_error).

Une fermeture sans réponse, une erreur ou une réponse invalide impose aussi
le repli lexical côté PHP. Les scores et titres indexés restent internes ;
le titre indexé permet de rejeter un résultat obsolète après renommage.
MediaWiki vérifie la page courante et les droits de lecture avant de produire les suggestions.

## Limites initiales à mesurer

Un seul calcul d'embedding simultané, quatre connexions traitées en parallèle,
backlog de huit connexions. Les nouvelles recherches sont refusées sans
attente si l'encodeur est occupé. Délai absolu de 350 ms après acceptation :
ce n'est pas une interruption d'une inférence native bloquée, et le client PHP
devra avoir son propre délai de bout en bout. Le socket santé reste disponible
pendant une inférence normale, sous réserve de disponibilité des connexions.
Pas de stockage ni de journalisation des titres des requêtes.

Le point d'entrée run(runtime, load) vérifie un répertoire privé 0700,
prend un verrou de processus, charge l'index et l'encodeur une seule fois
et ne crée le socket qu'après chargement. Le masque 077 protège le socket.
SIGINT et SIGTERM déclenchent un arrêt propre si l'inférence se termine.
Le lanceur rootless et le watchdog d'inférence sont décrits ci-dessous.

## Tests isolés

Avec Python 3.13 et NumPy déjà installé :

    cd semantic-search
    OPENBLAS_NUM_THREADS=1 python -m unittest -v

Les tests utilisent de petits vecteurs synthétiques et un vrai socket Unix.
Ils ne mesurent pas la latence du modèle et n'accèdent à aucune base du wiki.
L'import, la persistance et le lanceur ONNX sont décrits ci-dessous.
Le client PHP et ses tests de transport sont décrits ci-dessous.

## Import et démarrage expérimental

Les fichiers import_benchmark.py et storage.py importent les fichiers originaux
de la phase 2 et contrôlent la correspondance avec les exports de la phase 5.
La base SQLite privée est créée sans réencoder ni écraser un index existant.
Le chemin par défaut est ~/wikidebates-semantic/state/index.sqlite3.

Avec l'environnement virtuel des benchmarks, après l'import :

    python service.py verify
    python service.py serve

Dans un autre terminal :

    python service.py health
    python service.py search fr "Le revenu de base améliore les conditions de travail"

Le modèle est chargé exclusivement depuis le snapshot local E5 Base FP32,
sans téléchargement. Même préfixe "query: " pour le corpus et les recherches,
troncature à 128, padding 1, moyenne masquée, normalisation L2, ONNX 2 threads.
Au démarrage, cinq témoins par wiki vérifient la compatibilité avec les vecteurs
stockés (cosinus >= 0.9999, écart absolu maximal <= 0.002). Ces tolérances de
contrôle technique ne constituent pas des seuils de détection de doublons.

Le lancement est possible avec start.sh, depuis le compte webmaster, sans
root. Le verrou extérieur évite de lancer Python inutilement si une instance
est déjà en cours. Le verrou interne protège aussi les lancements manuels.
Un SIGALRM par défaut termine le processus si le chargement dépasse 180 s
ou une inférence dépasse 15 s, indépendamment du délai de réponse de 350 ms.
Les requêtes expirées ne sont pas mises en file d'attente. Après une terminaison
brutale, le prochain lancement retire le socket obsolète sous verrou. Le
service écrit uniquement son index SQLite privé lors de la réconciliation ;
il n'écrit pas dans MediaWiki. Cette protection ne supervise pas
un blocage hors de ces deux opérations. Cron peut relancer start.sh, mais
aucun cron n'est installé par le code. Ne pas activer avant les tests réels.

Les tests isolés de l'encodeur utilisent un faux modèle ; la commande verify
ou serve vérifie en plus les témoins issus du modèle réel. Le raccordement à ArgumentCandidates est désactivé par défaut.

## Benchmark du transport PHP réel

Le service doit déjà répondre sur son socket. Le client
src/SemanticSearchClient.php est indépendant de MediaWiki : il ne fait
aucune requête au wiki ; ArgumentCandidates peut l'appeler après la recherche native.
Le délai par défaut est provisoirement de 150 ms (connexion, écriture et
lecture cumulées). Aucune relance automatique d'une requête.

    php -l ../src/SemanticSearchClient.php
    php -l bench.php
    OPENBLAS_NUM_THREADS=1 python -m unittest -v
    python benchmark.py --php php --waves 40 --timeout-ms 150

Le benchmark prend cinq secondes de mesure au repos, dix requêtes
d'échauffement exclues des mesures, 120 requêtes séquentielles, puis
40 vagues espacées de 100 ms avec 2, 4 et 8 clients PHP concurrents.
Les huit titres publics d'exemple alternent FR et EN. Il mesure le
transport et l'inférence, pas la pertinence ni le temps de rendu MediaWiki.
Les latences des réponses réussies sont séparées des refus et échecs ;
ne pas interpréter une réponse busy rapide comme une recherche réussie.
Le CPU est exprimé en pourcentage d'un coeur logique et RSS en Mio.
Les tests de panne (socket absent et socket qui ne répond pas) utilisent
un socket temporaire distinct et n'arrêtent pas le service.
Le benchmark nécessite Linux (/proc et SO_PEERCRED) et PHP CLI.

## Supervision cron

Pour le compte webmaster, sans linger, une entrée cron par minute
peut lancer le service, sans ajouter de dépendance :

    * * * * * /bin/sh /home/users/webmaster/wikidebates-semantic/source/semantic-search/start.sh >> /home/users/webmaster/wikidebates-semantic/service.log 2>&1

Préserver les autres entrées du crontab. Le verrou flock évite toute
seconde instance. SIGALRM termine un chargement ou une inférence bloquée ;
le prochain passage de cron relance le service. Retirer cette entrée avant
un arrêt de maintenance. Cron ne garantit pas la récupération d'un blocage
hors des opérations protégées ; aucun arrêt de production ne fait partie
du benchmark.

## Résultats sur le serveur webmaster (3 décembre 2026)

Python 3.13.5, PHP 8.4.28, 30 366 vecteurs existants importés sans inférence
(24 084 FR, 6 282 EN). Les dix témoins ont un écart maximal nul. Chargement
du modèle et des index : 1,903 s. Base SQLite : 136 Mio (affichage ls -lh).

Transport PHP/Python, délai client de 150 ms, version antérieure à la
réconciliation, sans exécuter la recherche MediaWiki :

| Scénario | Réussies / total | Médiane des réussies | P95 des réussies | P99 des réussies |
| --- | ---: | ---: | ---: | ---: |
| Séquentiel | 120/120 | 24,994 ms | 27,559 ms | 31,688 ms |
| 2 clients synchronisés | 40/80 | 25,087 ms | 27,270 ms | 32,022 ms |
| 4 clients synchronisés | 40/160 | 23,415 ms | 27,058 ms | 30,161 ms |
| 8 clients synchronisés | 40/320 | 23,225 ms | 27,125 ms | 27,544 ms |

Débit séquentiel : 41,35/s, CPU 171,23 % d'un coeur logique. Au repos,
CPU 0,2 %, RSS 1538,12 Mio ; RSS maximale en fin de scénario 1539,02 Mio.
Socket absent : médiane 0,014 ms ; socket silencieux : 150,175 ms.
Les rafales provoquent des refus busy attendus, pas des succès. La limite
d'une inférence et le délai PHP de 150 ms sont conservés pour le pilote.
La relance cron par minute est installée, mais la récupération après arrêt
reste à vérifier. Ces résultats ne prouvent pas encore l'absence d'impact
sur les requêtes MediaWiki ni les performances pendant une réconciliation.

## Réconciliation incrémentale

La commande maintenance/ExportSemanticArguments.php inventorie les pages
principales non redirigées depuis la base primaire, sans dépendre de
categorylinks ou CirrusSearch. Elle reprend la classification littérale
du moteur de doublons (modèle Argument à l'octet zéro), exclut les révisions
non publiques et vérifie le droit de lecture anonyme. Un cache privé de
classification (page_id, rev_id, booléen) évite de relire le wikicode
inchangé. Il ne contient pas de texte de page. Les permissions, les titres
et l'inventaire sont revérifiés à chaque export. La première classification
peut être coûteuse ; mesurer la durée à froid et à chaud avant d'installer
une fréquence cron. L'inventaire SQL est ponctuel, mais les lectures de
révision suivantes ne constituent pas une transaction globale ; une édition
concurrente peut donc nécessiter le prochain export.

Depuis le clone privé, sans déployer l'extension sur le wiki :

    sh export.sh --preview
    sh export.sh --preview

Le mode preview écrit uniquement les fichiers d'export et de classification
dans state/exports, et lit les titres stockés en SQLite. Il ne lance aucune
inférence, n'écrit ni vecteur ni manifeste actif, et ne modifie pas le wiki.
Comparer les nombres current, target, added, renamed, removed et unchanged
avant toute publication. La commande accepte aussi un wiki seul : fr ou en.

Après validation des écarts et redémarrage du service avec cette version :

    sh export.sh --publish

Le manifeste complet est validé, puis publié atomiquement dans
state/manifests/{wiki}.json. Le daemon vérifie les changements toutes les
cinq secondes. Seuls les titres nouveaux ou renommés nécessitent une
inférence. Un changement de révision qui conserve le type et le titre ne
recalcule rien. Une restauration après retrait nécessite un nouveau vecteur.
Les suppressions d'un index entier ou dépassant max(100, 10 % des anciennes
entrées) sont refusées sans autorisation explicite. Pour un cas exceptionnel,
inspecter le rapport et utiliser reconcile.py --allow-large-removal avec
un fichier exporté et le wiki explicitement choisi.

Les mises à jour sont traitées par lots de 64 titres, avec une pause de
100 ms entre deux inférences. Elles utilisent le même verrou que les
recherches. SQLite conserve les changements dans une transaction ; l'index
immuable de NumPy est remplacé seulement après le commit. Les recherches
peuvent continuer sur l'ancien instantané. Le processus reprend depuis
SQLite après redémarrage et ignore les titres déjà à jour. Aucun titre
saisi par un contributeur n'est journalisé. Un manifeste plus récent peut
interrompre un lot avant sa publication ; l'export suivant corrige aussi
les courses résiduelles. Ne pas modifier SQLite manuellement pendant que
le daemon fonctionne.

Le filtre MediaWiki en temps réel exclut les candidats sémantiques supprimés,
renommés, masqués ou devenus non admissibles depuis le dernier export.
Une reconstruction complète ou migration de modèle avec bascule sans
interruption reste à traiter.

## Mesure réelle de l'export (3 décembre 2026)

| Wiki | Arguments admissibles | Premier export | Export avec cache |
| --- | ---: | ---: | ---: |
| FR | 24 080 | 20,474 s | 2,727 s |
| EN | 6 282 | 4,764 s | 0,737 s |

Durée murale des deux exports : 25,915 s, puis 4,068 s.
Les 30 616 classifications sont réutilisées lors du second export.
Comparaison avec SQLite : 30 362 vecteurs inchangés, quatre retraits FR,
aucun ajout ni renommage. Ce résultat valide les exports en preview,
pas encore la publication effective ni la reprise après arrêt.

Fréquence initiale proposée après validation de la publication : dix minutes.

    */10 * * * * /bin/sh /home/users/webmaster/wikidebates-semantic/source/semantic-search/export.sh --publish >> /home/users/webmaster/wikidebates-semantic/export.log 2>&1

Ne pas installer ce second cron avant d'avoir examiné les quatre retraits
et vérifié la réconciliation. Aucun hook de mise à jour immédiate n'est
nécessaire pour ce premier pilote. Une nouvelle page peut attendre le prochain
export avant de devenir une suggestion sémantique ; la recherche exacte reste
immédiate.

## Intégration dans AjouterArgument

La configuration par défaut est inactive. Après validation et déploiement
de l'extension et du service, définir dans les réglages MediaWiki du wiki
pilote :

    $wgWikidebatesSemanticSearchSocket = '/home/users/webmaster/wikidebates-semantic/run/search.sock';
    $wgWikidebatesSemanticSearchTimeoutMs = 150;
    $wgWikidebatesSemanticSearchMinScore = null;

La valeur false du socket désactive immédiatement les appels au service.
Le seuil null sélectionne automatiquement 0.90 en français et 0.88 en anglais,
selon la langue du contenu du wiki. Une valeur numérique remplace ce défaut.
Ces seuils de pilote sont calibrés sur un petit jeu de reformulations.
Ne pas modifier ArgumentCreation : ses contrôles exacts et la validation de la sélection
demeurent inchangés.

Une correspondance exacte, une redirection exacte, un titre occupé ou invalide
ne déclenchent aucune recherche sémantique. Pour un titre manquant, la recherche
native reste inchangée. Dix candidats sémantiques au maximum sont demandés,
puis contrôlés sur la base primaire (identité, titre courant, type, visibilité
de la révision, droit de lecture, absence de redirection et exclusion du parent).
Le classement fusionne au plus cinq résultats, en alternant les deux sources,
avec priorité au premier candidat sémantique. Les identifiants de pages
dédupliquent les résultats. Les scores restent internes.
En cas de panne ou de surcharge du service, les résultats lexicaux sont conservés.
Les résultats incomplets ne sont pas mémorisés dans le cache JavaScript ;
le cache des réponses réussies expire après 60 secondes.

Tests PHP autonomes (avec les extensions mbstring et intl utilisées par
MediaWiki) :

    php tests/semanticCandidates.php

Les tests emploient des doubles MediaWiki et du client ; ils ne sollicitent
ni le service réel ni une base du wiki. Le classement a également été vérifié
sur 10 000 combinaisons pseudo-aléatoires en PHP 8.4.24. La latence et le rappel des cibles ont été mesurés sur le corpus de
reformulations ; la pertinence des autres suggestions reste à annoter.

## Validation du moteur hybride réel avant déploiement

Le test autonome tests/semanticCandidates.php a réussi sur PHP 8.4.28
sur le serveur webmaster. Le premier inventaire exclut quatre entrées FR :
7183 et 9551 sont absentes du cache de classification ; 28177 et 38462
ont une classification false. Aucun ajout ni renommage ; la réconciliation
peut conserver les 30 362 autres vecteurs.

Le script maintenance/BenchmarkSemanticArguments.php est utilisable
depuis le clone privé, avec le moteur de recherche MediaWiki déjà installé.
Il charge explicitement les trois classes de la branche expérimentale.
Ses paramètres sont transmis à ArgumentCandidates uniquement dans le
processus CLI ; aucun réglage du site n'est changé. Les deux modes utilisent
le même chemin d'exécution, avec ou sans socket. Les lectures utilisent un
contexte anonyme et un titre parent fictif inexistant pour ne pas exclure
de candidat réel. Le benchmark ne mesure ni les contrôles du parent ni
le temps HTTP, et n'édite pas les pages.

Depuis la racine MediaWiki, avec BASE et BENCH définis :

    MW_INSTALL_PATH="$PWD" php maintenance/run.php \
        "$BASE/source/maintenance/BenchmarkSemanticArguments.php" \
        --wiki=fr --queries="$BENCH/semantic-results-v3/queries.json" \
        --socket="$BASE/run/search.sock" --rounds=2 --min-score=0.90 \
        --output="$BASE/state/hybrid-fr.json"

Répéter pour en. Les cas doivent être un tableau JSON (ou une clé queries
contenant ce tableau), avec lang/wiki et query/title. Le rapport privé
contient les identifiants de cas, les indices d'origine, les listes
effectivement retournées, les statuts et latences de chaque paire.
Les mesures sont séparées pour les titres manquants et l'ensemble des
requêtes ; l'ordre lexical/hybride alterne. Le script ne devine pas les
étiquettes de pertinence à partir de noms de champs. L'évaluation du
rappel et de la précision doit reprendre explicitement les annotations
de phase 3. Le seuil 0.90 et le classement 3/2 restent expérimentaux.

## Premier benchmark hybride sur les wikis réels (3 décembre 2026)

Seuil E5 0.90 ; jeu phase 3 : 40 cas FR et 19 EN, deux passages.
236 appels aux deux moteurs, aucune réponse incomplète. Les mesures
ci-dessous isolent les titres manquants (le chemin exact ne lance pas E5).

| Wiki | Mesures missing | Médiane lexicale | Médiane hybride | P95 hybride | Couverture lexicale | Couverture hybride |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| FR | 20 | 37.585 ms | 73.325 ms | 85.994 ms | 0/20 | 20/20 |
| EN | 24 | 31.161 ms | 58.931 ms | 68.650 ms | 0/24 | 22/24 |

Suggestions moyennes par titre manquant : FR 0 contre 3.5 ; EN 0 contre
0.917. Ce sont des mesures de couverture, pas des mesures de pertinence.
Les deux passages répètent les mêmes cas et ne sont pas indépendants.

Le script evaluate_hybrid.py rapproche les rapports des cas annotés
(identifiant d'origine, wiki, texte et index du cas). Il calcule la
présence du pageid cible aux rangs 1/3/5 et MRR@5 uniquement pour les cas
kind=paraphrase dont le titre est manquant, sur le premier passage.
Il signale séparément les résultats instables, incomplets ou discordants
entre les modes et les passages. Ne pas assimiler les autres candidats à
des faux positifs sans annotation ; d'autres arguments peuvent être
équivalents. Pour choisir le seuil, comparer aussi la charge de suggestions
et des cas négatifs/ambigus. Les seuils 0.85 et 0.88 sont des variantes à
évaluer, pas des valeurs recommandées en production.

    python evaluate_hybrid.py --queries /path/to/queries.json /path/to/fr.json /path/to/en.json

L'option --details affiche les rangs et identifiants retournés pour chaque
reformulation. Les quatre tests synthétiques du nouvel évaluateur ont
réussi sous Python 3.13.5 ; ils contrôlent les doublons de passage, les rangs,
les divergences et les rapports invalides. Les résultats de l'évaluation et de la calibration figurent ci-dessous.

## Calibration des seuils (3 décembre 2026)

Évaluation sur les 22 reformulations distinctes de phase 3, dont 10 FR et
12 EN. Les 37 cas de redirection sont exclus du rappel de la recherche
approximative. Aucun cas incomplet, instable ou discordant dans les
rapports aux trois seuils testés.

| Wiki | Seuil | Hit@1 | Hit@5 | MRR@5 | Suggestions moyennes |
| --- | ---: | ---: | ---: | ---: | ---: |
| FR | 0.85 | 9/10 | 10/10 | 0.9333 | 5.000 |
| FR | 0.88 | 9/10 | 10/10 | 0.9333 | 5.000 |
| FR | 0.90 | 9/10 | 10/10 | 0.9333 | 3.500 |
| EN | 0.85 | 12/12 | 12/12 | 1.0000 | 5.000 |
| EN | 0.88 | 12/12 | 12/12 | 1.0000 | 2.917 |
| EN | 0.90 | 11/12 | 11/12 | 0.9167 | 0.917 |

Le moteur lexical seul ne retrouve aucune des 22 cibles. Le pilote
retient FR 0.90 et EN 0.88, qui obtiennent ensemble 21/22 en première
position et 22/22 parmi les cinq suggestions (MRR@5 = 0.9697).
Ces seuils minimisent le nombre de suggestions parmi les variantes
testées qui retrouvent toutes les cibles de chaque langue. Ne pas
généraliser ces résultats de calibration à des requêtes indépendantes.

Sur ces deux seuils, 70 suggestions sont retournées : 22 cibles
annotées et 48 autres candidats non jugés. Il ne faut pas assimiler
ces derniers à des faux positifs. Le nouvel affichage --review de
evaluate_hybrid.py permet de les examiner sans relancer d'inférence :

    python evaluate_hybrid.py --review --queries /path/to/queries.json /path/to/fr-090.json /path/to/en-088.json

Les exemples contradictoires, les idées proches mais distinctes et les
requêtes sans doublon connu doivent faire partie du contrôle de qualité.
Le NLI n'est pas activé et aucun rapprochement ne crée ou fusionne
automatiquement une page.

Supervision et synchronisation : les deux entrées cron (une minute et
dix minutes) sont confirmées installées. Le dernier état communiqué
est FR 24 085, EN 6 282, service disponible. Ce nombre FR est compatible
avec un corpus ayant évolué ; vérifier les journaux de réconciliation
pour établir les opérations effectivement effectuées et la relance.

Les seuils par langue sont intégrés dans le code, mais le socket reste
désactivé par défaut. Les nouveaux tests de seuil et de revue doivent
être exécutés avant fusion. Aucun déploiement web n'est effectué ici.

## Observabilité locale et mesure préalable d'un cache

La commande privée `metrics` du socket version 1 retourne uniquement des
compteurs cumulés en RAM, séparés par wiki, et des histogrammes de durée.
La commande `health` et les réponses `search` ne changent pas.
Aucun titre, score, identifiant de page, utilisateur ou adresse IP ne figure
dans les nouvelles métriques. Aucun relevé n'est écrit automatiquement.
Les compteurs sont réinitialisés à chaque redémarrage du daemon.

Les statuts `ok`, `busy`, `timeout` et `internal_error` concernent les
recherches valides traitées par dispatch. Un ok signifie que la réponse
a été construite, pas qu'elle a été reçue par PHP. Les refus avant lecture
du wiki (connection_busy), erreurs de protocole et échecs de transport
sont comptabilisés séparément ; les événements transport ne sont pas
mutuellement exclusifs. Les refus liés au verrou d'inférence peuvent
aussi survenir pendant la réconciliation. Les mesures d'encodage et de
scan couvrent les étapes terminées, hors réconciliation. Les percentiles
sont des bornes de classes, pas des observations individuelles.

Le taux de réussite Python n'est pas le taux de réussite HTTP ou PHP :
un socket absent, une connexion refusée, un délai PHP plus court, le
filtre MediaWiki et le cache du navigateur restent hors de ce périmètre.

La simulation facultative est activée au démarrage uniquement par
`WD_SEMANTIC_SHADOW_CACHE=1`. Elle utilise une empreinte HMAC-SHA256 du
titre exact avec une clé aléatoire propre au processus, jamais exportée.
Au plus 1024 empreintes par wiki, avec une validité fixe de 300 secondes
et éviction FIFO. Seuls les succès peuplent le cache simulé ; les entrées
expirées sont éliminées lors des accès/relevés suivants. Les hits ne
prolongent pas leur validité. Les empreintes restent des données
dérivées de requêtes, et non une anonymisation garantie ; le mode est
désactivé par défaut. Aucune empreinte n'est journalisée ni persistée.
Toutes les recherches continuent à calculer leur embedding comme avant.
Le taux de hits et les busy_hits estiment uniquement une réutilisation
possible, sans démontrer le gain réel d'un futur cache.

Tests isolés :

    cd semantic-search
    OPENBLAS_NUM_THREADS=1 python -m unittest -v test_observability

Huit tests ciblés exécutés localement sous Python 3.13.5 avec les blobs
Git vérifiés : compteurs, limites, expiration, concurrence, comparaison
de relevés, vrai socket Unix et erreurs. Ils emploient un encodeur
synthétique, pas ONNX. Un microbenchmark séquentiel des fonctions
begin/finish seules (5 x 100 000 appels, titres synthétiques) donne
environ 1,23 microseconde sans simulation et 3,74 avec. Ces chiffres
ne remplacent pas un benchmark complet du daemon sur le serveur.

Après validation et déploiement explicite de la nouvelle version du
daemon, deux relevés privés peuvent être comparés :

    umask 077
    python service.py metrics > /path/to/private/before.json
    # Après une période d'utilisation normale, sans benchmark de charge.
    python service.py metrics > /path/to/private/after.json
    python metrics_delta.py /path/to/private/before.json /path/to/private/after.json

Le comparateur refuse les relevés provenant de processus différents
ou dans le mauvais ordre. Les requêtes CLI de recherche entrent dans
les statistiques ; les commandes metrics/health ne sont pas comptées
comme recherches. Les résultats se rapportent aux requêtes qui
atteignent réellement le service, donc après le cache JavaScript.
Ne pas conclure sur un taux de réutilisation calculé sur trop peu
de requêtes ou sur des répétitions artificielles de benchmark.

Aucun changement des seuils E5, de la partition PHP, de la limite
de concurrence, de l'index, ni intégration NLI. L'activation éventuelle
d'un véritable cache de vecteurs exige une nouvelle décision et des
tests de performance, de cohérence et de confidentialité.
