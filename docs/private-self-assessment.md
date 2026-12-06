# Autoévaluation privée des débats

Statut : fonctionnalité pilote intégrée à Core. Aucun déploiement ou élargissement implicite.

## Architecture

Le module ResourceLoader `ext.wikidebates.assessment.launch` appartient à Core. Il charge le véritable adaptateur de lecture du skin au clic, puis utilise le moteur de fragments, les paramètres du skin, le cache et la file de requêtes partagés. Aucun panneau de lecture parallèle. La définition du questionnaire est dérivée des listes natives du débat courant ; les arguments sont examinés séparément selon leur bien-fondé et leur importance.

Les modules `ext.wikidebates.assessment.model`, `ext.wikidebates.assessment.player` et `ext.wikidebates.assessment.backup` peuvent être utilisés séparément par un consommateur déclaratif. Le joueur est indépendant du lanceur de débat, qui n'est pas chargé par un exercice déclaratif. Core n'a aucune dépendance envers WikidebatesExercises.

## Activation et retour arrière

L'installation de Core seul ne déclenche pas l'autoévaluation. Les deux valeurs par défaut sont :

```php
$wgWikidebatesDebateAssessmentEnabled = null;
$wgWikidebatesDebateAssessmentPilotTitles = [];
```

La valeur null signifie « aucune décision Core explicite ». Avec la liste Core vide, un ancien paramétrage Exercises explicitement activé et contenant une liste non vide de titres DB valides est reconnu, afin de préserver les seuls pilotes existants lors de la migration. Une ancienne liste null (activation globale), vide ou invalide n'autorise aucun titre. Un false explicite Core interdit toujours le repli. Tout paramétrage Core explicite prévaut sur Exercises ; une configuration Core partielle n'active rien. Cette compatibilité n'introduit aucune dépendance d'installation vers Exercises.

Pour une nouvelle activation, après recette du pilote, définir le drapeau Core à true et fournir les clés DB exactes des débats explicitement sélectionnés (espaces remplacés par des underscores). Une liste vide ou invalide n'autorise aucun titre. Le lanceur est limité aux révisions courantes de débats non brouillons, en espace principal et aux skins pris en charge.

Lors d'un passage depuis WikidebatesExercises, maintenir l'ancien lanceur de débat désactivé ; ne pas activer les deux. L'extension d'exercices déclaratifs et la réparation de lecture historique restent indépendantes. Les configurations de namespace, les modèles historiques et les réponses existantes ne sont pas modifiés. Exercises utilise le modèle, le lecteur et la sauvegarde communs de Core depuis sa version 0.7.0-alpha.

Pour désactiver le pilote, remettre le drapeau à false et vider la liste. Une activation ou désactivation sur un wiki utilisant le cache de pages complet requiert une invalidation contrôlée des seuls titres concernés. Aucune purge de production automatique. L'état local d'une session déjà ouverte peut persister jusqu'à la fermeture ou au rechargement de la page.

## Données

Les appréciations ne sont pas envoyées au serveur ni enregistrées dans le wiki, localStorage ou IndexedDB. Elles restent en mémoire, avec une sauvegarde chiffrée volontaire dans un fichier local. Format conservé : wikidebates-private-backup-v1, PBKDF2 SHA-256 (600 000 itérations), AES-GCM 256 bits. Le mot de passe n'est pas récupérable.

Les lectures de fragments utilisent le service de lecture normal avec les droits et cookies habituels. Le serveur peut connaître le titre consulté, la langue, le skin, l'adresse IP et le contexte de navigation ou de connexion ; l'autoévaluation privée n'est donc pas une navigation anonyme. Les appels normaux de lecture ne contiennent ni appréciation, ni coefficient, ni mot de passe, ni archive. Les fragments sont revalidés lors d'une nouvelle consultation après 60 secondes de cache de réponse local ; une révision différente invalide l'appréciation de cet argument. Le résultat décrit les poids attribués aux arguments examinés et ne note pas une personne.

La mise en service n'autorise pas la lecture, la conversion ou la publication de réponses historiques. La validation doit employer des débats et données fictifs exclusivement.

## Recette exigée avant publication

Vérifier sur une installation MediaWiki 1.43.12 isolée : ResourceLoader réel, Vector, Minerva (y compris le fork exact de la ferme), permissions, cache, ouverture des liens, thème clair/sombre, clavier et mobile, reprise et erreurs, révisions et sauvegardes. Contrôler que les réponses ne provoquent aucune écriture de page et que les exercices déclaratifs continuent de fonctionner. Ne pas considérer une fixture DOM seule comme une recette complète.

## Présentation

Le questionnaire hébergé reprend les structures techniques du modèle historique (révision 235534) : bandeau avec icône native, titres d'argument avec leur côté, deux groupes de boutons MediaWiki locaux, conseils avec emphases, graphique de 300 px maximum et résultats détaillés triés par points, avec marques de poids. Les intitulés de bilan restent neutres : aucune étiquette attribuée à une personne, aucun enregistrement des réponses. Le style repose sur les classes natives de Wikidébats et les composants de MediaWiki, pas sur les mécanismes historiques d'écriture. La fidélité des icônes et des règles CSS propres au wiki et au fork privé de Minerva doit encore être confirmée sur le site. Les tests utilisent uniquement des données fictives.

La première recette du rétablissement des styles natifs a validé les vingt contrôles de périmètre et la coexistence, mais a échoué au contrôle de contraste du bouton sélectionné. Les sélecteurs des états interactifs de MediaWiki UI ont une spécificité supérieure à celle de la première règle locale. Le correctif borne la surcharge au questionnaire hébergé dans le mode lecture, supprime les transitions de couleur sur ses choix et maintient la cible de 44 px. La recette conserve le seuil de contraste de 4,5:1 et vérifie aussi le survol et le focus.

Une lecture publique, limitée aux feuilles de style d'interface (Common.css révision 281019, Vector-2022.css révision 241654), a confirmé les règles historiques : bouton non sélectionné rempli avec le jeton progressif et le fond de page comme couleur de texte, sélection entourée de 3 px. Les choix locaux reproduisent ces deux états sans instancier le widget d'écriture historique. Les icônes réutilisent les variables natives `--wd-arg-icon-pro`, `--wd-arg-icon-con` et `wk-icon-selfeval`, avec des dimensions et positions adaptées au lecteur et au bilan. Aucun code privé du fork, SVG ni feuille complète du wiki n'est recopié dans Core. La recette vérifie les deux états et leurs couleurs calculées.

La présentation hébergée utilise désormais le véritable composant CSS-only CdxButton de MediaWiki 1.43 : un module ResourceLoader limité à ce composant, sans charger Vue.js. Les boutons progressifs primaires sont les choix non sélectionnés ; leur variante normale, associée à aria-pressed et à une bordure de 3 px, indique la sélection. Codex gère le dessin des boutons, les états désactivés et le focus ; le lecteur ne conserve que la mise en page, la bordure de sélection et un contour clavier distinct, plus une adaptation locale des jetons de survol pour maintenir le seuil 4,5:1. Les états clair/sombre suivent les jetons natifs et ne sont plus contraints à l'inversion exacte des couleurs. Le lanceur, la navigation, la reprise après erreur, les commandes de sauvegarde et les liens de révision reprennent également CdxButton ; le consommateur déclaratif garde ses contrôles existants. Les classes et les icônes de Wikidébats sont conservées pour les bandeaux et les arguments. La recette vérifie les variantes natives et le contraste effectif, pas des valeurs RGB figées. Le fork privé de Minerva et les styles de site restent à contrôler sur une installation isolée avant publication.

La recette HTTP Codex 47687907616 (candidat 34b84724) a réussi : les contrastes minimaux mesurés sont 5,09:1 et 5,37:1 en clair, 6,49:1 et 5,37:1 en sombre, respectivement pour les choix sélectionnés et non sélectionnés. La revue des captures fictives a montré deux détails à corriger : les totaux doivent employer le même libellé de points que les lignes détaillées, et le titre Bilan doit hériter du dessin natif des titres, sans bordure ajoutée ni contour imposé lors d'un clic de souris. Le focus programmatique est maintenu et son contour clavier conservé avec :focus-visible. Les exercices déclaratifs gardent leur présentation. Les captures du laboratoire ne chargent pas toutes les feuilles de style du wiki : l'affichage des véritables icônes et encadrés doit encore être vérifié avec la configuration du site et le fork privé de Minerva. Aucun changement de calcul, de confidentialité ni de périmètre du pilote.


Après la première installation en production, les captures de Vector sombre ont montré l'écart de couleur des boutons, l'absence de l'ampoule de conseil, le lien visité coloré dans le titre et des commandes inactives trop visibles. Le lecteur conserve Codex mais adapte localement ses jetons primaires à la règle historique de Common.css : fond `--color-progressive` et texte `--background-color-base`. Les choix restent de 44 px au toucher et deviennent plus compacts à la souris. L'ampoule décorative est l'icône `lightbulb` du pack natif OOUI de MediaWiki, chargée par ResourceLoader sans nouveau widget JS ; elle n'est pas une copie de l'illustration historique. La boîte conserve `boite-info`. Le titre lié conserve la couleur du titre, et la navigation secondaire devient discrète, avec les commandes indisponibles masquées ; Effacer mes choix reste accessible dès le premier choix et la sauvegarde personnelle reste visible. La notice introductive est regroupée en un paragraphe, sans retrait de l'information de confidentialité. Aucun changement de définition, de calcul, de lecture des arguments, de format d'archive ni de périmètre pilote. La recette graphique avec les styles réels reste à refaire avant publication du correctif.
