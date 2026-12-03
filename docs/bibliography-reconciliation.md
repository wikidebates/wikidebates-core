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


## 7. Entretien quotidien en lecture seule

Après le déploiement et le premier remplissage de l'index, le script
DailyBibliographyAudit lit uniquement les lignes de métadonnées
actuelles et publiques, en joignant les révisions courantes. Il ne
relit pas le wikicode des 30 618 pages. L'index continue à être
actualisé par les hooks habituels.

Il distingue les variantes de liens (information, déjà dédupliquées
dans l'autocomplétion), les variantes typographiques ou d'accents,
les formats de date équivalents, les articles partageant exactement
le titre, la date et l'URL, et les rapprochements plus larges de
titre/auteur. Ces groupes sont des signaux à examiner : pas des
équivalences approuvées, pas des plans d'écriture. Les accents, la
casse ou une URL identique ne sont pas à eux seuls des preuves
suffisantes pour une correction automatique.

```sh
work="$HOME/wd-bibliography-daily"
umask 077
mkdir -p "$work"
php maintenance/run.php Wikidebates:DailyBibliographyAudit --wiki=fr \
	--output="$work/fr-$(date +%F).json"
```

Le jour suivant, passer le fichier de la veille avec --previous et
un nouveau chemin --output. Chaque rapport conserve les identités
courantes et la liste des groupes détectés pour servir de référence
au suivant ; il ne détaille que les références nouvellement apparues
et les groupes nouveaux ou dont les membres ont changé. Une hausse
de fréquence ne rouvre pas à elle seule une ancienne alerte. Si une
variante disparaît puis revient, elle est à nouveau signalée.
Le rapport ne reprend aucune métadonnée ancienne qui n'est plus
visible dans l'index. Il ne contient pas les IDs de pages, les
révisions, ni le texte des citations.

Les fréquences sont des nombres de pages par référence, non des
nombres de citations. L'index étant dérivé, le rapport ne prouve
pas son exhaustivité : une initialisation incomplète ou un hook
de sauvegarde interrompu peuvent faire manquer une référence.
Un index vide produit un avertissement, et au-delà de 100 000
lignes courantes le script refuse de produire un rapport tronqué.
Les fichiers sont créés exclusivement, jamais écrasés.

Pour transformer un nouveau rapprochement en correction, refaire
un export des sources actuelles et utiliser la chaîne plan,
simulation et approbation explicite. Aucun dictionnaire
d'équivalences non validées, aucun appel d'IA, aucune tâche cron,
ni aucune écriture du wiki n'est ajouté par ce script.

## 8. Normalisation des caractères accessibles au clavier

Les apostrophes droites, oe/Oe, ae/Ae, le tiret simple,
les trois points et les espaces ordinaires sont privilégiés dans les
métadonnées bibliographiques FR/EN. Les accents et les guillemets doubles
(« », “ ” et droits) restent inchangés. Les anciens rapprochements qui
modifieraient la suite de guillemets d'un champ existant conservent ce
champ source, tout en permettant les autres corrections et substitutions
approuvées. Le writer refuse aussi les anciens rapports qui modifieraient
les guillemets. Refaire l'export et la simulation ; les rapports préparés
avec l'ancienne cartographie ne sont plus valides.
La conversion déterministe est partagée avec Page Forms par le mapping
keyboard de bibliography-fields.json. Elle exclut les liens, le texte
cité, les localisateurs, les champs complexes et les séquences susceptibles
de créer du balisage d'apostrophes. Les formulaires normalisent uniquement
les champs saisis/modifiés ou remplis par une suggestion, pas les champs
historiques simplement ouverts. Les éditions directes du wikicode ne sont
pas automatiquement réécrites.

Après un lot partiel, conserver l'export, le plan, la simulation et les
journaux précédents. Faire un export actuel complet dans un nouveau fichier.
Préparer le plan avec :

```sh
php extensions/Wikidebates/maintenance/PrepareKeyboardBibliographyPlan.php \\
	"$work/fr-export.json" "$work/fr-plan-actualise.json" \\
	"$work/fr-export-keyboard.json" "$work/fr-plan-keyboard.json" "$work/fr-review-keyboard.json"
```

Le plan conserve les rapprochements antérieurs encore observables sur les
pages d'origine, puis normalise les valeurs finales (même si leur graphie
au clavier n'existe pas encore). Les propositions manquantes sont listées
sans rapprochement approximatif. Une ancienne correction purement
typographique peut devenir une non-opération. Les corrections déjà
sauvegardées ne sont pas annulées : la normalisation repart de la révision
courante, sans écraser d'autres modifications. Aucun ancien rapport ni
ancienne approbation ne peut être réutilisé. Examiner le rapport JSON,
relancer PreviewBibliographyCorrections avec les nouveaux fichiers et
approuver explicitement son empreinte avant toute écriture. Les pages
dangereuses ou modifiées depuis l'export restent refusées. Ne pas reprendre
les anciens curseurs ; les nouvelles corrections couvrent aussi les pages
déjà traitées et les références sans doublon connu.

Le writer refuse également les anciens plans approuvés qui tentent encore
d'introduire une variante de clavier. Les plans historiques restent lisibles
par le préparateur, afin de les rebaser sans perdre les choix éditoriaux.

La cartographie couvre aussi l'apostrophe modificative U+02BC et le tiret
insécable U+2011, effectivement observés dans les exports FR/EN.

## 9. Audit des références complémentaires

Avant de modifier le classement de l'autocomplétion, mesurer les
variantes sur l'ensemble de l'index courant. Utiliser un répertoire
distinct de l'audit quotidien, sans modifier son lien latest :

```sh
umask 077
work=$(mktemp -d "$HOME/wd-bibliography-compatibility.XXXXXX")
for wiki in fr en; do
	php maintenance/run.php Wikidebates:DailyBibliographyAudit --wiki="$wiki" \
		--output="$work/$wiki-full.json" || exit 1
	php extensions/Wikidebates/maintenance/AuditBibliographyCompatibility.php \
		"$work/$wiki-full.json" "$work/$wiki-compatibility.json" || exit 1
done
printf '%s\n' "$work"
```

Le second script est hors ligne (PHP avec intl et mbstring). Il exige
un rapport quotidien complet, sans --previous, et vérifie l'inventaire
et les empreintes exactes. Il ne consulte pas MediaWiki, ne modifie
ni l'index ni le wikicode, et ne génère pas de plan d'écriture. Il
fonctionne aussi depuis un checkout séparé de Core, avec un rapport
complet exporté par la version actuelle de DailyBibliographyAudit.
Les deux rapports compatibility.json suffisent pour examiner les
cas détectés. Un index vide ou incomplet doit être vérifié avant
d'interpréter les résultats.

Le rapport distingue les références exactes, le regroupement existant
hors URL, et les métadonnées équivalentes selon les substitutions de
clavier approuvées et les dates complètes non ambiguës. Les accents,
la casse et les guillemets doubles ne sont pas assimilés pour établir
une identité. Aucun champ non vide contradictoire n'est remplacé.
Les groupes sont bloqués par type (article ou ouvrage) et titre
principal normalisé. La relation stricte exige que chaque champ non
vide de la source soit également présent et équivalent dans la cible,
qui comporte au moins un champ supplémentaire.

- strong_unique : une seule cible maximale, aucun autre groupe
  compatible non contenu dans cette cible dans le bloc, et auteur/date
  communs avec éditeur (ouvrage), publication (article) ou URL unique
  observée en commun.
- weak_unique : même unicité dans le bloc, mais informations
  bibliographiques insuffisantes pour privilégier la cible.
- ambiguous : plusieurs cibles maximales ou un autre groupe
  potentiellement compatible, même s'il n'est pas lui-même un
  sur-ensemble strict. Deux éditions ne sont jamais rapprochées par
  chaînage via une référence incomplète. Les dates de précision
  différente peuvent empêcher un regroupement, mais ne sont pas
  assimilées.

Ces catégories sont des propositions à examiner, pas des preuves
d'identité. Le nombre de sources strong_unique mesure une réduction
potentielle des groupes de métadonnées dans l'inventaire, pas le
nombre de suggestions supprimées pour toutes les requêtes. Les
variantes dont les titres normalisés diffèrent et les abréviations
d'auteurs peuvent encore nécessiter un examen éditorial. Les blocs
de plus de 256 groupes sont signalés et laissés sans décision.
Le rapport conserve les empreintes observées, les champs comparés,
la cible représentative, les compléments et les concurrents. Il
n'additionne pas les fréquences de variantes pouvant être sur la
même page. Il ne choisit pas de nouvelle URL. Les pages, le schéma,
l'API d'autocomplétion et la tâche quotidienne existante restent
inchangés à ce stade. Une modification de l'affichage ou un plan
éditorial sera évalué séparément après examen du corpus.

### Critères ajustés après le premier audit FR/EN

Une URL de document identique et unique dans les deux groupes peut
aussi corroborer une correspondance forte lorsque l'auteur ou la date
est précisément le champ absent. Le titre principal et au moins un
autre champ doivent correspondre ; les URL racines et pages d'accueil
usuelles sont exclues. Une URL non racine peut néanmoins désigner une
collection plutôt qu'un document : ce critère reste un indice pour
la présentation, pas une validation éditoriale. Les titres dont la
normalisation de clavier changerait le bloc de recherche restent
distincts jusqu'à correction du wikicode.

Le regroupement de l'autocomplétion utilise les mêmes relations dans
les blocs de titre vérifiés. DailyBibliographyAudit ajoute les
catégories complementary_strong_unique, complementary_weak_unique et
complementary_ambiguous (les groupes identiques peuvent se recouper).
Le rapport quotidien précédent reste compatible ; les nouvelles
catégories sont signalées au premier passage, puis suivent la logique
de delta habituelle. La tâche cron existante n'a pas à être modifiée.
Les changements sont uniquement des suggestions et des alertes en
lecture seule. Le plan, la simulation et l'approbation explicite restent
obligatoires pour toute correction de pages.

## 10. Audit de structure Article / Ouvrage

Lancer un nouvel export complet (sans --limit), puis l'audit hors ligne :

```sh
umask 077
work=$(mktemp -d "$HOME/wd-bibliography-structure.XXXXXX")
for wiki in fr en; do
	php maintenance/run.php Wikidebates:ExportBibliography --wiki="$wiki" \
		--output="$work/$wiki-export.json" || exit 1
	php extensions/Wikidebates/maintenance/AuditBibliographyStructure.php \
		"$work/$wiki-export.json" "$work/$wiki-structure.json" || exit 1
done
printf '%s\n' "$work"
```

Le rapport valide les empreintes des références, l'absence d'échantillonnage
et les totaux d'identités et d'occurrences. Il conserve les références sans
article, celles dont l'article n'a pas d'ouvrage, et les candidats de type
opposé associés par titre principal normalisé ou URL strictement identique.
Il présente aussi les noms de publications déjà observés dans des références
d'articles, et les domaines communs (seul le préfixe www est ignoré).

Les groupes croisés conservent **tous** les candidats, même contradictoires.
Les indicateurs se recoupent : les totaux ne doivent pas être additionnés.
Les rapprochements par titre peuvent concerner un chapitre et son livre,
ou un ouvrage mal enregistré en article. Un site peut proposer à la fois
des livres, des articles, des vidéos et des rapports. Même une URL identique
peut désigner une collection, une édition ou un numéro entier. Le rapport
ne décide donc jamais du sens d'une correction et ne propose pas de plan
exécutable. Les références sans signal sont conservées dans l'inventaire
pour permettre une recherche éditoriale manuelle.

Transmettre uniquement les deux fichiers structure.json pour l'examen :
ils ne contiennent ni texte cité, ni IDs de pages, ni IDs de révisions.
Conserver les exports complets sur le serveur. Les compteurs de contenu
non pris en charge restent visibles dans source_statistics. L'audit ne
contacte aucun site et ne modifie ni les pages ni l'index. Le writer
bibliographique ordinaire continue à refuser les changements de type ;
un mécanisme distinct de reclassement nécessitera une validation explicite
et des tests de conservation des métadonnées et localisateurs.

## 11. Reclassement explicitement validé

Le type de plan séparé "bibliography-structure-plan" (version 1) conserve
les mêmes champs wiki, snapshot_sha256 et corrections que le plan ordinaire,
mais chaque correction contient from (empreinte exacte), operation,
reason, evidence et source_url (URL HTTP(S) de la preuve examinée).
Le champ pages reste facultatif. Les seuls types d'opération sont :

- complete_article : ajouter article, sans changer l'ouvrage existant.
- complete_work : ajouter publication, sans changer l'article existant.
- work_to_article : déplacer le titre littéral de work vers article,
  renseigner publication dans work.
- article_to_work : déplacer le titre littéral de article vers work et
  vider article. Un ancien work distinct du titre ou de l'éditeur existant
  est refusé pour éviter toute perte de données.
- article_to_work_and_publisher : déplacer article vers work et l'ancien
  work vers publisher, seulement si le champ publisher était vide.

Aucun changement arbitraire d'auteur, date, numéro, volume, lieu ou URL
n'est accepté ; le plan ne permet pas de modifier un titre déjà présent
autrement qu'en le déplaçant littéralement. Un éditeur mal classé dans
work peut être déplacé mais non remplacé. Les nouveaux titres doivent
être littéraux et respecter les conventions clavier. Le texte cité et les
localisateurs restent protégés par le même moteur de réécriture.
Les justificatifs sont des assertions éditoriales à vérifier, pas des
preuves authentifiées par le code ; le script ne consulte aucun site.

Utiliser un export complet, non échantillonné, et les scripts habituels
PreviewBibliographyCorrections puis ApplyBibliographyCorrections avec le
SHA-256 de la simulation explicitement approuvée. Les nouvelles identités
sont calculées à partir des champs originaux et de l'opération, avec leur
URL d'origine. Une seconde extraction vérifie toutes les références et
les compteurs d'exclusion de la page après réécriture. Les règles sont
reconstruites avant écriture. Les plans ordinaires continuent à interdire
les reclassements, et la normalisation clavier ne peut pas être combinée
avec ce type de plan. Une nouvelle revue est nécessaire pour rebaser un
plan de structure sur un autre export.
