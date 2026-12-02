# Rationalisation bibliographique initiale assistée par IA

Cette première étape est **en lecture seule** : aucun code ne modifie les
pages, l'index ou le schéma de base. Elle n'ajoute pas d'API IA, de table, de
cache ou de tâche quotidienne. Le wikicode reste l'unique source de vérité.

## 1. Export et préparation hors ligne

Depuis la racine MediaWiki, après installation des scripts :

```sh
work=$(mktemp -d "$HOME/wd-bibliography.XXXXXX")
for wiki in fr en; do
	php maintenance/run.php Wikidebates:ExportBibliography --wiki="$wiki" --output="$work/$wiki-export.json" || exit 1
	php extensions/Wikidebates/maintenance/AuditBibliography.php "$work/$wiki-export.json" "$work/$wiki-audit.json" || exit 1
done
printf '%s\n' "$work"
```

L'export lit les révisions publiques actuelles dans l'espace principal,
par lots de 200 pages, même si la table d'autocomplétion n'existe pas.
Il contient les références littérales distinctes, leur empreinte exacte,
les IDs de pages et de révisions et le nombre d'occurrences. Les citations,
numéros de page, localisations, avertissements et liens avec fragment ne
sont pas exportés. Les listes non littérales, métadonnées complexes et
structures ambiguës sont comptabilisées ; elles ne sont pas corrigées.
--limit N permet un échantillonnage (le JSON le signale).
Les fichiers existants ne sont jamais écrasés.

Le second script fonctionne hors ligne avec PHP 8.4, intl et mbstring.
Il construit des groupes de candidats par titre normalisé et mots
significatifs communs (titre/auteur), sans comparaison quadratique.
Les groupes peuvent se recouper et contiennent aussi des éditions
différentes : **ce ne sont pas des décisions de fusion**.
Les rapprochements sans mot commun peuvent ne pas être détectés ; le
fichier audit conserve néanmoins toutes les références distinctes.
Transmettre les fichiers fr-audit.json et en-audit.json à ChatGPT. Garder
les exports complets localement (ils contiennent les révisions et les IDs).

Si la PR d'autocomplétion n'est pas encore déployée, on peut tester ces
scripts dans un worktree séparé de Core, sans toucher à l'installation
web. Le wrapper MediaWiki accepte les chemins absolus ; les scripts
chargent leurs classes depuis leur propre checkout. Ne pas utiliser ce
mode pour des écritures.

## 2. Contrat du plan proposé par l'IA

Un plan JSON par wiki : version 1, wiki (identique à l'export),
snapshot_sha256 (fourni dans l'audit) et corrections.
Chaque correction contient from (hash source), to (hash cible existante),
reason (justification) et, en cas de modification d'informations
d'édition, edition_evidence (preuve à examiner humainement). Le champ
facultatif pages est une liste d'IDs sélectionnés dans l'export ; sinon
toutes les pages de cette référence sont visées.

Le plan n'invente aucune valeur : il choisit une référence déjà observée
plus complète ou mieux orthographiée. Il ne supprime aucun champ existant,
ne change jamais un lien, refuse les dates/volumes/numéros contradictoires,
les passages d'article à livre et les plans cycliques/transitifs. Un
justificatif textuel n'est pas une preuve vérifiée : la validation humaine
reste impérative, notamment pour l'identité de l'édition.
Les variantes qui nécessitent une nouvelle forme canonique absente du
corpus ou une correction factuelle contradictoire sont réservées à un
traitement ultérieur, distinct.

## 3. Simulation avant application

```sh
php maintenance/run.php Wikidebates:PreviewBibliographyCorrections --wiki=fr \
	--snapshot="$work/fr-export.json" --plan="$work/fr-plan.json" \
	--output="$work/fr-preview.json"
```

Le script vérifie le wiki et l'empreinte du fichier, relit la révision
courante, refuse les pages modifiées depuis l'export, retrouve chaque
occurrence et simule la réécriture précise des paramètres. Il ne
réécrit pas le texte de la citation ni ses localisateurs. Les changements
et empreintes avant/après sont inscrits dans le rapport, sans sauver
de page. Une page avec une occurrence ambiguë ou manquante est refusée
en entier. Il faudra revalider une page devenue obsolète.

L'étape d'écriture (PageUpdater avec comparaison de révision, droits,
journalisation et tests de concurrence) et le dictionnaire d'alias
quotidien seront ajoutés après l'analyse réelle du corpus et validation
du plan. Ce premier lot ne peut pas déclencher d'édition massive.
