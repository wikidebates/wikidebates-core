# Optimisations de lecture et des formulaires

Ces changements conservent le fonctionnement de Vector 2022 et MinervaNeue,
ainsi que l'intégration de DebatePHP 0.8.0 et l'organisation des traductions.

## Lecture d'un argument

Le clic et le préchargement mobile partagent désormais la même requête lorsqu'ils
visent la même page avec les mêmes paramètres. Une ouverture pendant le
préchargement ne provoque donc plus un deuxième téléchargement.
Un cache LRU commun conserve au maximum 50 réponses API, distinctes selon la
langue, l'habillage et les autres paramètres. Le cache existant des extraits
reste dans le moteur de lecture.

La page entière reste demandée à MediaWiki, puis l'extrait est découpé dans le
navigateur. Les paramètres de rendu et les limites de l'extrait sont inchangés.
La création d'une API renvoyant uniquement l'extrait est différée.

## Modifications récentes

Les comptes **Wikirobot** (r minuscule) et **ChatGPT** sont exclus directement dans
la requête SQL, avant la limite des résultats. Les autres comptes, y compris les
autres robots, ne sont pas exclus par cette règle. Les consultations des groupes
de chaque auteur et les lots supplémentaires pour éliminer les robots en PHP
sont supprimés.

Le cache WAN configuré dans MediaWiki peut conserver le résultat pendant
**60 secondes maximum**. Aucun cache de résultat supplémentaire dans le navigateur
ou le parser ne prolonge ce délai. Une liste déjà affichée n'est pas actualisée
automatiquement. Un backend de cache opérationnel est nécessaire pour réutiliser
le résultat entre requêtes ; sans backend, le calcul continue de fonctionner.

## Navigateur et formulaires

Les notifications initiales portant sur le même document sont regroupées ; les
mises à jour suivantes ne parcourent que les zones transmises. Les recherches de
modules déjà chargés sont évitées.

Les événements rapprochés des formulaires sont regroupés. Seuls les champs et
les lignes interlangues modifiés sont relus. La dernière mise à jour du résumé
est exécutée avant la soumission, même si elle arrive juste après la saisie.

## Repli progressif du titre sur mobile

Sur MinervaNeue, la hauteur du titre suit désormais directement les 80 premiers
pixels de défilement, jusqu'à une ligne sur les pages assez longues. La taille du
texte et les retours à la ligne restent stables. Le repli s'arrête avec le geste
et s'inverse lorsqu'on revient en haut ; les seuils, le délai de basculement et
les corrections forcées de position sont supprimés.

Pour les pages courtes, le repli est limité à une hauteur compatible avec la
plage de défilement disponible. Cela évite que le navigateur change la position
à répétition en bas de page. Sans défilement, le titre reste entièrement visible.
Les images, polices, rotations et changements d'argument déclenchent une nouvelle
mesure. Les observateurs sont déconnectés à la fermeture du panneau.

Quatre tests de mise en page Chromium, en plus des onze tests JavaScript, couvrent
ces comportements. Le comportement tactile sur des appareils iOS/Android réels
reste à contrôler. Vector 2022 n'est pas modifié par ce correctif mobile.

## Vérifications

Voir [les tests de régression](../tests/README.md). Onze tests JavaScript couvrent
notamment le préchargement Minerva, le partage des requêtes et la soumission des
formulaires. Le test PHP vérifie les vrais accès SQL sur un wiki SQLite jetable,
avec des tables sémantiques minimales et une horloge simulée pour les 60 secondes.

Après intégration avec `main`, les suites PHP autonomes, les tests MediaWiki 1.43,
les contrôles de traduction PHP/JavaScript et le test HTTP local ont également été
exécutés. Ces résultats ne chiffrent pas les performances en production et ne
remplacent pas un contrôle sur le site complet.

## Mise à jour sur le serveur

Exécuter les commandes avec le compte habituel de déploiement. Adapter le chemin.
Le répertoire doit être le checkout Git de l'extension, sur la branche `main`,
sans modifications locales. Le premier SHA affiché permet de noter la version
précédente. Les commandes s'arrêtent si une condition échoue.

```sh
set -e
cd /chemin/vers/mediawiki/extensions/Wikidebates
test -z "$(git status --porcelain)"
test "$(git branch --show-current)" = main
git rev-parse HEAD
git fetch origin main
git merge --ff-only origin/main
php -l src/RecentDebateChanges.php
git log -1 --oneline
```

Ces optimisations ne nécessitent ni migration SQL ni installation npm en
production. Si OPcache ne revalide pas automatiquement les fichiers, recharger
le service PHP-FPM ou Apache utilisé par le site, avec la procédure habituelle.
La commande dépend du service et de sa version ; un `opcache_reset()` lancé en
PHP CLI ne vide pas le cache du processus web.

Vérifier ensuite une ouverture d'argument sur Vector 2022, une navigation entre
arguments sur MinervaNeue, l'enregistrement d'un formulaire et la liste des
modifications récentes (Wikirobot et ChatGPT doivent en être absents).


## Démarrage partagé et séparation du transport (8 décembre 2026)

Le préchargement du mode lecture reste inchangé sur toutes les pages auparavant éligibles, y compris les pages sans argument. Les opérations sur les pages et les expansions wikitexte ont des modules ResourceLoader distincts, qui utilisent la même instance API et les mêmes primitives LRU. Le module historique common.parse reste un alias de compatibilité des deux modules. Le lecteur préchargé n'implique plus le pool wikitexte ; les infobulles chargent ce pool lorsqu'elles sont présentes. Les contenus complémentaires et les modifications récentes partagent une commande légère qui ne charge ce pool qu'à leur activation, avec le même indicateur et le même traitement d'erreur. Les priorités, plafonds, délais des cartes, politiques d'annulation et contenu des réponses restent inchangés.

Le noyau regroupe le chargement unique (immédiat ou idle), la détection des fonctionnalités et la file de notifications de contenu. Un abonné tardif effectue sa première inspection sans relancer celles déjà effectuées par les autres. Le menu Minerva et les boutons tardifs utilisent les mutations réelles du DOM avec une échéance bornée, pas de polling. Les déplacements communs des boutons sont idempotents, leurs destinations propres à Vector et Minerva restent distinctes. Les titres, liens et textes existants sont conservés. Le lanceur d'autoévaluation est omis pour un argument identifié par les métadonnées SEO natives déjà disponibles dans OutputPage, sans SQL supplémentaire. Une ancienne page dépourvue de ces métadonnées garde le contrôle historique côté navigateur. Aucun changement de périmètre pilote ou de cache serveur.


### Mesures HTTP et navigateur sur pages réelles

Le banc HTTP existant (`maintenance/probeSemanticHttp.cjs`) mesure déjà les temps de réception des en-têtes et du corps, les octets décodés et les indicateurs des caches Vector, Minerva et Lecture. Pour compléter ces données par le temps d'affichage du contenu et d'ouverture du premier argument, utiliser le nouveau banc navigateur en lecture seule :

```sh
node maintenance/probeSemanticHttp.cjs --base=https://fr.wikidebates.org --title="Dieu existe-t-il ?" --html-route=canonical --surfaces=vector,minerva --iterations=2 --delay-ms=1500
node maintenance/probePagePerformance.cjs --url=https://fr.wikidebates.org/wiki/Dieu_existe-t-il_%3F --skin=vector --rounds=2 --out=vector-before.json
node maintenance/probePagePerformance.cjs --url=https://fr.wikidebates.org/wiki/Dieu_existe-t-il_%3F --skin=minerva --rounds=2 --out=minerva-before.json
```

Utiliser le même jeu de pages publiques, la même machine, le même réseau et les mêmes paramètres après déploiement. Le premier passage possède un contexte de navigateur neuf ; le suivant réutilise ce contexte sans forcer une purge. Choisir au moins un débat, un argument et une page sans argument ; `--argument=no` permet d'omettre l'interaction. Les mesures du LCP ne sont pas des données d'expérience réelle agrégées. Les mesures de transfert peuvent omettre des ressources d'autres origines. Un état de module indique sa disponibilité, pas son temps de compilation. L'accès au serveur s'effectue sans identifiants, sans modification ou purge, avec au plus trois navigations par commande ; les erreurs interrompent le banc. Ne pas ajouter de trafic récurrent en CI. Comparer les en-têtes des caches et la source des fragments, sans déduire un taux global à partir de quelques visites.

La résolution DNS publique n'est pas disponible dans l'environnement de travail ayant préparé cette PR ; aucune valeur de temps de chargement en production ni gain avant/après n'a été mesuré. Les résultats existants des bancs synthétiques ne sont pas assimilables à des mesures du site réel.


### Derniers parcours communs et insertion des expansions

Les sections repliables, le lanceur d'autoévaluation et les mises à jour des formulaires utilisent la file commune des notifications de contenu. Le lanceur limite sa première inspection à l'article et ne charge toujours le runtime qu'au clic. Le module SMW gère lui-même sa réinitialisation ; le formulaire n'effectue plus une deuxième initialisation après un chargement de module déjà demandé. La résolution des messages ResourceLoader est déjà terminée à l'exécution des modules : les appels internes devenus redondants sont supprimés. Les anciens alias publics restent disponibles pour les gadgets et les modèles historiques.

Une expansion analyse le HTML de la réponse dans un template inerte, valide la classe attendue avant insertion, puis déplace les nœuds originaux dans le document. Le code historique acceptant une chaîne reste compatible. Plusieurs expansions simultanées partagent la première promesse de chargement du transport, qui est réinitialisée en cas d'échec. Les erreurs, nouvelles tentatives et contrôles de validité sont maintenus.

Les infobulles de cartes, liens internes et Wikipédia conservent le chargement à la demande : rendre toutes leurs données dans un document mis en cache changerait le coût et la durée de vie du HTML, et les vérifications d'accès aux pages cibles. Les aides statiques ont déjà leur contenu HTML ; une migration CSS/native distincte doit conserver le clavier, le tactile, le positionnement et la compatibilité des modèles. Le générateur autoId reste nécessaire aux boutons historiques de création de pages d'autoévaluation (`Débat (ID)`) lorsque le mode privé n'est pas activé. Aucun changement de ces deux fonctionnalités dans cette passe, dans l'attente de la décision sur leur retrait ou leur chargement. Aucune modification du préchargement du lecteur, du cache serveur, ni d'Exercises.


### Retrait du générateur d'identifiants et infobulles statiques

Le propriétaire confirme que l'ancien questionnaire créant une page wiki n'est plus utilisé. Le fichier `features/autoId.js`, sa déclaration ResourceLoader et toutes ses dépendances sont supprimés. Le lanceur privé conserve seulement la reconnaissance du marqueur historique `.wk-auto-id` dans les anciens HTML en cache ; il remplace ce bouton sans générer d'identifiant ni suivre son lien. L'ancien chemin PHP de rendu conditionnel n'est pas activé par ce changement : la configuration privée globale reste nécessaire et n'est pas modifiée ; si un site choisissait encore le mode historique, son bouton avec `(ID)` ne bénéficierait plus du générateur. Aucune suppression de pages ou réponses historiques, aucune purge.

Le titre statique du bouton de lancement privé provient de la traduction historique déjà utilisée par le moteur PHP. Le lanceur conserve cet attribut HTML lors de la création de son bouton et l'actualise avec son libellé de reprise ou de bilan. Aucun module d'infobulle, événement de survol ou nouvelle traduction. Les boutons d'ajout d'arguments, de justifications et d'objections possèdent déjà leur attribut `title` côté serveur : aucun changement. Les boutons AddData et les liens de mots-clés ont encore un transfert de `data-wk-tooltip` vers l'ancre sous Vector ; sa suppression complète nécessite un rendu natif des liens qui préserve les destinations, les classes, les contrats de parsing et les anciens caches. Les aperçus de cartes, Wikipédia et liens internes, ainsi que l'interaction des aides enrichies, restent inchangés.


### Infobulles statiques sans module JavaScript

Les titres des liens de modification, de renommage, de catégories, de langues et de mots-clés sont établis dans le HTML final par PHP, en gardant les ancres générées par MediaWiki. Les aides riches et références Vector utilisent les popovers natifs et les nœuds déjà présents ; les liens de référence ordinaires restent disponibles, notamment sous Minerva. Les trois modules JavaScript dédiés aux titres statiques, aides et références sont retirés. Une feuille de style légère assure la présentation et le repli sans prise en charge native. Les aperçus dynamiques sont inchangés. Le traitement est limité aux HTML portant les marqueurs concernés ; les autres pages ne sont pas analysées. Les nouveaux fragments sont enrichis avant mise en cache, sans changement de capacité, délai, éligibilité ou invalidation. Les anciens fichiers restent valides. Une mesure comparative du coût de ce traitement PHP demeure nécessaire.

### Retrait définitif de l'ancien formulaire d'autoévaluation

Le moteur PHP ne construit plus le titre `(ID)` ni l'URL de création `Special:AddData` de l'ancienne autoévaluation. Lorsque l'autoévaluation privée n'est pas activée ou que le débat est en brouillon, aucun lanceur n'est produit. Le bouton privé, ses paramètres d'activation et son chargement au clic sont conservés. Les anciens HTML restent compatibles avec le lanceur privé. Les 42 empreintes HTML modifiées sont dérivées exclusivement de l'artefact réussi de la PR 354 (run 48063369666, artefact 16168921496), par retrait du bloc historique et renumérotation des entrées suivantes du sommaire. Les autres champs restent strictement comparés au corpus existant.
