# Autocomplétion bibliographique (FR/EN)

Le wikicode reste inchangé. Les modèles de références bibliographiques et de
citations alimentent un index local à chaque wiki. Les éditions distinctes ne
sont pas fusionnées : l'identité est le hash de tous les champs bibliographiques
littéraux réutilisables, sans les numéros de page, le texte cité, la localisation
du passage et les avertissements. La sélection est explicite et demande une
confirmation avant de remplacer des champs non vides. Les champs restent
éditables ; un échec de recherche n'empêche jamais une saisie manuelle.

Le mapping est partagé entre PHP et JavaScript dans
`resources/bibliography-fields.json`. Les quatre structures FR/EN sont définies dans le document normatif
[structures_mediawiki_wikidebia.md](https://github.com/wikidebates/wikidebia-project/blob/8f73f3dbbe63ee02ab752e714d8be2ac1753fd3c/norms/normative_reference/01_normes/structures_mediawiki_wikidebia.md)
(§ 3–6). Le champ `numéro` se mappe sur `issue` en anglais ; les noms
exacts des sous-modèles et des champs sont partagés par les extracteurs et
l'interface. Les tests emploient ces structures et le snapshot FR historique.
Les définitions des formulaires en production ne sont pas incluses dans ce
contrat de wikicode. Aucun nouveau champ ISBN/DOI n'est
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

Avant déploiement, vérifier les instances Page Forms ajoutées dynamiquement,
les formulaires réels
de débats et arguments sous Vector et Minerva, puis le cycle
édition/suppression/restauration/masquage et le temps des recherches MariaDB.

Le workflow `native-html` exécute aussi les tests FR/EN sur MariaDB 11.4
isolée, puis mesure la recherche dans un index synthétique de 10 000
références provenant de 100 pages. Les durées de ce laboratoire ne sont
pas des mesures de production ; elles servent à repérer les régressions.

Le fork Page Forms de Wikidébats utilise des `textarea` auto-extensibles
même pour `input type=text`. Les tests reproduisent cette structure, avec
sélection tactile à 320 et 390 px, et navigation clavier sur ordinateur.

Les champs `tokens` et les comboboxes du fork Page Forms utilisent Select2 :
le champ de saisie visible n'a pas de nom, et le contrôle soumis est un
`select` nommé (suffixe `[]` pour les listes). Les recommandations de
titres sont intégrées au menu Select2 existant, par widget lors de son
ouverture, sans modifier globalement le fork. Les éditions portant le
même titre restent distinctes ; leurs identifiants temporaires ne sont
jamais soumis. La saisie libre reste disponible, y compris si l'API
échoue. Les limites de sélection et les séparateurs natifs sont conservés.
Les champs limités aux valeurs existantes, dépendants ou utilisant un
mapping de valeurs ne sont pas remplacés par cet adaptateur.

Le workflow `native-add-argument` teste aussi des formulaires Page Forms
réellement rendus par MediaWiki, avec l'index et l'API réels, la sélection
des éditions dans des citations et des références, le clonage de
répétitions, les valeurs réellement soumises et la saisie manuelle, en FR
et EN sous Vector et Minerva. Les tests isolés ne modifient pas les wikis
de production. Aucune reconstruction d'index n'est requise pour un
changement d'interface seul.

## Regroupement des références complémentaires

Les métadonnées exactes hors URL sont toujours dédupliquées. Dans un
bloc de titre principal complet (article ou ouvrage), les graphies
de clavier approuvées et dates complètes équivalentes peuvent aussi
être regroupées. Le résultat conserve une graphie observée, choisie
par fréquence puis empreinte, et les guillemets doubles restent
distincts. Les titres dont la conversion de clavier changerait le
titre normalisé de recherche restent distincts.

Une référence moins complète est absorbée seulement si une unique
cible maximale observée contient tous ses champs, sans autre variante
potentiellement compatible et avec des indices suffisants :
auteur/date et publication ou éditeur communs, ou même titre,
au moins un autre champ commun et même URL unique de document
(non une page d'accueil). Il ne s'agit pas d'une preuve éditoriale.
Les éditions contradictoires, les cas ambigus et les correspondances
faibles restent proposés séparément. Aucune union artificielle de
métadonnées ni correction du wikicode n'est produite.

Les blocs sont vérifiés avant le classement et la limite de dix
suggestions. Lorsque tous les termes recherchés figurent dans le
titre principal, le résultat initial non tronqué couvre tout le bloc.
Sinon, un second SELECT borné à 500 lignes vérifie au plus 16 blocs
potentiellement redondants, y compris les variantes ne correspondant
pas à l'auteur ou à la date recherchés. Les deux lectures filtrent
les mêmes révisions courantes, les droits anonymes et ceux de
l'utilisateur. Un bloc incomplet, plafonné ou non vérifié conserve
l'ancien regroupement exact ; au-delà de 256 groupes d'un bloc,
aucune absorption complémentaire n'est effectuée. Les fréquences
sont des unions d'IDs de pages, jamais une somme de variantes.
Un lien est proposé seulement s'il appartient au groupe cible
et reste unique parmi les variantes absorbées ; aucune URL d'une
référence incomplète seule n'est transférée à une cible enrichie.

L'audit complet et l'audit quotidien utilisent la même classification.
Aucun nouveau schéma, index SQL, cache, accès au wikicode ni appel IA
n'est nécessaire. Les benchmarks MariaDB existants continuent à mesurer
les requêtes courtes, fréquentes, rares et par auteur.

## Titre principal : article ou ouvrage

Le champ renseigné `article` désigne la référence principale. Dans
le champ Article, les suggestions restituent donc les métadonnées
de cet article, y compris le nom de sa publication. Dans le champ
Ouvrage, ces mêmes références ne fournissent que le nom de leur
publication, par exemple `{ "work": "Le Figaro" }`, sans titre d'article,
auteur, date, éditeur ou URL. Le nom doit lui-même correspondre aux
termes recherchés. Les noms littéralement identiques sont dédupliqués
avant la limite de dix résultats et classés selon les pages sources
distinctes. Cette projection ne nécessite pas de comparaison des
éditions d'articles, même lorsque le plafond de lignes est atteint.
Les graphies différentes restent distinctes ; le plafond de 500 lignes
peut toujours limiter la couverture des recherches très fréquentes.

Un ouvrage autonome (sans article) conserve ses métadonnées et ses
éditions. S'il partage son titre avec une publication, les références
complètes restent distinctes ; une suggestion composée du seul titre
n'apparaît qu'une fois. Le choix d'un nom seul ne modifie que le champ
Ouvrage : tous les autres champs, y compris un article, ses auteurs,
sa date et son lien déjà saisis, sont préservés sans confirmation.
Lorsque le nom est identique à la saisie manuelle, Select2 n'affiche
pas deux choix identiques. La saisie libre reste disponible.
Les autres sélections bibliographiques conservent les confirmations
existantes. Aucun changement de l'index, du schéma, du wikicode,
des formulaires ou de l'audit éditorial n'est requis.

Sur les champs bibliographiques de type tokens, le contrôle de
suppression est exclu du glisser-déposer natif de SortableJS. Le
diagnostic Minerva a aussi montré qu'un mousedown consécutif au
geste tactile déplaçait le focus vers la saisie et faisait défiler
la page avant le mouseup : le clic atteignait alors la liste plutôt
que la croix. Seul le comportement par défaut du mousedown primaire
sur cette croix est annulé. Le geste tactile et le clic natif de
Select2 restent responsables de la suppression, sans simulation d'un
clic ni modification directe de la sélection. Les filtres personnalisés
existants et les champs non bibliographiques ne sont pas modifiés.
