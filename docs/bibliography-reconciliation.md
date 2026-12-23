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
corpus relèvent du plan distinct de métadonnées décrit en section 13.
Les contradictions d'édition ne sont pas assimilées.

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

## 12. Enrichissement des auteurs et paramètres vides par lots FR/EN

Le reclassement retire maintenant le paramètre article devenu inutile au
lieu d'écrire article=, ainsi que les autres paramètres bibliographiques
littéralement vides de l'occurrence reclassée. ExportBibliography compte également les occurrences
et les paramètres bibliographiques littéralement vides. Les champs absents
ne sont pas comptés. Un nouvel export est nécessaire, car l'empreinte
bibliographique d'une occurrence ne distingue pas un champ vide d'un champ
absent.

PrepareBibliographyEnrichment compare les deux exports complets ensemble.
Un nom d'auteur est proposé seulement si une attribution est unique parmi
les variantes compatibles du titre et si au moins un donneur possède des
ancrages exacts : titre et URL documentaire, ou titre d'article, publication
et jour de publication, ou titre d'ouvrage, éditeur et date. Une URL
partagée par des titres différents n'est pas un ancrage documentaire.
Une différence de précision de date ou d'orthographe peut empêcher une
proposition forte. Les concurrents, les titres courts, les URL de
collection et les valeurs génériques sont signalés pour examen. Le
script ne cherche pas à identifier un auteur absent avec le seul nom
de son éditeur. Les références déjà attribuées ne sont pas modifiées.

Le rapport authors-review.json ne contient pas les IDs de pages ni
de révisions ; il contient les métadonnées publiques, les propositions
et leurs concurrents. Un plan distinct "bibliography-enrichment-plan"
permet uniquement de remplir authors lorsqu'il est absent, avec une
preuve interne (wiki et empreinte des donneurs) ou externe (URL et note
éditoriale). Il peut aussi activer remove_empty_metadata. Dans ce cas
seuls les paramètres de la liste des métadonnées bibliographiques dont
la valeur est littéralement vide sont supprimés. Les champs non
bibliographiques, citations, avertissements, localisateurs, liens non
vides et structures ambiguës sont préservés. Un champ vide dans une
structure non éditable est compté séparément, sans être nettoyé.
Le nettoyage seul conserve la même empreinte bibliographique ; les
nombres d'occurrences réellement modifiées sont validés séparément des
occurrences correspondant à l'identité. Le writer réextrait toutes les
références après réécriture, vérifie les empreintes des pages et crée
des révisions normales. Il refuse les plans mélangeant les autres
types de corrections avec l'enrichissement. Les anciens plans et
exports restent utilisables pour les opérations ordinaires ; une
ancienne simulation de reclassement qui vidait article doit être refaite.

Après déploiement, depuis la racine MediaWiki :

```sh
umask 077
work=$(mktemp -d "$HOME/wd-bibliography-enrichment.XXXXXX")
for wiki in fr en; do
	php maintenance/run.php Wikidebates:ExportBibliography \
		--wiki="$wiki" --output="$work/$wiki-export.json" \
		> "$work/$wiki-export.log" || exit 1
done
src=extensions/Wikidebates/maintenance
php "$src/PrepareBibliographyEnrichment.php" \
	"$work/fr-export.json" "$work/en-export.json" "$work/internal"
printf '%s\n' "$work"
```

### Collecte facultative des signatures explicites des documents liés

Le collecteur Python 3 (bibliothèque standard, sans clé API) traite
toutes les URL distinctes des références sans proposition interne.
Il extrait les listes d'auteurs explicites des métadonnées JSON-LD et
Highwire (citation_author), ainsi que des indices OpenGraph de moindre
confiance. Il ne lit pas le texte de la citation, n'infère pas d'auteur
à partir du nom de domaine et n'utilise pas le publisher comme author.
Il ne renvoie que des métadonnées, jamais le contenu HTML brut.

L'option explicite --fetch-public-metadata autorise les requêtes vers
les documents publics. Les adresses privées/réservées, les ports
non standard, les identifiants dans les URL, les redirections non
validées, les réponses trop grandes, les formats non HTML et les
restrictions robots sont refusés. Les sockets utilisent les adresses
DNS vérifiées et TLS valide le nom du serveur. Aucun cookie, proxy,
identifiant ni contournement de blocage/abonnement. Au plus quatre
requêtes concurrentes par défaut, une requête à la fois par hôte
avec une seconde de délai après chaque réponse ; un 429 bloque l'hôte
pour cette exécution. Les résultats, y compris les refus, sont mis
en cache par URL dans un sous-répertoire privé pour reprendre un lot
interrompu. Pour retenter les refus ultérieurement, utiliser un nouveau
fichier de sortie et cache. Les PDF, pages sans métadonnées, documents
sans lien et documents inaccessibles devront être vérifiés autrement.

```sh
python3 "$src/CollectBibliographyAuthorEvidence.py" \
	"$work/internal/authors-review.json" "$work/evidence.json" \
	--fetch-public-metadata --workers 4

php "$src/PrepareBibliographyEnrichment.php" \
	"$work/fr-export.json" "$work/en-export.json" "$work/final" \
	"$work/evidence.json"

for wiki in fr en; do
	php maintenance/run.php Wikidebates:PreviewBibliographyCorrections \
		--wiki="$wiki" --snapshot="$work/$wiki-export.json" \
		--plan="$work/final/$wiki-plan.json" \
		--output="$work/final/$wiki-preview.json" || exit 1
	sha256sum "$work/final/$wiki-preview.json"
done
```

Sans collecte externe, simuler les plans du répertoire internal.
Le préparateur vérifie les empreintes exactes des deux exports,
l'URL initiale, le titre du document et les contradictions avec les
métadonnées et les auteurs du corpus. Seules les signatures structurées
concordantes peuvent devenir des propositions externes. Le nom d'auteur
reste celui explicitement crédité, avec les substitutions clavier déjà
approuvées ; les auteurs multiples sont séparés par des virgules. Les
signatures contradictoires, les titres incomplets et les simples
métadonnées de page restent à examiner. La collecte n'est pas une
preuve que chaque attribution publiée est exacte.

Transmettre authors-review.json (internal ou final) et les résumés
de simulation pour validation éditoriale ; conserver les exports,
plans et previews localement. Aucune page n'est modifiée par ces
commandes. Après approbation explicite du SHA-256 de chaque simulation,
utiliser ApplyBibliographyCorrections par lots d'au plus 500 pages,
avec un nouveau journal et le curseur resume_after à chaque lot.
Ne jamais réutiliser une approbation après un nouvel export ou une
modification du plan. Une tâche réseau n'est pas ajoutée au cron ni
au traitement des requêtes MediaWiki.

## 13. Corrections de métadonnées avec preuves par champ

Le type séparé `bibliography-metadata-plan` (version 1) permet de
compléter plusieurs champs à la fois ou de corriger un champ déjà
renseigné, sans imposer l'existence d'une référence cible complète.
Il est lié à un export complet et exact de chaque wiki. Exemple de
correction (les empreintes sont à remplacer par celles de l'export) :

```json
{
	"version": 1,
	"type": "bibliography-metadata-plan",
	"wiki": "frwikidebates",
	"snapshot_sha256": "<empreinte de l'export>",
	"corrections": [
		{
			"from": "<empreinte source>",
			"changes": {
				"authors": "Ada Test",
				"work": "Revue Exemple"
			},
			"reason": "Métadonnées vérifiées sur le même document",
			"evidence": {
				"authors": {
					"kind": "corpus",
					"hash": "<empreinte du donneur dans cet export>",
					"note": "Même document, auteur confirmé"
				},
				"work": {
					"kind": "external",
					"url": "https://example.test/article",
					"note": "Nom de la revue sur le document original"
				}
			}
		}
	]
}
```

Les valeurs sont littérales et respectent les conventions clavier.
Chaque champ modifié exige une preuve distincte. Un donneur interne
doit porter exactement la valeur proposée, avoir le même type et le
même titre principal normalisé, une URL identique ou un ancrage commun
strict auteur/date/éditeur (et publication pour un article), et aucune
contradiction d'édition reconnue. Tous les donneurs d'une correction
sont également comparés entre eux et avec les métadonnées finales.
Un champ utilisé comme preuve ne peut pas être remplacé dans le même
plan. Une URL externe et sa note sont des assertions éditoriales :
le moteur ne consulte ni n'authentifie le document. Une URL identique
ne prouve pas à elle seule une identité documentaire.

Les champs permis sont authors, article, work, publisher, place,
date, volume et number. Le plan ne peut changer ni le lien, ni le
type article/ouvrage (utiliser le plan de structure), ni supprimer
un champ renseigné. Il conserve les guillemets des champs existants,
refuse les dates/volumes/numéros contradictoires ou ambigus et retire
uniquement les paramètres de métadonnées littéralement vides des
occurrences modifiées. Les champs non bibliographiques sont protégés.

Deux références incomplètes peuvent converger vers une nouvelle
empreinte, même si aucune cible complète n'existe dans le corpus.
La fusion n'est effective dans l'inventaire exact que si les champs
finaux, liens compris, sont identiques. Il n'y a pas de fusion en
chaîne ou de remplacement cyclique. L'option pages reste disponible.

Utiliser les mêmes commandes de simulation et d'application explicite
qu'aux sections 3 et 4. Le moteur reconstruit les règles, réextrait
toutes les références après réécriture, vérifie les empreintes des
pages et refuse les changements concurrents. Une nouvelle revue est
obligatoire après un nouvel export ; ni l'ancien rapport ni
l'approbation ne peuvent être réutilisés. Ne pas mélanger ces plans
avec la normalisation clavier. Aucune tâche automatique, écriture
directe de l'index ou modification du schéma n'est introduite.

## Conventions de mise en forme des références

Les dates numériques françaises avec des tirets jour-mois-année sont reconnues
pour comparer les dates, mais leur écriture est refusée : utiliser `08/10/2021`
ou `8 octobre 2021`. Une date déjà correcte ne doit pas être modifiée sans
raison. Une preuve `date_equivalence` (avec `note`) n'est admise que pour deux
dates complètes et non ambiguës correspondant au même jour, jamais pour un
autre champ ni pour compléter la précision d'une date.

Les champs manquants sont insérés à leur emplacement canonique, distinct
pour une citation et une référence bibliographique. Lorsqu'une occurrence
fait déjà l'objet d'une correction de métadonnées, le précontrôle normalise
aussi un préfixe de pagination simple (`p. 169` devient `169`), sans changer
le numéro ni la plage. Les cas complexes restent inchangés. Les empreintes
du précontrôle incluent ces transformations : recalculer et approuver un
nouveau précontrôle après toute mise à jour du moteur de réconciliation.

Les résumés publics distinguent complétion, correction et harmonisation.
L'empreinte d'approbation reste dans le journal technique. Les modifications
sont marquées comme robot uniquement si le compte dispose du droit `bot`.

## Noms des auteurs : uniquement la liste des noms

Les paramètres `auteurs` et `authors` ne contiennent que les noms des auteurs,
individuels ou collectifs, effectivement responsables de l'ouvrage ou de
l'article. Pour un ouvrage collectif, conserver les noms des responsables
crédités sans l'indication de rôle (`dir.`, `ed.`, `eds.`). Les préfaciers,
postfaciers, traducteurs et autres intervenants secondaires ne sont pas ajoutés
à la liste du seul fait de ce rôle. Ne pas déplacer leurs mentions vers un autre
champ. Les titres professionnels et les marques comme `et al.` ne sont pas des
noms ; une attribution incomplète doit être vérifiée, sans inventer des auteurs.

La préparation des complétions et l'écriture des corrections automatiques
refusent les annotations explicites de rôle. Ce contrôle n'essaie pas de deviner
si un nom non étiqueté est celui d'un auteur, d'un traducteur ou d'un préfacier.
Les corrections anciennes et les formulaires manuels ne sont pas réécrits par
ce garde-fou ; une campagne distincte corrige les données existantes.

Les noms multiples sont séparés par des virgules, en français comme en
anglais. L'audit quotidien signale les identités dont le champ auteurs
contient un séparateur potentiel (`et`, `and`, `avec`, `with`, point-virgule
ou esperluette entourée d'au moins une espace) sous la catégorie
`possible_author_separator`. Chaque signalement concerne une seule identité,
indépendamment des groupes de rapprochement. Les deux langues sont
contrôlées sur chaque wiki, y compris les références importées.

Il s'agit uniquement d'un signalement éditorial : une conjonction peut faire
partie du nom officiel d'un organisme. Aucune séparation automatique,
modification de la saisie manuelle ou écriture de pages n'est effectuée.
Les rapports précédents restent compatibles ; les signalements inchangés
ne sont pas répétés et les réintroductions sont signalées. La tâche cron
et le schéma de base restent inchangés.
