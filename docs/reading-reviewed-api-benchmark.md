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
