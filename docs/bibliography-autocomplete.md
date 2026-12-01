# Autocomplétion bibliographique (FR/EN)

Le wikicode reste inchangé. Les modèles de références bibliographiques et de
citations alimentent un index local à chaque wiki. Les éditions distinctes ne
sont pas fusionnées : l'identité est le hash de tous les champs bibliographiques
littéraux réutilisables, sans les numéros de page, le texte cité, la localisation
du passage et les avertissements. La sélection est explicite et demande une
confirmation avant de remplacer des champs non vides. Les champs restent
éditables ; un échec de recherche n'empêche jamais une saisie manuelle.

Le mapping est partagé entre PHP et JavaScript dans
`resources/bibliography-fields.json`. Les champs FR de la bibliographie sont
issus du snapshot historique du wiki. Les listes de citations et les noms
anglais restent à confirmer par lecture des formulaires et modèles actuels en
production avant de fusionner la PR. Les exemples EN sont des fixtures
synthétiques, pas une capture du wiki EN. Aucun nouveau champ ISBN/DOI n'est
inventé. Les valeurs dynamiques, liens internes et autres syntaxes complexes
ne sont pas réutilisées par le premier extracteur.

## Déploiement après validation

Depuis la racine MediaWiki de la ferme, après mise à jour des fichiers de
l'extension, sur chaque wiki :

```sh
for wiki in fr en; do
	php maintenance/run.php update --wiki="$wiki" --quick || exit 1
	php maintenance/run.php Wikidebates:RebuildBibliography --wiki="$wiki" || exit 1
	php maintenance/run.php Wikidebates:RebuildBibliography --wiki="$wiki" --write || exit 1
done
```

Sans --write, la commande est un audit en lecture seule. --after PAGE_ID et
--limit N permettent un audit ou un remplissage partiel et reprenable. Aucun
rendu ni contenu wiki n'est modifié. Les résultats se dédupliquent côté serveur
et sont limités à 10 suggestions. L'index est mis à jour après les écritures,
déplacements, suppressions, restaurations et changements de visibilité. Les
résultats sont filtrés sur la révision courante publique et le droit de lecture,
même si une mise à jour différée a échoué. Les recherches passent par la base
primaire pour la visibilité et ne lisent pas le wikicode.

La recherche (250 ms après trois caractères) utilise des termes normalisés
insensibles à la casse et aux accents. Le LIKE parcourt l'index bibliographique,
pas les pages. La première version n'ajoute ni Redis ni SMW ; la taille réelle
de l'index et le temps de recherche doivent être mesurés après l'audit.
Le plafond de 500 lignes candidates borne les contrôles de visibilité ; le
classement sur des correspondances très fréquentes est donc approximatif.

## Tests

```sh
php tests/run.php
npm ci --prefix tests --ignore-scripts
node --test tests/js/bibliography.test.cjs
MW_INSTALL_PATH=/path/to/mediawiki-1.43 php tests/bibliographyMediaWiki.php fr
MW_INSTALL_PATH=/path/to/mediawiki-1.43 php tests/bibliographyMediaWiki.php en
```

Avant déploiement, vérifier les noms de modèles/paramètres FR et EN,
les instances Page Forms ajoutées dynamiquement, les formulaires réels
de débats et arguments sous Vector et Minerva, puis le cycle
édition/suppression/restauration/masquage et le temps des recherches MariaDB.
