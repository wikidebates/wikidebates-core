# Infobulles : cache local sensible à la langue et à la requête

Ce correctif concerne `modules/features/hover.js` (habillage Vector) sur
MediaWiki 1.43. Le moteur commun `wkParseWikitext()` isole déjà les réponses
par `wgUserLanguage`, mais l'infobulle gardait une copie HTML propre à chaque
élément dans une `WeakMap`, identifiée uniquement par le type et les paramètres
contextuels de l'infobulle. Si la langue changeait sans rechargement de page,
la copie locale pouvait réafficher du HTML dans l'ancienne langue.

La clé locale est maintenant une représentation non ambiguë de la langue
courante et de la requête exacte de wikicode. Une réponse asynchrone n'est
ni enregistrée dans cette copie ni affichée si la langue ou la requête de
l'élément a changé pendant son chargement. Le moteur commun continue de
conserver chaque réponse dans le compartiment de sa langue ; un retour à
une langue déjà utilisée peut donc réutiliser cette réponse.

La temporisation de 140 ms avant une infobulle, les annulations de requêtes
en attente après sortie de l'élément, les limites de concurrence et les
caches de fragments de lecture restent inchangés. Une requête déjà active
n'est pas interrompue : c'est uniquement son insertion dans une infobulle
devenue obsolète qui est empêchée.

## Vérifications

- Quatre tests Node/jsdom : changement de langue après mise en cache, réponse
	ancienne arrivant après changement de langue, requête modifiée pendant
	le chargement, et sortie de l'infobulle avant réponse.
- Un test Chromium sur Vector : passages français/anglais/français avec
	les vrais événements de survol, la réponse locale et le cache de parsing.
- Les tests de lecture, des requêtes asynchrones, des formulaires, des
	traductions et de MediaWiki sont conservés.

Aucun changement PHP, SQL, SMW, politique de cache serveur, `NOCACHE`,
configuration PHP 8.4 ou procédure de déploiement. Après fusion, le
`git pull --ff-only origin main` habituel dans `extensions/Wikidebates`
suffit à installer ce changement de JavaScript.

## Réutilisation immédiate d'une carte en cours

Le délai de 140 ms reste inchangé pour toute nouvelle requête. Si la même
carte (requête et langue exactes) est déjà active dans le pool, un nouveau
survol s'abonne immédiatement à sa promesse : aucune requête, promotion ou
prélecture supplémentaire. La réponse ne subit donc pas une seconde attente
si elle arrive pendant ces 140 ms. Le cache HTML de 60 secondes reste
synchrone, les réponses périmées restent filtrées par le jeton du survol.
Les tests jsdom immobilisent volontairement le minuteur pour vérifier la
réutilisation immédiate, la sortie rapide et l'isolation des langues. Ce
sont des tests fonctionnels, pas des mesures de latence sur navigateur réel.

## Survol des liens internes

Le marquage historique `hover-link` est à nouveau pris en charge sous Vector :

```wikitext
<span class="hover-link">[[Nom de la page]]</span>
```

La page cible fournit la propriété sémantique Contenu à afficher (Content
to display sur le wiki anglais). Le nom technique suit la langue du wiki,
pas celle de l'interface. Au survol, le JavaScript utilise directement
`#show` et le pool de parsing commun, avec le même délai de 140 ms, cache
par langue et requête, et protection contre les réponses tardives que pour
Wikipédia. Les liens externes, rouges et les actions autres que la lecture
sont ignorés. Le titre vient du lien local, pas de son libellé, et les
délimiteurs SMW sont rejetés avant son encodage. Une réponse vide ou en
erreur ne fait pas apparaître d'infobulle.

Aucun modèle intermédiaire, nouveau service PHP, ni nouvelle écriture
sémantique n'est nécessaire. Cette lecture ne rétablit pas les anciennes
propriétés de prévisualisation des portails : les portails restent natifs.
La propriété Contenu à afficher reste nécessaire aux pages qui choisissent
d'alimenter ces infobulles. Le comportement Minerva reste inchangé.

Sous Vector, le démarrage retire aussi l'attribut `title` des liens placés
dans `hover-link`, comme pour les cartes, afin d'éviter l'infobulle native
du navigateur par-dessus l'aperçu. Les liens ordinaires et Minerva ne
sont pas modifiés. Le traitement s'applique également aux fragments
signalés par `wikipage.content`.

## Lecture directe du contenu à afficher

Le client appelle maintenant `action=wikidebateslinkpreview&page=...`,
sans requête wikitexte, sans `#show` et sans modèle. Le serveur choisit la
propriété selon la langue du wiki (et non celle de l'interface) et utilise
`Store::getPropertyValues`. Le résultat est formaté avec les DataValues de
SMW et le séparateur de la liste simple, puis rendu par un parseur MediaWiki
isolé. Une propriété absente ne déclenche pas de parsing. Le rappel privé
du parseur restitue le wikicode au stade de l'expansion, sans réinterpréter
les appels de modèles littéraux éventuellement stockés dans les valeurs.

L'API n'accepte qu'un titre local, contrôle les permissions et la visibilité
de la révision actuelle, ainsi que les redirections. Aucun cache serveur
supplémentaire, aucune écriture SMW ni schéma SQL. Le cache navigateur,
la file d'attente et le délai de survol sont inchangés. Aucun repli vers
`action=parse` en cas d'erreur.

Les tests isolés MediaWiki 1.43.12 / SMW 7.4.1 sous PHP 8.4 comparent les
réponses de l'ancien et du nouveau transport, avec des propriétés réellement
enregistrées dans SQLite et MariaDB, dans les deux langues. Ils mesurent
aussi les durées et tailles JSON. Les fixtures sont synthétiques : les
mesures ne représentent ni la latence réseau ni les données de production.

La vérification de visibilité de chaque page ou redirection lit les tables `page`, `revision` et `redirect` sur la base primaire, en une requête jointe par étape. Elle ne dépend pas d'un objet RevisionRecord déjà mis en cache : masquer le texte de la révision actuelle ne change pas nécessairement `page_latest`. Une redirection sans cible locale cohérente ne renvoie aucun aperçu.
