# Recherche sémantique locale — étape 1

Ce noyau isolé n'est pas encore relié à MediaWiki et ne démarre aucun service
automatiquement. Il attend un chargeur de matrices et un encodeur conformes
aux benchmarks E5 Base FP32 (révision d128750597153bb5987e10b1c3493a34e5a4502a).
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
MediaWiki devra vérifier la page courante et les droits de lecture.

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
Un futur lanceur cron pourra appeler ce point d'entrée sans root ni linger.
Le watchdog d'un processus natif bloqué reste à traiter.

## Tests isolés

Avec Python 3.13 et NumPy déjà installé :

    cd semantic-search
    OPENBLAS_NUM_THREADS=1 python -m unittest -v

Les tests utilisent de petits vecteurs synthétiques et un vrai socket Unix.
Ils ne mesurent pas la latence du modèle et n'accèdent à aucune base du wiki.
L'import du corpus réel, la persistance, le lanceur ONNX et le client PHP
feront l'objet des étapes suivantes.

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
service est en lecture seule à ce stade. Cette protection ne supervise pas
un blocage hors de ces deux opérations. Cron peut relancer start.sh, mais
aucun cron n'est installé par le code. Ne pas activer avant les tests réels.

L'actualisation incrémentale, les mesures en PHP et l'intégration MediaWiki
restent à réaliser. Les tests de l'encodeur utilisent un faux modèle pour
contrôler le prétraitement et le pooling ; le modèle réel doit être vérifié
sur le serveur via la commande verify ou serve.
