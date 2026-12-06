# Autoévaluation privée des débats

Statut : candidat à valider en laboratoire. Aucun déploiement implicite.

## Architecture

Le module ResourceLoader `ext.wikidebates.assessment.launch` appartient à Core. Il charge le véritable adaptateur de lecture du skin au clic, puis utilise le moteur de fragments, les paramètres du skin, le cache et la file de requêtes partagés. Aucun panneau de lecture parallèle. La définition du questionnaire est dérivée des listes natives du débat courant ; les arguments sont examinés séparément selon leur bien-fondé et leur importance.

Les modules `ext.wikidebates.assessment.model`, `ext.wikidebates.assessment.player` et `ext.wikidebates.assessment.backup` peuvent être utilisés séparément par un consommateur déclaratif. Le joueur est indépendant du lanceur de débat, qui n'est pas chargé par un exercice déclaratif. Core n'a aucune dépendance envers WikidebatesExercises.

## Activation et retour arrière

L'installation de Core seul ne déclenche pas l'autoévaluation. Les deux valeurs par défaut sont :

```php
$wgWikidebatesDebateAssessmentEnabled = false;
$wgWikidebatesDebateAssessmentPilotTitles = [];
```

En laboratoire uniquement, après validation du pilote, remplacer false par true et fournir des clés DB de débats fictifs explicitement sélectionnés (espaces remplacés par des underscores). Une liste vide ou invalide n'autorise aucun titre. Le lanceur est limité aux révisions courantes de débats non brouillons, en espace principal et aux skins pris en charge.

Lors d'un passage depuis WikidebatesExercises, maintenir l'ancien lanceur de débat désactivé ; ne pas activer les deux. L'extension d'exercices déclaratifs et la réparation de lecture historique restent indépendantes. Les configurations de namespace, les modèles historiques et les réponses existantes ne sont pas modifiés. Le transfert final du modèle commun vers Core comme source unique reste une opération distincte.

Pour désactiver le pilote, remettre le drapeau à false et vider la liste. Une activation ou désactivation sur un wiki utilisant le cache de pages complet requiert une invalidation contrôlée des seuls titres concernés. Aucune purge de production automatique. L'état local d'une session déjà ouverte peut persister jusqu'à la fermeture ou au rechargement de la page.

## Données

Les appréciations ne sont pas envoyées au serveur ni enregistrées dans le wiki, localStorage ou IndexedDB. Elles restent en mémoire, avec une sauvegarde chiffrée volontaire dans un fichier local. Format conservé : wikidebates-private-backup-v1, PBKDF2 SHA-256 (600 000 itérations), AES-GCM 256 bits. Le mot de passe n'est pas récupérable.

Les lectures de fragments utilisent le service de lecture normal avec les droits et cookies habituels. Le serveur peut connaître le titre consulté, la langue, le skin, l'adresse IP et le contexte de navigation ou de connexion ; l'autoévaluation privée n'est donc pas une navigation anonyme. Les appels normaux de lecture ne contiennent ni appréciation, ni coefficient, ni mot de passe, ni archive. Les fragments sont revalidés lors d'une nouvelle consultation après 60 secondes de cache de réponse local ; une révision différente invalide l'appréciation de cet argument. Le résultat décrit les poids attribués aux arguments examinés et ne note pas une personne.

La mise en service n'autorise pas la lecture, la conversion ou la publication de réponses historiques. La validation doit employer des débats et données fictifs exclusivement.

## Recette exigée avant publication

Vérifier sur une installation MediaWiki 1.43.12 isolée : ResourceLoader réel, Vector, Minerva (y compris le fork exact de la ferme), permissions, cache, ouverture des liens, thème clair/sombre, clavier et mobile, reprise et erreurs, révisions et sauvegardes. Contrôler que les réponses ne provoquent aucune écriture de page et que les exercices déclaratifs continuent de fonctionner. Ne pas considérer une fixture DOM seule comme une recette complète.
