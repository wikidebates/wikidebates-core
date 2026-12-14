# Évaluation NLI hors production

Ce laboratoire ne change ni le service permanent, ni PHP, ni JavaScript, ni
l'index SQLite. Aucun téléchargement ni API d'inférence. Les rapports doivent
contenir uniquement les requêtes de benchmark, pas les saisies des contributeurs.

## Corpus

`evaluate_nli.py prepare --queries queries.json --output review.json fr.json en.json`
réutilise le validateur historique et refuse les rapports incomplets, discordants,
instables ou à un seuil différent de FR 0.90 / EN 0.88. Il conserve les suggestions
hybrides réelles du premier passage, y compris les résultats lexicaux, et les
cibles connues. Depuis #282, les deux listes (`items` et `additional_items`)
sont conservées dans l'ordre réel, sans dépasser quinze candidats au total.
Le laboratoire mémorise le nombre de candidats initialement visibles (au plus
cinq) et refuse les doublons d'identité, les changements de titre, d'ordre ou de
partition entre les tours. Les anciens rapports sans seconde liste restent
lisibles, mais ne doivent pas être mélangés avec les rapports actuels. Les cas de type `paraphrase` et `no_known_duplicate` sont retenus,
pas les redirections. Chaque relation est initialement null.

Annoter les titres sans consulter les scores. Les classes, orientées du candidat
par rapport à la requête, sont equivalent (doublon potentiel), broader, narrower,
related, contradiction, irrelevant. Une cible officielle et un autre candidat
peuvent tous deux être équivalents. Les divergences sur une cible officielle
doivent être arbitrées, pas masquées. Un cas sans doublon connu n'est pas une
preuve d'absence de doublon dans le wiki.

## Inférence locale

`evaluate_nli.py score review.json --output scores.json` charge les snapshots
locaux E5 Base et mDeBERTa NLI (révision 8adb042d524ecd5c26d3e3ba0e3fbcf7e2d0864c).
Deux threads ONNX, CPU uniquement, longueur maximale 256 tokens pour les paires
NLI (paramètre --max-length), échauffement exclu. Les probabilités des deux sens
sont conservées ; équivalence = minimum des implications, contradiction = maximum
des contradictions. Le mapping des classes est lu dans config.json.
Le fichier de modèle doit être FP32 ; vérifier sa provenance sur le serveur.
Les chemins des snapshots sont configurables. Les scores E5 sont recalculés à
partir des titres du rapport ; ils ne sont pas les scores historiques exacts.
Le rapport ne contient pas les scores lexicaux numériques, uniquement la présence
dans le top 5 lexical indépendant.

Exécuter hors période chargée, par exemple avec nice -n 10. Les latences NLI
mesurées sont celles d'un lot (tokenisation et inférence), pas celles d'une
requête web ni d'une exécution concurrente avec E5. Les latences du mode sélectif
sont mesurées séparément, sans extrapolation. Les fichiers JSON nouveaux sont
privés et ne remplacent jamais un fichier existant.

## Comparaison

`evaluate_nli.py compare scores.json --annotations annotated.json --details`
exige des annotations exhaustives, en vérifiant les identifiants, les textes et
l'ordre. Onze variantes hors ligne : hybride initial, NLI intégral, NLI sélectif
(écart E5 des deux meilleurs <= 0.02, trois meilleurs candidats reclassés à leurs
positions), seuil E5 absolu appliqué également aux candidats lexicaux, écart au
meilleur E5 et rupture successive de 0.02, pénalisation des contradictions,
seuils d'équivalence NLI de 0.50 et 0.80, rejet des contradictions de 0.80 et
combinaison E5/NLI. Ces réglages sont expérimentaux, pas des valeurs de production.

La précision est calculée sur les suggestions jugées. Le rappel jugé a pour
dénominateur l'union des cibles connues (même absentes de la liste) et des autres
doublons annotés. Il ne prétend pas mesurer le rappel sur l'ensemble du wiki.
Rapports par langue et combinés, nombre de suggestions, classes affichées,
Hit@1, Hit@5 (strictement cinq premiers), Hit-any, MRR sur les cas positifs,
listes vides et latences. Les métriques principales portent sur le pool complet
accessible ; `initial_visible_budget` mesure séparément les résultats retenus
dans le même nombre de places que la liste initialement visible de chaque cas.
Pour les variantes expérimentales, cette fenêtre est une simulation de promotion
à budget constant, pas une implémentation du partitionnement PHP. Les variantes
de reclassement seul ne suppriment aucun candidat. Une cible absente de la liste
visible mais présente dans les compléments compte donc comme retrouvée dans le
pool et non comme affichée immédiatement. Utiliser une nouvelle capture après
#450/#454 pour évaluer la référence déjà filtrée en production, sans assimiler
les anciens résultats à cette référence. Aucun filtre de production ne doit
être retenu sur ce seul corpus de calibration.

Pour la validation indépendante, préparer de nouveaux cas sans réutiliser les
titres ou familles de doublons de calibration, y compris des recherches sans
doublon connu. Générer un nouveau rapport avec BenchmarkSemanticArguments.php,
annoter sans voir les scores, puis appliquer les règles gelées.

Tests synthétiques : python -m unittest -v test_evaluate_nli.
