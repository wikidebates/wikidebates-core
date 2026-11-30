# Migration native d'ArgumentMap

Les audits FR et EN du 27 novembre 2026 ont retrouvé exactement le même
Module:ArgumentMap (révisions FR 195841 et EN 10184, SHA-256
d355b6a200310a77e3595cd7758fbe3944f2457ff8488898bd8b17e4084ade6b).
Les sorties de référence sont figées dans le contrat natif ; les sources
historiques ont été retirées après validation et restent dans l'historique Git.
La production n'a plus besoin d'exécuter le module pour les nouveaux survols.

La fonction de parseur #argumentmap:render conserve les trois branches :
carte stockée quand la source est absente ; arguments pour/contre si le
troisième paramètre est non vide ; justifications/objections sinon.
Les propriétés et traductions existantes, séparateurs, ordre, libellés,
liens, cartes vides et classes CSS restent les mêmes. La recherche SMW est
limitée à un sujet local exact, via le formateur natif déjà utilisé.
L'identité canonique du titre et une seule vérification de l'existence de
la source suffisent au surlignage ; aucun chargement de module Lua ni
recherche de l'identifiant de chaque carte n'est nécessaire.

Les attributs data-argument et data-debate des renderers restent inchangés
(y compris le HTML déjà en cache). Le JS décode leur ancien encodage QUERY
et transmet les deux titres littéraux à l'API dédiée. Celle-ci encode les
titres en URI avant l'appel interne de la fonction de parseur.
Cela corrige le test historique de '%' qui cherchait en réalité deux
signes '%' consécutifs, évite de confondre un plus littéral avec une espace
et protège les limites des paramètres du wikicode. Les appels manuels sans
encoding=uri utilisent des titres en clair. Un titre invalide ou une
expression qui n'est pas analysée par SMW comme le sujet exact ne donne
pas accès à une requête arbitraire ; les entrées invalides de liste sont
ignorées. Les liens vers fichiers/catégories sont des liens, pas des inclusions.
Les libellés restent du wikicode traité par le parseur normal.

La file de requêtes, les caches d'infobulles, les autres fonctionnalités
de survol, les politiques de cache serveur et les écritures SMW ne changent
pas. Le test réel MediaWiki/SMW sans extensions Lua et la comparaison avec
le module original sur une base jetable couvrent les deux langues.
Les cas de caractères URL corrigés font l'objet de tests natifs séparés
car le défaut historique n'est pas reproduit volontairement.

Déployer d'abord la version PHP/JS en gardant Scribunto, SemanticScribunto
et les anciens modules : les anciennes pages HTML/versions ResourceLoader
et onglets déjà ouverts peuvent encore appeler #invoke:ArgumentMap.
Vérifier les trois types de survol sur FR/EN puis traiter cette compatibilité
et l'accès aux révisions Scribunto avant toute désactivation. Aucun effacement
de l'historique, purge générale ou changement de configuration n'est inclus.

## Optimisations ciblées du survol

La requête sémantique reste une recherche exacte d'un seul sujet, via le
moteur SMW normal : ne pas remplacer cette recherche par du SQL direct ou
une lecture brute des propriétés. Cela pourrait modifier les redirections,
les filtres, les formatages et les hooks de SMW. Aucun cache serveur ni
préchargement spéculatif supplémentaire.

Le titre source n'est testé pour son existence que si une carte lui
correspond. Une seule réponse (y compris false) est partagée entre les
deux colonnes. Les listes vides ne sont pas découpées ; les traductions
utilisées une seule fois ne sont plus mémorisées par instance.
Le formateur natif résout les libellés booléens à la première valeur
booléenne seulement et réutilise le Linker pendant la lecture.

Le client conserve le même délai de survol, la même file, la même
clé de cache et les mêmes contrôles contre les réponses périmées.
Uniquement pour #argumentmap:render dans la file hover, il demande
prop=text et disablelimitreport=1 : les métadonnées JSON des liens,
sections, catégories et modèles, ainsi que le rapport de limites qui
était supprimé par le JavaScript, ne sont pas nécessaires. Le wikicode
est toujours analysé et assaini par MediaWiki.

Les tests d'intégration vérifient les compteurs de lectures SMW et
d'existence du titre (0 sans correspondance, 1 pour plusieurs cartes
correspondantes), les liens rouges, les trois modes FR/EN et l'équivalence
de l'HTML du véritable action=parse avec ou sans les paramètres compacts.
Les lignes ARGUMENTMAP_API_BYTES mesurent la taille JSON non compressée
des réponses du laboratoire ; elles ne mesurent pas le trafic gzip,
les temps réseau ni les gains PHP-FPM réels de la production.

## Transport typé et cache navigateur

Le point d'entrée en lecture seule `action=wikidebatesargumentmap` accepte
page, source, mode (full/debate/argument) et l'option lang historique.
Il garde le parseur pour les liens et les libellés stockés en wikicode,
sans passer par le module générique ApiParse. Le survol structuré utilise
ce transport GET dans toutes les langues, sans réglage de configuration.
Une erreur du point d'entrée dédié ne provoque pas de seconde requête
vers action=parse et ne désactive pas l'API pour les cartes suivantes.
Les appels explicites de wikicode et le banc comparatif restent possibles ;
ils ne constituent pas un repli automatique du survol.

Les cartes utilisent une seule entrée LRU partagée par requête et langue,
avec une durée de vie de 60 secondes (pas de prolongation à la lecture).
Un HIT s'affiche avant le délai de 140 ms. Un seul rendu ArgumentMap
peut occuper la file commune à la fois, et le préchauffage des noms
des modèles Wikipedia n'est plus exécuté pour une carte. Aucun changement
de stockage SMW, de langue ou d'accessibilité dans ce lot.

## Frontière des données et étude de lecture directe

Les trois moteurs partagent désormais la sérialisation des couples
page/libellé et le conteneur des cartes. ArgumentMap décode les données
en couples structurés, sans changer les valeurs persistées, l'ordre,
les séparateurs ou les libellés. Le format des entrées de modèles, qui
peut contenir des avertissements, reste distinct. Pas de migration SQL.

ArgumentMapData sépare la lecture source-indépendante du rendu : un
éventuel cache pourra porter sur ces données, jamais sur le surlignage
ou sur un fragment HTML dépendant du visiteur.

Le laboratoire compare le résultat de la requête singleton et celui
d'une lecture des propriétés Text via Store::getPropertyValues, avec
DataValueFactory et le formatage SMW. Les lignes ARGUMENTMAP_DIRECT_READ
indiquent la parité stricte et des médianes de 12 mesures alternées
par mode. L'état local du Store est vidé avant chaque mesure ; cela
ne garantit pas des caches DB/SMW froids. Les cas incluent les trois
cartes, les valeurs multiples, les absences et une redirection.
La lecture directe ne devient pas le chemin de production sur la
seule foi de ce test exploratoire.

Le cache WAN reste une étape séparée : il faut couvrir les écritures
SMW après commit, les suppressions et déplacements (chemins distincts),
les changements de propriétés, la visibilité et les lectures concurrentes.
Ne pas réactiver les anciens purges sémantiques de pages ni stocker
des réponses dépendantes du visiteur dans un cache partagé.

## Lecture directe : chemin restreint et validation sur la version de production

La lecture directe est sélectionnée automatiquement, sans paramètre de
configuration, lorsque ses conditions d'éligibilité sont réunies. Elle autorise
la lecture directe des cinq propriétés Text historiques sur les sujets
ordinaires de l'espace principal, non redirigés, avec SMW 7.3.1 ou 7.4.1.
Le cas général (titre ambigu, page inexistante, redirection, propriété
non textuelle ou multivaluée, version différente) garde la requête
singleton existante. Les listes, leur ordre, le formatage SMW et le
surlignage restent inchangés. Pas de SQL ni de cache persistant ajouté.

Le workflow native-argumentmap teste MediaWiki 1.43.12 et SMW 7.4.1
sur SQLite et MariaDB, sans Scribunto : lecture automatique et comparaison
avec la requête de référence, égalité du HTML API et des champs, compteurs de requêtes,
cas de repli et édition/suppression de valeurs sémantiques. La mesure
runtime inclut les garde-fous de sélection : elle est distincte du
prototype brut. L'échantillonnage de production (2 000 pages FR/EN) a confirmé zéro
divergence et zéro erreur. Le choix ne dépend plus de la langue du wiki,
mais des propriétés et du sujet réellement lus. Le repli sémantique reste
indispensable pour les cas non certifiés.

## Mesurer les gains de bout en bout et décider du cache partagé

Les lignes ARGUMENTMAP_API_TIMING comparent le temps PHP du transport
compact et de l'API dédiée, sérialisation JSON comprise, en alternant
12 mesures par chemin et en vérifiant le HTML visible. Ce n'est pas
un benchmark réseau ni PHP-FPM.

Après installation du code, `maintenance/BenchmarkArgumentMap.php`
permet un audit borné, sans modification des pages ni du schéma.
Il compare les champs effectivement enregistrés sur les pages réelles,
compte les cas éligibles et les divergences, et mesure les lectures
non vides. Par exemple (adapter l'identifiant du wiki à la ferme) :

```bash
php maintenance/run.php Wikidebates:BenchmarkArgumentMap --wiki=fr --limit=200 --cache-probe
```

Utiliser aussi le wiki EN et plusieurs plages d'identifiants. Une
divergence interdit l'activation sans analyse. L'option cache-probe
évalue 100 lectures WAN d'une valeur synthétique (clé aléatoire, TTL
30 s, suppression en fin de mesure) avec une clé de validation dédiée.
Elle ne met jamais les cartes de production en cache. Les résultats
CLI ne représentent pas nécessairement le backend ou les coûts FPM.
Ne pas ajouter de cache de production uniquement sur la base d'un
HIT rapide : considérer aussi le taux de HIT réel, les MISS et les
coûts/risques d'invalidation.

## Remplacement du stockage SMW (30 novembre 2026)

Les sections historiques ci-dessus documentent les étapes déjà dépassées.
Le lecteur de production utilise maintenant ArgumentMapProjection et
ArgumentMapCache (WAN/Redis, avec réutilisation éventuelle de ParserOutput),
sans repli SMW. Les lecteurs historiques ont été supprimés, y compris
leurs anciens benchmarks et tests d'implémentation. Les données de référence
restent dans l'historique Git et les contrats figés. Les sept exceptions françaises ont été réexaminées
après nettoyage ciblé des marques U+200E en bordure de titre : cinq
correspondances exactes et deux listes équivalentes, avec carte strictement
identique. Les 30 570 observations historiques sont ainsi couvertes par
les deux campagnes successives (pas un instantané atomique).

Les modèles FR Résultat de recherche, Débat répertorié et Carte des arguments
ne sont plus des dépendances de l'extension. Identifier et retirer leurs
transclusions restantes, sans perdre les fonctions utiles des pages appelantes
(notamment le comptage et les variables de Débat répertorié), plutôt que
maintenir des modèles de compatibilité. Le HTML natif utilise hover-map et
les attributs contextuels data-argument/data-debate encodés en QUERY.
La clé wk-tpl-hover-map et le sélecteur d'initialisation hover-link sont
retirés ; les survols Wikipedia restent inchangés. Vérifier les pages
appelantes et les survols Vector avant de supprimer les modèles sur les wikis.
Un compteur de transclusions nul ne suffit pas à exclure un consommateur dynamique.

Le nouveau BenchmarkArgumentMap mesure le vrai lecteur natif :

```bash
php maintenance/run.php Wikidebates:BenchmarkArgumentMap --wiki=fr --limit=100 --rounds=5
```

Les origines WAN, ParserCache et projection sont mesurées séparément.
La première lecture n'est pas nécessairement froide. Le script ne purge
aucun cache de production et peut réchauffer ses entrées normales ; il
n'exécute pas de mise à jour sémantique lui-même. D'autres fonctions de
parseur peuvent s'exécuter sur un MISS. Les résultats CLI ne sont pas
des mesures HTTP/FPM. Les anciens paramètres de lecture SMW
(--cache-probe, --report-ineligible) ne font plus partie de cette commande.

Les producteurs PHP ne génèrent plus Carte des arguments, les listes pour/
contre, les listes de justifications et d'objections, ni leurs équivalents
anglais. Les relations Page, la carte visible en haut des débats, les
listes structurées et le JSON-LD restent inchangés. Les tests de migration
vérifient également la disparition des anciennes valeurs après une édition
normale. Le déploiement exige encore la vérification des consommateurs wiki.
Aucun effacement de masse de valeurs stockées dans cette étape.

Les contrats figés d'origine sont conservés. Le fichier supplémentaire
`map-retirement-contract.json` contient uniquement les empreintes des
annotations modifiées, dérivées des résultats vérifiés du commit a7f9587
(job 142150564859, artefact full-stack 15417155389). La comparaison ne
filtre jamais les sorties du moteur candidat. Le script de capture est
conservé pour la traçabilité, pas comme dépendance d'exécution ou de CI.
L'audit du stockage ignore désormais les sujets ne portant que leur
numéro de page : ils ne représentent plus des cartes manquantes, mais
des pages dont les anciennes annotations ont déjà disparu.

## Fin du nettoyage

Les deux classes de lecture historique SMW et les benchmarks de lecture
singleton/directe sont supprimés. Les tests conservent de vrais sujets
portant les anciennes annotations pour vérifier que les deux transports
natifs ne les relisent jamais, ainsi que l'audit de migration. La commande
d'audit conserve les comparaisons avec les anciennes valeurs déjà stockées,
mais son option --fresh-producer est retirée puisque le producteur ne les
émet plus. La recherche lexicale signale également les anciens appels de
modèles et le balisage de survol retiré, en plus des noms de propriétés.
Aucun nettoyage des valeurs de la base ni des modèles wiki n'est effectué
par cette modification.

## Mise en gras des redirections

Dans une carte contextualisée, le libellé est mis en gras, sans lien,
si le titre de l'argument correspond à la page courante ou si sa
redirection locale directe et publiquement lisible pointe vers cette page.
Une lecture groupée sur l'index MediaWiki de la table redirect est partagée
entre les deux colonnes. Les redirections doubles, cassées, circulaires ou
interwiki ne sont pas suivies. Les révisions masquées ne sont pas utilisées.
Pour une redirection mise en gras, afficher le vrai titre de la page
courante (destination), même si le nom ou le libellé stocké est différent.
Le titre est échappé comme texte littéral par MediaWiki. Pour un titre
déjà identique et pour les autres arguments, le libellé personnalisé est
conservé. L'ordre, les doublons et les cartes complètes ne changent pas. La liste en Redis reste indépendante de la résolution de
redirection. Les redirections sont consultées lors du rendu contextuel,
et la révision d'une redirection mise en gras est enregistrée comme
dépendance du parseur. Le cache HTML du navigateur conserve sa durée
existante de 60 secondes.

## Optimisation B : certification groupée des dépendances

La lecture du sujet sur PRIMARY reste nécessaire avant la lecture WAN. Les
modèles dépendants sont ensuite vérifiés par lots de 500 titres maximum sur
PRIMARY, avec une jointure LEFT JOIN sur la révision courante. Une page qui
existe mais dont la révision est masquée ou absente n'est jamais considérée
comme une transclusion manquante. Les permissions anonymes et les empreintes
restent exactement celles de la vérification individuelle. À la publication,
la relecture du sujet est incluse dans le lot. Aucun changement de format WAN,
de durée de conservation ni de politique d'invalidation. Les autres lecteurs
AnonymousCacheSafety gardent leur interface individuelle.
Le test d'intégration compare les identités et les temps des deux méthodes
sur 3, 12 et 40 dépendances réelles. Les nombres de SELECT d'identité sont
structurels ; les éventuelles requêtes des hooks de permission ne sont pas
comptées. Les mesures sont CLI, pas des latences HTTP.

## Étude D : durée de conservation des listes Redis

Le plafond de production reste 3600 s. Le banc MariaDB/Redis jetable mesure
la durée de validité réelle du parseur, les TTL WAN/physiques et la mémoire
Redis d'une liste identique avec le plafond actuel puis avec 86400 s, sans
modifier validUntil. Le test restaure le plafond courant. Les résultats
`WD_MAP_RETENTION_STUDY` ne sont pas un taux de HIT en production.
La maintenance BenchmarkArgumentMap expose aussi, sur les premières lectures
stables, les origines, trois classes de durée restante du parseur et le poids
sérialisé des listes. Ces tailles excluent le surcoût Redis et les métadonnées.
Ce sondage de pages peut réchauffer les entrées normalement, sans purge ni
écriture sémantique ; ses origines ne représentent pas le trafic réel.
Ne retenir un plafond plus long qu'après évaluation de la validité disponible,
du renouvellement des entrées après édition et de la capacité Redis.

## Étude A : rendu HTML direct (expérimentale)

Cette branche ajoute une comparaison appariée du rendu final après lecture de la
projection native, sur le banc MariaDB/Redis existant. Les deux voies partagent
la construction des colonnes et la résolution de l'argument courant. Le candidat
utilise LinkBatch et LinkRenderer, sans parseur final, uniquement pour des titres
simples et des libellés sans syntaxe wiki. Il n'est pas branché à l'API.
Les résultats `WD_MAP_DIRECT_STUDY` donnent la médiane, le p95, la parité HTML et
les échantillons bruts dans l'artefact, par taille, langue, type et état Redis.
Les deux voies alternent sur la même révision et réinitialisent le LinkCache
local. Ce sont des mesures CLI hors transport HTTP. Un écart HTML ou une absence
de gain doit être analysé avant intégration. Les libellés avec balisage, les
espaces de noms spéciaux, les messages personnalisés, les hooks de coloration,
les variantes linguistiques et la parité des permissions restent à certifier.
Aucun cache HTML partagé, aucune modification du format Redis.

La première exécution (46536089653) confirme un potentiel élevé : les médianes
contextuelles à Redis chaud passent de 2,68/6,64/23,13 ms à 0,97/1,81/5,28 ms
(3/40/200 items). Les 96 comparaisons HTML brutes divergent, notamment sur
l'enveloppe et les entités des classes CSS. La deuxième itération rétablit
la langue/direction de l'enveloppe, ajoute une comparaison DOM hors mesure
et des cas de redirections, doublons, titres numériques, caractères spéciaux,
liens rouges et libellés en italique. L'API reste inchangée.

Cette troisième itération est basée sur main après les optimisations B/E et le diagnostic D. Le candidat HTML utilise le même pilote Tidy que MediaWiki (espaces françaises insécables comprises), les mêmes classes de liens et GetLinkColours sur les liens réellement affichés. Les comparaisons DOM incluent le texte et les attributs, et les cartes vides. Les changements apportés à un fichier d'étude déclenchent également le workflow de performance. La voie expérimentale n'est toujours pas utilisée par l'API.

## Intégration expérimentale dans le transport dédié

Après 96 comparaisons DOM réussies et 16 séries de cas spéciaux, ce candidat
intègre la génération des liens HTML dans le vrai parseur isolé de l'API.
La projection et les contrôles de visibilité ne sont exécutés qu'une fois.
Un marquage WeakMap par instance de parseur limite le chemin HTML à cette
API. Le hook natif enregistre toujours les dépendances, et MediaWiki exécute
ses traitements finaux (Tidy, hooks et pipeline). Le HTML direct est limité
aux titres canoniques et libellés/messages simples dans les langues de page
FR/EN, sans variante. Les autres cartes conservent le traitement normal du
wikicode ; aucun accès SMW/Lua de secours. La comparaison appariée mesure
maintenant deux appels du même vrai endpoint, avec désactivation de ce
marquage uniquement dans le banc de tests. Les contrats DOM remplacent la
comparaison octet par octet pour le nouveau transport, tout en conservant
les vérifications de stabilité HTML dans une même version.

Les mesures vérifient explicitement le drapeau isHTML du callback réel :
aucun résultat rapide n'est accepté si le chemin classique a été utilisé.
Les tests de régression de l'API couvrent aussi les cartes sans projection,
les incompatibilités de langue/type, les cartes incorporées et GetLinkColours.
