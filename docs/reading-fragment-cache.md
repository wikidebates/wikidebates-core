# Extraits préparés pour le mode lecture

L’API `action=wikidebatesreading` reste le point d’accès du lecteur, de ses
préchargements et de ses aperçus. Le cache d’extraits est distinct du cache
HTML complet et du ParserCache. Depuis Core #439, la nouvelle voie commune
est disponible sur approbation explicite, y compris pour les lecteurs
connectés. La fusion ou l’installation du code ne vaut pas activation.

## Voie commune Lecture : ordre des sources et limites (#398, #439)

`$wgWikidebatesReadingSharedFragments` vaut `false` par défaut. La voie
interactive commune exige notamment le cache Lecture actif, la revue du
rendu natif, son contrat configuré, la langue du contenu, l’origine canonique,
un GET compatible et un titre principal accessible publiquement. Elle
cherche dans cet ordre, sans nouveau parsing entre les niveaux :

1. Fragment Lecture déjà admis.
2. Fichier HTML Vector canonique admis.
3. Fichier HTML Minerva canonique admis (profil mobile mutualisé s’il est
   actif).
4. ParserOutput public canonique existant, actuellement admis par le
   ParserCache. Ce niveau n'appelle ni le parseur ni ApiParse sur un miss.
5. Rendu MediaWiki normal si toutes les sources utilisables manquent.

Les contrôles de concurrence, de preuve et de visibilité peuvent imposer un
repli plus tôt. Le ParserCache est consulté avec les options anonymes
canoniques et les transformations publiques revues ; un hook ou une
provenance non compatible entraîne un refus, non une nouvelle preuve
inventée. Une source HTML doit satisfaire ses propres contrôles. Un fragment
dérivé conserve la provenance page-view, distincte de celle d'ApiParse.
Le réemploi des HTML durables V3 et l'échéance indépendante des nouvelles
publications dépendent d'une approbation séparée.

Un lecteur connecté conserve sa session et ses droits. Sa requête peut
utiliser ou extraire des octets publics déjà admis ; son rendu personnalisé
n'est jamais publié dans le fichier commun. Les réponses de l'API restent
privées et, lorsque la revue du graphe est active, sans durée de cache HTTP.
Le partage de fragments ne partage ni les pages complètes connectées,
ni les menus, ni les notifications, ni les tokens.

En cas d'absence des quatre niveaux, le navigateur connecté compatible
peut négocier `publicfill=1`. Le serveur ne renvoie
`public-render-required` qu'après les contrôles d'autorité publique et
d'identité ; il libère le verrou de remplissage avant la deuxième requête.
Le navigateur effectue au plus une requête Lecture publique de même origine,
sans credentials et sans redirection. Si celle-ci est refusée, incohérente,
en erreur, ou dépasse dix secondes (corps compris), il revient une fois
au chemin privé ordinaire. L'annulation côté navigateur ne garantit pas
l'arrêt d'un travail déjà engagé par le serveur. Il n'y a pas de boucle
HTTP côté serveur ni de demande de construction d'une page HTML complète
pour ce remplissage. Le préchauffage de fond ne bénéficie pas de ce
repli interactif : il diffère le fragment s'il manque une source admissible.

Cette fonctionnalité ne modifie pas à elle seule l'autorisation de
conservation durable générale, les époques de sécurité ni le périmètre des
profils. Les tests de laboratoire Core/Farm et de navigateur sont distincts
de la recette HTTP réelle et de l'observation FPM/CLI de production.
Avant activation, suivre les conditions de la
[conservation durable](durable-anonymous-file-replay.md) et la feuille de
route [#398](https://github.com/wikidebates/wikidebates-core/issues/398).
Ne pas purger les caches, tourner CacheEpoch, relancer un remplissage
massif ni élargir le rejeu V3 pour installer cette seule fonctionnalité.

## Installation et configuration

Mettre à jour Wikidebates ; aucun `update.php` n’est nécessaire. Le cache d’extraits
est actif par défaut et ne nécessite pas MinervaFileCache. Pour bénéficier de la
source HTML mobile, installer aussi [MinervaFileCache](../extensions/MinervaFileCache/README.md).
Exemple historique d'installation initiale avec Vector par défaut (ne pas
appliquer à une ferme existante pour activer #439 ; les TTL et chemins en
place restent inchangés) :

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
| `WikidebatesReadingFragments` | `true` | Active le cache d’extraits ; `false` conserve l’API avec rendu MediaWiki |
| `WikidebatesReadingSharedFragments` | `false` | Voie interactive commune, y compris pour les lecteurs connectés ; opt-in distinct |
| `WikidebatesReadingCacheDirectory` | `false` | Répertoire privé temporaire automatique ou chemin existant |
| `WikidebatesReadingCacheTTL` | `0` | TTL fichier en secondes ; zéro n'impose pas de limite propre au store, sans supprimer les échéances de provenance et les contrôles de sécurité |
| `WikidebatesReadingCacheEpoch` | `'2'` | Version du format d’extrait |
| `WikidebatesReadingPrewarm` | `true` | Autorise la commande de préparation et les jobs explicites |
| `WikidebatesReadingArgumentCategory` | `null` | Catégorie de préparation ; à défaut, message `wikidebates-reading-argument-category` de la langue du contenu |

### Échéances et provenance

Pour les publications strictes certifiées, l'échéance de la preuve source
borne toujours le fichier. Un HTML durable V3 admis peut fournir un nouveau
fragment durable, au plus jusqu'à l'échéance du fichier HTML d'origine (et
sous réserve du TTL Lecture). Le fragment garde les témoins historiques de
cette publication ; aucune réécriture, prolongation ou nouvelle signature
du fichier HTML source n'est effectuée.

Un ParserOutput canonique actuellement admissible est une preuve fraîche
de publication, pas nécessairement la durée du futur fragment. Si la
politique V3 globale et l'échéance indépendante sont explicitement
autorisées pour la même époque de sécurité, un **nouveau** fragment scellé
peut utiliser le TTL fichier configuré, même si ce TTL dépasse la durée
restante du ParserCache. En l'absence de sceau valide ou d'approbation,
la borne de la source reste applicable. Un ancien fichier n'acquiert
pas rétroactivement une durée plus longue.

La durée de 30 jours dans l'exemple ci-dessus est un choix de configuration,
pas le plafond général du code. Un TTL fichier nul ne supprime ni les
échéances de provenance applicables ni l'invalidation de la révision
propre, la révocation de sécurité et les contrôles de droits.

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

Sans l'opt-in de la voie commune, les lecteurs connectés gardent leur
rendu ordinaire. L'exception de relecture pour certains cookies externes
reste séparément revue. Avec l'opt-in, seules les sources publiques décrites
plus haut peuvent servir aux lecteurs connectés : les droits propres à la
requête et la visibilité anonyme sur PRIMARY sont contrôlés, y compris
les révisions supprimées et les redirections. Authentification HTTP,
Range, paramètres incompatibles ou demande explicite sans cache interdisent
la voie interactive commune. Une requête AJAX de même origine n'est pas
en elle-même une preuve de personnalisation. Ne pas relâcher les veto de
source ou les contrôles de session pour obtenir un HIT.

## Invalidation et préparation quotidienne

Une nouvelle révision propre doit invalider le fichier concerné. Dans le
chemin strict historique, une évolution des dépendances, du `page_touched`
ou du contrat de rendu peut aussi empêcher son admission. Les politiques
V3 séparément approuvées permettent de conserver les fichiers originaux
lors de changements ordinaires sans transformer cette conservation en
autorisation de réutiliser un ParserOutput périmé. Les suppressions,
déplacements, restrictions de visibilité, révocations et contrôles
d'intégrité restent applicables. Les verrous et générations empêchent
une publication commencée avant une invalidation incompatible.
Ne pas avancer les époques ni purger les fichiers complets lors d'une
mise à jour ordinaire pour laquelle la politique durable est prévue.

Les procédures de lanceur, curseur et cron ci-dessous sont des références
de préparation historique. Elles ne constituent pas une autorisation de
redémarrer des tâches de remplissage : pour la préparation coordonnée
actuelle, suivre [les opérations de maintenance](cache-maintenance-operations.md)
et #398.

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

`source` vaut notamment `fragment-cache`, `vector-file`, `minerva-file`,
`parser-cache` ou `parser` dans la réponse API. Le signal de négociation
`public-render-required` n'est pas une réponse HTML finale. Aucun diagnostic technique n’est ajouté à l’interface du lecteur.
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
Avec ce seul opt-in historique, elle lit un extrait public préexistant,
sans initialiser de stockage ni publier. Depuis #439, si la voie commune
est aussi explicitement activée, une demande interactive dont les cookies
ont été admis peut en outre dériver un fragment depuis une source publique
indépendamment certifiée (HTML ou ParserCache). Aucune capture de son
rendu personnalisé n'est autorisée. En cas de refus, le chemin ordinaire
reste disponible. La publication HTML complète reste inchangée.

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
par MediaWiki. Cette exception seule ne permet aucune publication ; la dérivation publique
de #439 requiert en plus l'opt-in commun et ses contrôles.

Cette étape ne résout pas la rotation de génération lors des réparations
ou des renouvellements de projections : #398 suit séparément la preuve
nécessaire pour éviter des invalidations globales injustifiées. Ne pas
redémarrer de remplissage massif sur la seule base de ce changement.
