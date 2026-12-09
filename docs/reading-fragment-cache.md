# Extraits préparés pour le mode lecture

L’API `action=wikidebatesreading` reste le point d’accès du lecteur, de ses
préchargements et de ses aperçus. Pour une demande anonyme éligible, elle cherche,
dans cet ordre : l’extrait valide, le fichier natif Vector valide, le fichier
MinervaFileCache valide, puis le rendu MediaWiki par ApiParse et son parser cache.
Elle conserve l’extrait obtenu. Un fichier absent ne déclenche jamais une requête
HTTP destinée à construire un autre fichier complet.

## Installation et configuration

Mettre à jour Wikidebates ; aucun `update.php` n’est nécessaire. Le cache d’extraits
est actif par défaut et ne nécessite pas MinervaFileCache. Pour bénéficier de la
seconde source, installer aussi [MinervaFileCache](../extensions/MinervaFileCache/README.md).
Activer le cache natif et choisir Vector comme habillage par défaut :

```php
$wgUseFileCache = true;
$wgDefaultSkin = 'vector'; // ou vector-2022
$wgFileCacheDirectory = '/var/cache/mediawiki/vector';
$wgWikidebatesReadingCacheDirectory = '/var/cache/mediawiki/reading';
$wgWikidebatesReadingCacheTTL = 2592000;
$wgMinervaFileCacheTTL = 2592000; // si l’extension autonome est chargée
$wgParserCacheExpireTime = 2592000;
```

Créer les répertoires sous l’utilisateur PHP. Le répertoire d’extraits doit être
privé, hors accès HTTP, accessible en écriture à PHP et à la CLI. À défaut de
chemin explicite, un répertoire privé temporaire est créé automatiquement.
Sur plusieurs hôtes, partager le stockage et les verrous `flock` avec renommages
atomiques. Exemple : `install -d -m 0700 -o www-data -g www-data /var/cache/mediawiki/reading`.
Ne pas exposer les fichiers directement : l’API vérifie toujours les droits.

| Paramètre Wikidebates | Défaut | Rôle |
| --- | --- | --- |
| `WikidebatesReadingFragments` | `true` | Active les extraits partagés ; `false` conserve l’API avec rendu MediaWiki |
| `WikidebatesReadingCacheDirectory` | `false` | Répertoire privé temporaire automatique ou chemin existant |
| `WikidebatesReadingCacheTTL` | `2592000` | Conservation maximale en secondes, plafonnée à 30 jours |
| `WikidebatesReadingCacheEpoch` | `'2'` | Version du format d’extrait |
| `WikidebatesReadingPrewarm` | `true` | Autorise la commande de préparation et les jobs explicites |
| `WikidebatesReadingArgumentCategory` | `'Arguments'` | Catégorie parcourue par la commande |

Les expirations ne sont **jamais prolongées** au-delà de celles des sources.
Le fichier natif n’a pas d’expiration pour le contenu dynamique : son utilisation
exige donc aussi un enregistrement valide du parser cache anonyme. L’âge du
fichier et la durée du ParserOutput limitent la conservation ; MinervaFileCache
conserve maintenant aussi l’échéance du ParserOutput lors de l’écriture.
Une source ancienne conservée cinq minutes reste limitée à cinq minutes.
La configuration du parser cache ci-dessus supprime son plafond général plus
court, mais les réductions nécessaires aux contenus dynamiques, les sorties non
conservables et les nonce restent respectés. Trente jours est un maximum, jamais
une garantie de durée ni une instruction de conserver tous les contenus aussi longtemps.

## Contenu commun et sécurité

Les clés d’extraits distinguent la langue, l’origine, le protocole et le wiki,
mais plus l’habillage ni le mode mobile. Un extrait Vector sert donc aussi sur
téléphone, et un extrait Minerva sur ordinateur. La source native n’est utilisée
que pour l’origine canonique, la langue du contenu et un habillage par défaut
Vector. Les entrées Minerva doivent posséder une provenance compatible et passer
les contrôles de génération, identité et expiration de leur propre stockage.
Les anciennes entrées Minerva sans provenance restent utilisables par l’extension
autonome ; le lecteur attend leur remplacement pour les utiliser comme source.

L’adaptateur conserve la plage entre `Summary` et `Parent_debates`. Il retire les
enveloppes `mf-section-*`, leurs commandes de repli et les contrôles d’édition
d’habillage ; il conserve résumés, citations, références Cite, justifications,
objections, liens et attributs des interactions du lecteur. Les contenus ne
dépendent plus d’un masquage CSS des blocs repliables Minerva. Une transformation
mobile différée non réversible est refusée comme source, avec repli sur ApiParse.
Les transformations de section définies par le contenu lui-même ne sont pas supprimées.

Les utilisateurs connectés gardent le rendu de leur contexte, sans fichiers
partagés. Cookies, session persistante, authentification HTTP, messages personnels,
paramètres de rendu inconnus, requêtes Range/AJAX et demandes sans cache empêchent
également la réutilisation. Les droits et les révisions supprimées sont contrôlés
avant lecture, y compris à chaque étape d’une redirection. Les veto de cache des
extensions restent vérifiés pour les sources ; seul le veto MobileFrontend connu
contre le cache natif mobile est ignoré dans cet adaptateur MediaWiki 1.43.

## Invalidation et préparation quotidienne

Éditions, purges, dépendances, `page_touched`, révisions et `CacheEpoch` invalident
les extraits. Une modification du rendu commun doit avancer `CacheEpoch` pour
invalider aussi les fichiers complets, et l’époque Minerva si son rendu change.
L’époque des extraits seule invalide leurs fichiers, sans purger leurs sources.
Les verrous et générations empêchent une publication commencée avant invalidation.

Aucune édition ne programme désormais un rendu d’extrait. Les demandes réelles
remplissent les absences ; une page complète déjà rendue peut préparer l’extrait
dans le même passage, après les contrôles de réponse publique, sans second rendu.
Les anciens jobs encore présents revérifient la validité avant tout travail et
ne préparent plus deux variantes d’habillage.

La méthode recommandée pour les préparations complètes et les tâches
quotidiennes est le lanceur `maintenance/runReadingPreparation.sh`. Il
exécute chaque wiki avec un **verrou `flock` distinct**, refuse les appels
sous `root`, contrôle un **délai souple de 6 900 secondes** à la fin d'une
page et un **délai dur de 7 200 secondes** (avec arrêt forcé après 10 secondes
supplémentaires). Il conserve un **curseur privé, atomique, propre à chaque
wiki**, après chaque page traitée. Une interruption ne détruit pas les
fragments publiés : le prochain lancement continue après le dernier ID
enregistré, sans refaire leurs rendus. Une fois la fin de catégorie atteinte,
le fichier de reprise est effacé pour qu'un nouveau cycle revérifie toutes
les anciennes pages (éditions et expirations comprises).

Exemples depuis une session du compte MediaWiki CLI, après installation de
la version et création d'un répertoire de journaux :

```sh
mkdir -p "$HOME/wikidebates-reading-logs"

# Si aucune reprise n'existe, démarrer après un ID déjà traité :
bash extensions/Wikidebates/maintenance/runReadingPreparation.sh fr 123

# Les prochaines exécutions doivent omettre l'ID explicite :
bash extensions/Wikidebates/maintenance/runReadingPreparation.sh fr
bash extensions/Wikidebates/maintenance/runReadingPreparation.sh en
```

Les curseurs sont stockés sous
`$HOME/wikidebates-reading-logs/reading-{fr,en}.resume.json` ; les verrous
sont stockés dans le même répertoire privé. Ne pas les supprimer pour
reprendre un traitement. Les valeurs sont **des IDs de page**, pas des
nombres d'arguments. Le premier appel avec un ID explicite est refusé
si une reprise existe déjà, pour éviter un retour en arrière accidentel.
Si un travail expire pendant une page très lente, le délai dur le termine
sans rapport JSON final ; le curseur précédent reste utilisable.
Une préparation lancée directement sans ce lanceur n'est pas soumise
aux mêmes protections.

Planifier le lanceur quotidiennement, sous le même utilisateur CLI qui
possède les fichiers, avec un décalage entre les wikis. Exemple pour une
**crontab personnelle** (pas de champ utilisateur), sur un serveur ayant
MediaWiki dans `/srv/mediawiki` ; adapter les chemins, l'utilisateur et
le fuseau horaire :

```cron
5 0 * * * /bin/bash /srv/mediawiki/extensions/Wikidebates/maintenance/runReadingPreparation.sh fr >> "$HOME/wikidebates-reading-logs/reading-fr.log" 2>&1
35 0 * * * /bin/bash /srv/mediawiki/extensions/Wikidebates/maintenance/runReadingPreparation.sh en >> "$HOME/wikidebates-reading-logs/reading-en.log" 2>&1
```

Ne pas réactiver les tâches tant qu'un test manuel limité n'a pas réussi ;
remplacer les anciennes lignes cron plutôt que créer des doublons.
Le lanceur n'active aucune planification de lui-même.
La préparation **n'est pas une photographie figée de minuit** : une édition
invalide les anciens extraits dans la journée. Un cycle peut s'étendre
sur plusieurs exécutions sans bloquer les lecteurs.

`--json` affiche un rapport final avec le wiki, le nombre de pages examinées,
le dernier identifiant de page et la durée, ainsi que les statuts
`already-valid` (déjà prêt), `created` (réellement publié),
`not-cacheable` (rendu non conservable), `not-stored` (écriture non
confirmée), `busy` (autre préparation en cours), `skipped` (page sautée)
et `failed` (échec). Les sources `fragment-cache`, `vector-file`,
`minerva-file` et `parser` sont également comptabilisées. L'absence
d'erreur PHP ne signifie donc plus à elle seule que tous les fragments ont
été créés. Un résultat `busy` ou `not-stored` reste disponible pour
une nouvelle tentative ou une demande web ultérieure.

Adapter chemins et utilisateur ; omettre l’utilisateur dans une crontab personnelle.
La commande parcourt la catégorie des arguments, sans récursion, par identifiants
croissants. Elle ignore les redirections et les extraits valides. Un seul processus
par wiki travaille séquentiellement ; les préparations web utilisent aussi le verrou
non bloquant de page.

**Progression :** même avec `--json`, un message est immédiatement écrit sur
**stderr** toutes les 100 pages (sans perturber le JSON unique de stdout) :

```text
100 (last_page_id=1234; resume=--after=1234)
200 (last_page_id=2456; resume=--after=2456)
300 (last_page_id=3789; resume=--after=3789)
```

Les nombres sont des exemples. Le curseur est un **identifiant de page**, pas
le nombre de pages traitées : les ID ne sont pas consécutifs. Après une
interruption, reprendre avec `--after=3789` pour éviter tout nouveau parcours
des premières pages. Le cache publié est conservé à chaque page : si aucun
curseur n'a été enregistré, relancer simplement depuis le début réutilise les
fragments encore valides sans nouveau rendu. La pause entre pages ne s'applique
désormais qu'aux pages nécessitant réellement du travail et ne ralentit pas
les passages qui ne trouvent que des fragments valides.

Options de la commande MediaWiki directe : `--limit=500`,
`--after=123`, `--batch-size=100` (1–1000), `--sleep-ms=100`,
`--progress-every=100` (0 pour masquer la progression), `--json`,
`--resume-file=/chemin/prive/wiki.json` et `--max-seconds=6900`
(0 désactive le délai souple). Avec un fichier de reprise existant,
omettre `--after` : le curseur sauvegardé fait autorité.
Le rapport JSON contient désormais `start_after`, `complete` et
`stop_reason` (`complete`, `limit` ou `time-limit`).
La sortie d'erreur des progrès est visible en direct avec
`--json | tee -a journal.log`, mais seuls les rapports finaux sont alors
enregistrés par `tee`; utiliser `2>&1 | tee -a journal.log` pour journaliser
les deux sorties. Le cron ci-dessus enregistre naturellement les deux.

Sans `--after`, chaque passage quotidien recontrôle toute la catégorie, y
compris les pages anciennes expirées. Les variantes linguistiques
supplémentaires se préparent à la demande.
`WikidebatesReadingPrewarm=false` désactive cette préparation explicite.

Planifier aussi le nettoyage :

```sh
php maintenance/run.php Wikidebates:pruneReadingCache
```

Les fichiers de verrouillage et de génération restent présents. Une indisponibilité
du stockage laisse le repli MediaWiki disponible ; journal : `WikidebatesReading`.

## Validation et mesures

`source` vaut `fragment-cache`, `vector-file`, `minerva-file` ou `parser` dans
la réponse API. Aucun diagnostic technique n’est ajouté à l’interface du lecteur.
Les [tests](../tests/readingFragments/README.md) forcent les deux sources réelles,
comparent leur contenu et contrôlent droits, sessions, invalidations et navigation.
Voir la [mesure locale comparative](reading-file-source-benchmark.md) pour les
latences, CPU, mémoire et limites. Le gain de 79 % de l’ancienne étude Minerva
ne s’applique pas à cette stratégie.

## Expérience d'admission des cookies externes (désactivée par défaut)

Le relevé public #620 (douze lectures), puis #623 (six lectures), constate
systématiquement des cookies et une réponse `parser`. L'inventaire isolé
du navigateur anonyme dans le dépôt privé a identifié une protection
Cloudflare et deux cookies de mesure d'audience. Ce dernier relevé du
stockage navigateur ne constitue pas encore une preuve de l'en-tête PHP
effectif ni de l'indépendance de tous les hooks du site.

Le paramètre expérimental `$wgWikidebatesReadingReviewedCookieNames` est une liste
vide par défaut. Seuls des noms exacts de ces familles externes, approuvés
individuellement, peuvent être configurés ; aucune étoile, aucun préfixe
générique ni apprentissage automatique. Toute occurrence inattendue,
ambiguë ou dupliquée, ainsi que tout nom utilisé par MediaWiki ou une
extension pour faire varier son cache, interdit la réutilisation.

Cette voie ne retire ni ne modifie les cookies, ne remplace ni ne contourne
Cloudflare, n'autorise aucun accès et n'active aucun cache HTTP partagé.
Elle ne lit qu'un extrait public préexistant, avec l'identité, les
permissions, la visibilité PRIMARY et les preuves du graphe habituelles.
Elle n'initialise aucun dossier, verrou ou génération et n'exécute jamais
une publication. En cas d'absence, de révocation ou de preuve invalide,
le rendu habituel dans le contexte et l'habillage d'origine reste utilisé.
La préparation, la capture et la publication conservent leur veto de
tout cookie ; les caches HTML complets restent inchangés.

Le paramètre entre dans l'empreinte de configuration revue du graphe.
Ne pas l'activer en production sur la seule foi de tests synthétiques :
il faut inventorier les en-têtes effectivement reçus, vérifier les
fournisseurs de session, les cookies de variation et les hooks de
configuration indépendamment, puis effectuer le déploiement revu
FR/EN et les canaries. Les tests loopback n'utilisent que des valeurs
fictives et ne démontrent pas le fonctionnement d'un proxy tiers.

## Certificats SQL renouvelés et cookie de chronologie (candidat #398)

Les nouvelles preuves de rendu version 2 séparent la date de validité de
l'observation SQL initiale de l'expiration du HTML. Le cache ne bénéficie
jamais d'une autorisation héritée : chaque lecture dépendante du graphe
revérifie le certificat SQL **actuel**, la même génération, le journal vide,
les identités, les permissions et la fraîcheur des nœuds. Une révocation
explicite avance la génération ; une ancienne preuve v1 n'est pas réadmise.
Les expirations propres au parseur et à la source HTML demeurent applicables,
y compris pour un fragment API certifié v2 avec TTL Lecture nul. Pas de
nouveau plafond de cinq minutes. Aucun cache HTTP partagé n'est ouvert.

Avec la liste externe opt-in existante, `cpPosIndex` peut être admis pour
la seule relecture d'un fragment existant si le wiki a exactement un
serveur SQL et si les load balancers observés ne comportent aucune réplique
streaming. Le format natif du cookie est contrôlé, les noms inconnus et
les collisions avec les cookies de variation restent exclus. Ce cookie
n'est pas ajouté à la liste externe et ne doit pas être effacé ou ignoré
par MediaWiki. Aucune publication n'est autorisée par cette exception.

Cette étape ne résout pas la rotation de génération lors des réparations
ou des renouvellements de projections : #398 suit séparément la preuve
nécessaire pour éviter des invalidations globales injustifiées. Ne pas
redémarrer de remplissage massif sur la seule base de ce changement.
