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

## 4. Application explicite (après déploiement et validation humaine)

Cette étape est distincte de l'export et de la simulation. Ne jamais
lancer le script d'écriture depuis le worktree temporaire. Il nécessite
l'extension complète installée et sa table d'autocomplétion.

Après avoir examiné le plan, les variantes et la simulation, noter
l'empreinte SHA-256 exacte du rapport approuvé. Le paramètre --approve
lie l'autorisation à ce fichier : il ne constitue pas une preuve
d'équivalence bibliographique ni une signature cryptographique.

```sh
sha256sum "$work/fr-preview.json"

# Remplacer APPROVAL_SHA256 et EXISTING_ACCOUNT par les valeurs validées.
php maintenance/run.php Wikidebates:ApplyBibliographyCorrections --wiki=fr \
	--snapshot="$work/fr-export.json" --plan="$work/fr-plan.json" \
	--preview="$work/fr-preview.json" --approve=APPROVAL_SHA256 \
	--actor=EXISTING_ACCOUNT --journal="$work/fr-apply-01.jsonl" \
	--limit=20 --write
```

Le compte doit déjà exister et avoir les droits de lecture/édition.
Les modifications créent des révisions normales ; aucune écriture SQL
directe des pages et aucun masquage des modifications récentes.
Le script reconstruit toutes les règles à partir de l'export et du
plan, vérifie les empreintes des fichiers, la révision actuelle et
les empreintes avant/après de chaque page. Si la transformation native
avant sauvegarde change d'autres octets, il refuse l'édition.
PageUpdater protège contre les écritures concurrentes par comparaison
de la révision parente. Le titre, la visibilité et les droits sont
également revérifiés immédiatement avant l'enregistrement.

Le journal JSONL est créé exclusivement et synchronisé sur disque
avant chaque tentative puis après validation de la transaction.
Il indique l'ancienne et la nouvelle révision, le résultat et le
curseur. Les pages refusées ne sont pas modifiées. Si une interruption
laisse une tentative sans résultat, vérifier son historique avant
de reprendre. Ne jamais écraser le journal précédent.

Chaque exécution traite au plus 20 pages par défaut (maximum 500).
Pour le lot suivant utiliser --after avec le curseur resume_after
du journal et un nouveau nom de fichier journal. Une page déjà
modifiée ou devenue obsolète est ignorée ; il faut l'exporter et
la valider à nouveau pour la corriger. Une opération n'est pas une
transaction unique sur tout le corpus : les révisions antérieures
restent enregistrées si une erreur interrompt un lot.

Les hooks habituels entretiennent l'index. Le script ne fusionne pas
des URL différentes et ne crée pas de dictionnaire d'alias. Les
règles d'entretien quotidien seront définies après examen du corpus
réel ; aucune tâche automatique n'est activée par ces scripts.

## 5. Validation technique

Le scénario d'intégration FR/EN couvre l'export, la simulation et
l'application explicite dans une base de test isolée : refus de
l'autorisation incorrecte, d'un acteur anonyme et des empreintes de
contenu incohérentes, conflit après simulation, journal de reprise,
révision sauvegardée et actualisation de l'index. Le workflow exécute
ce scénario sur SQLite (PHP 8.3 et 8.4) et MariaDB 11.4 (PHP 8.4),
sans connexion à la production.

## 6. Dates équivalentes et liens de consultation

Une date complète peut être remplacée par une graphie déjà observée du
même jour (par exemple `04 mar 2022` et `4 mars 2022`). Le contrôle
utilise des formats explicites FR/EN et une validation du calendrier,
pas une interprétation approximative. Les dates numériques ambiguës en
anglais, années à deux chiffres, dates partielles, intervalles et dates
invalides ne sont pas assimilés. Les conflits réels restent interdits,
et un changement de date nécessite toujours un justificatif dans le plan.

L'autocomplétion regroupe les métadonnées exactement identiques hors URL.
La fréquence est calculée par page source, pas par URL. Un lien est
proposé seulement s'il est unique parmi les candidats visibles et si
le plafond de recherche n'est pas atteint. Sans lien proposé, le champ
lien du formulaire n'est pas effacé. Les empreintes de l'index et des
exports restent exactes, liens compris ; aucune modification des pages,
du schéma ou réindexation n'est nécessaire pour ce regroupement.
