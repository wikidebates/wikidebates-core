# Mesure de l'API Lecture après la migration SQL

La campagne publique du 8 décembre 2026 (Ferme #612, Core #393) a observé douze
réponses natives `source=parser`, dont huit lectures déclenchées par un clic.
Elle ne permet pas d'attribuer ces absences de cache à une garde particulière
ni de mesurer le coût CPU du serveur.

Ce complément au laboratoire HTTP MariaDB revu utilise la véritable entrée
`api.php` de la Ferme, sur le seul loopback du serveur jetable existant.
Aucun code HTTP de production ni réglage de cache n'est changé. Les gardes
de base privée, de socket, de langue et de racine temporaire restent actives.

Après construction des HTML complets et vérification de leur admission :

- Quatre paires par habillage : retirer seulement les extraits synthétiques
  entre paires, appeler l'API normale, puis relire le même extrait sans purge.
  L'ordre des habillages alterne. Vérifier `parser` puis `fragment-cache`
  et l'identité des octets HTML. Conserver les verrous et générations.
- Avec un cookie, vérifier le repli sans réutiliser ni écraser l'extrait public.
- Préparer l'extrait à partir du HTML complet par la voie de maintenance
  existante, puis vérifier sa réutilisation par les deux véritables API.
- Les contrôles existants de révocation, d'expiration et de corruption restent
  inchangés. Aucun témoin de rendu n'est fabriqué pour l'expérience.

Le rapport `WD_REVIEWED_READING_API` conserve les sources observées, les temps
HTTP loopback, le temps monotone et le CPU PHP entre le début du routeur API et
son premier callback de fin de requête, le pic de mémoire et la taille de réponse.
Il ne conserve pas le HTML, les URL, les titres ni le détail SQL. Un échec de
source invalide la série et reste un échec du test, pas un échantillon à retirer.
L'instrumentation PHP est exclusivement dans le routeur de test.

Ces petites séries synthétiques (quatre paires par habillage/langue) ne mesurent
ni le réseau public, ni le coût SQL isolé, ni la couverture réelle du cache,
ni les gains sur tous les arguments. Aucun seuil de performance ne doit rendre
le test fonctionnel instable. Les mesures de production après réactivation
indépendamment revue restent nécessaires.

## Résultats de référence du laboratoire, 8 décembre 2026

[Ferme #613](https://github.com/wikidebates/wikidebates-mediawiki-farm/pull/613),
[workflow FR/EN](https://github.com/wikidebates/wikidebates-mediawiki-farm/actions/runs/48186972956).
Core `28b750c90df18508fe8819fd58d6224b5dff03e8`, Ferme
`b8c57c24539b39405cf5c5338d63edafd65ac232`, PHP 8.4.28.
Les 40 réponses HTTP 200 ont la provenance attendue ; les 16 paires
froid/chaud conservent exactement le fragment. Les vérifications de cookie,
de préparation HTML et les gardes existantes passent.

| Langue / habillage | HTTP froid (ms) | HTTP chaud (ms) | CPU froid (ms) | CPU chaud (ms) |
| --- | ---: | ---: | ---: | ---: |
| FR Vector | 39,338 | 8,359 | 33,170 | 6,555 |
| FR Minerva | 41,441 | 8,596 | 35,091 | 6,807 |
| EN Vector | 36,338 | 8,224 | 31,167 | 6,447 |
| EN Minerva | 36,569 | 8,360 | 31,548 | 6,440 |
| Ensemble | 39,728 | 8,403 | 33,943 | 6,525 |

Médianes par situation, quatre observations par habillage et langue ;
médiane globale de 16 observations par situation, non moyenne des médianes.
Les quatre lectures des extraits préparés à partir du HTML prennent
6,633 à 8,068 ms. La baisse de la médiane HTTP est de 78,9 %, celle du CPU
de 80,8 %. Le chemin rapide existe déjà : restaurer son admission et sa
couverture est prioritaire sur une nouvelle optimisation de son coût.
Ces résultats ne sont pas un benchmark de latence publique.

Les rapports détaillés restent dans les artefacts du workflow et les tickets
[Core #378](https://github.com/wikidebates/wikidebates-core/issues/378) et
[Core #393](https://github.com/wikidebates/wikidebates-core/issues/393).
