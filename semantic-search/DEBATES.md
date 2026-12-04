# Index sémantique des débats (pilote)

Le service privé E5 peut héberger les trois représentations expérimentales
des débats sans instancier un deuxième modèle. La détection des doublons
d'arguments conserve son protocole version 1, son encodage query, son index,
ses seuils et sa configuration PHP. Le nouvel index est désactivé par défaut.

## Vérification hors production

Dans le clone expérimental :

    cd semantic-search
    python -m unittest -v test_debate_index test_service test_encoder test_reconcile test_storage

L'exporteur maintenance/ExportNativeSearchDebates.php écrit un inventaire
privé FR ou EN (titre, révision, métadonnées littérales de sujet et mots-clés).
La commande suivante vérifie l'inventaire et compare les entrées à
l'instantané éventuellement présent ; elle ne lance pas d'inférence et
ne publie rien sans l'option --publish :

    python debate_index.py --wiki fr --file /chemin/prive/debates-fr.json
    python debate_index.py --wiki en --file /chemin/prive/debates-en.json

L'option --base peut pointer vers un répertoire de test distinct.
Ne pas publier dans le répertoire du service actif avant validation.

## Stockage et actualisation

Les trois vecteurs FP32 de dimension 768 sont calculés pour le titre
(query et passage) et le titre enrichi (passage). Le modèle et la
troncature à 128 tokens restent identiques. Les représentations sont
enregistrées dans state/debates/{fr,en}.sqlite3 ; les manifestes associés
sont state/debates/{fr,en}.json. Aucun changement de schéma de la base
d'arguments. La signature de l'instantané contient la révision du modèle
et la convention d'encodage.

Chaque réconciliation traite au maximum huit entrées par wiki, après le
cycle de réconciliation des arguments. Le verrou d'inférence est libéré
entre les encodages, avec une pause de 100 ms. Un changement de révision
sans changement de texte réutilise tous les vecteurs ; un changement des
métadonnées seules réutilise les deux vecteurs de titre. Une nouvelle
entrée ou un titre modifié entraîne jusqu'à trois encodages. Les suppressions
ne nécessitent pas d'inférence. Les manifestes vides, incohérents ou
contenant des révisions modifiées pendant l'export sont refusés ; une
suppression dépassant max(3, 10 % du corpus précédent) est refusée.
Les fichiers doivent être privés et les identifiants de pages uniques.

Le nouvel instantané complet est écrit dans un fichier temporaire, validé
et publié par remplacement atomique ; les lecteurs utilisent l'ancien
instantané tant que le nouveau n'est pas entièrement constitué. Une
corruption des fichiers de débats est isolée du stockage des arguments.
Un redémarrage reprend le dernier instantané complet ; les lots non
publiés peuvent devoir être recalculés. L'export est encore déclenché
manuellement : aucun nouveau cron ni réglage de production n'est installé.

## Protocole privé

Activation explicite au prochain démarrage contrôlé :
WD_SEMANTIC_DEBATES=1 sh start.sh (ou service.py serve --debates).
Ne pas démarrer un deuxième service sur la même base. Le serveur
continue à utiliser le verrou d'inférence existant.

    python service.py debate-health
    python service.py debate-search fr 'Faut-il interdire la chasse ?' --limit 5

Les actions sont debate-health et debate-search. Une recherche encode
la requête une seule fois puis interroge les trois index de débats.
La réponse contient une liste par représentation (query-title,
passage-title, passage-metadata), avec page_id, revision_id, title,
score. La limite vaut 1 à 10 par représentation. Si le pilote est
désactivé ou si un wiki n'a pas d'instantané prêt, la réponse est
unavailable. Les réponses busy et timeout conservent leur sémantique.
Le protocole search et la réponse health des arguments sont inchangés.

Aucun nouvel appel depuis MediaWiki n'est encore activé. Avant le
raccordement, vérifier les révisions courantes, les permissions et le
type des candidats (y compris les résultats des métadonnées), fusionner
les scores avec le classement hybride expérimenté, et conserver le
repli lexical. Mesurer aussi la contention réelle du modèle partagé
durant une reconstruction ; les tests synthétiques ne démontrent pas
une absence de régression de latence en production.

## Compteurs du service partagé

Les actions search, debate-search et native-search alimentent les mêmes
compteurs agrégés par wiki. Une recherche combinée compte pour un seul
encodage et un seul scan (arguments et débats ensemble). Une action
debate-search sans instantané est refusée avant l'inférence et n'entre
pas dans ces compteurs. Les commandes health, debate-health et metrics
ne comptent pas comme recherches. La simulation HMAC facultative reste
inchangée et estime la réutilisation de l'encodage du titre, pas celle
des réponses. Aucun titre ou vecteur n'est exporté par les métriques.
