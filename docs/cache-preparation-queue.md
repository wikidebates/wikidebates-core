# File persistante de préparation des caches anonymes — première étape

Cette fonctionnalité enregistre uniquement les **modifications directes** des pages
afin de préparer, plus tard, les fichiers HTML Vector, Minerva et Lecture sans
parcourir la totalité des pages chaque nuit.

## Activation (désactivée par défaut)

L'extension expose le paramètre suivant :

```php
$wgWikidebatesCachePreparationDirectory = false;
```

Laisser la valeur `false` jusqu'à validation du consommateur coordonné.
La queue ne déclenche actuellement **aucun préchauffage** ni aucune tâche cron.

Pour l'activer ultérieurement, créer un répertoire privé en dehors de l'espace
web, avec les droits `0700`, puis y définir un chemin absolu :

```php
$wgWikidebatesCachePreparationDirectory = '/chemin/prive/cache-preparation';
```

Chaque wiki est isolé sous un répertoire dérivé de son identifiant, et chaque
enregistrement ne contient qu'un identifiant de page, l'ID de sa révision et la
date de mise en attente. Aucune donnée HTML, URL, titre de page ni information
personnelle n'y est stockée.

## Contrôle sans intervention sur les caches

Depuis le répertoire racine de MediaWiki, la commande en lecture seule est :

```sh
php maintenance/run.php Wikidebates:inspectCachePreparationQueue --wiki=fr --limit=100 --json
php maintenance/run.php Wikidebates:inspectCachePreparationQueue --wiki=en --limit=100 --json
```

Selon l'installation, utiliser directement le script de maintenance de
l'extension si la commande nommée n'est pas enregistrée ; dans tous les cas,
aucune entrée n'est consommée par l'inspection.

Pour préparer le retrait des anciens journaux de purge sémantique, utiliser
le comptage exhaustif, sans limite d'échantillonnage :

```sh
php maintenance/run.php Wikidebates:inspectCachePreparationQueue --wiki=fr --summary --json
php maintenance/run.php Wikidebates:inspectCachePreparationQueue --wiki=en --summary --json
```

`legacy_ready` et `legacy_blocked` comptent les entrées de schéma 3 ;
`schema_1` et `schema_2` comptent les éditions directes. `disappeared`
compte les entrées acquittées entre leur énumération et leur lecture.
Le contrôle ne modifie aucun enregistrement ni cache, mais prend les verrous
de lecture habituels (leurs fichiers peuvent être créés). Il ne constitue pas
un instantané atomique : pour constater l'absence de journaux anciens avant
leur retrait définitif, répéter le contrôle sans ancien worker de purge actif.
Une entrée malformée provoque une erreur au lieu d'être comptée comme absente.
Les entrées de schéma 3 restent inspectables mais aucun worker de la file ne
les prépare ou ne les acquitte ; l'ancien mécanisme de récupération a été retiré.

Les événements `PageSaveComplete` ajoutent une entrée ou actualisent sa révision,
y compris lorsque l'ancienne version du même article était déjà en attente.
Les modifications d'autres pages, les recalculs SMW et les purges de dépendances
n'émettent pas directement de nouvel événement `PageSaveComplete` sur l'article
inchangé, donc ne doivent pas l'inscrire dans cette file.

## Préparation ciblée d'un fragment de lecture

Le script `Wikidebates:prepareReadingCache` peut maintenant inspecter exactement
une page de catégorie Arguments sans parcourir les autres :

```sh
php maintenance/run.php Wikidebates:prepareReadingCache --wiki=fr --page-id=1220 --json --sleep-ms=0
```

Cela exige les paramètres existants `WikidebatesReadingFragments` et
`WikidebatesReadingPrewarm` activés. Seules les pages de l'espace principal
directement membres de la catégorie d'arguments sont concernées ; les autres
identifiants produisent un rapport `inspected: 0` sans entraîner le
préchauffage d'une page voisine.

Le mode `--page-id` refuse les curseurs globaux `--after`,
`--resume-file` et une limite multipage. Le verrou de préparation
existant et les contrôles des fragments réutilisables sont conservés.

## Concurrence, reprise et futurs consommateurs

- Une entrée n'est retirée que si le consommateur confirme exactement la
	révision préparée. Une édition intervenue entre la lecture et la fin
	du traitement reste donc en attente.
- Les verrous `flock` sont propres aux pages et ne sont jamais supprimés pendant
	les opérations, afin d'éviter deux domaines de verrouillage concurrents.
- Les écritures utilisent un fichier privé temporaire suivi d'un renommage
	atomique ; un arrêt avant confirmation laisse l'entrée en attente.
- La liste des travaux peut être lue par lots bornés, sans charger toute la
	queue en mémoire. Aucun curseur global susceptible d'être perdu n'est requis
	pour les éléments non acquittés.
- L'espace est partitionné par wiki. Si plusieurs serveurs PHP écrivent
	dessus, il faut un système de fichiers partagé avec `flock` et renommage atomique.

**Limite actuelle :** aucun consommateur coordonnant Vector, Minerva et Lecture
n'est encore relié à la queue. Il faudra gérer les suppressions, déplacements,
changements de droits et exceptions de pages séparément. Aucune politique
d'invalidation sémantique n'est modifiée ici.

Le banc de test autonome couvre les reprises, la protection contre un
acquittement obsolète, la partition par wiki, la résistance à la corruption
et les permissions. Une intégration HTTP/MediaWiki 1.43 jetable vérifie
également que la modification d'un modèle n'inscrit pas automatiquement
l'argument dépendant.

## Pages supprimées ou restaurées

Le consommateur vérifie les révisions auprès de la base primaire. Une entrée
obsolète n'est retirée comme `discarded-deleted` que si la ligne `page` reste
absente lors d'une seconde lecture sous le verrou du journal, après comparaison
de la révision et de la génération. Une erreur SQL ne vaut jamais absence.
Une révision actuelle différente, y compris plus ancienne après restauration,
remplace la demande obsolète et sera préparée lors d'un passage ultérieur.
Le compteur quotidien `queue_discarded_deleted` est distinct des préparations
réussies (`queue_acknowledged`). Aucun fichier HTML ni historique de révisions
n'est supprimé par cette opération.

Les éditions sont inscrites après validation de la transaction primaire. Une
restauration directe (`PageUndeleteComplete`) réinscrit après commit la révision
courante avec une nouvelle génération, même si son identifiant est inchangé.
Ce traitement reste limité au journal opt-in ; les purges et dépendances SMW
ne sont pas réintroduites. Les modes d'inspection restent en lecture seule.
Aucun nouveau cron ni paramètre de configuration n'est nécessaire.

## Persistent retry cooldown for known Minerva refusals

The direct-edit request now keeps an optional `retryAt` and `retryReason` marker for exactly `BYPASS-parser-revision`, `BYPASS-parser-proof-missing` and `BYPASS-mobile-profile`. The delay is 900 seconds, survives CLI restarts, and never acknowledges or removes work. A new revision or restored generation clears it naturally. Duplicate reports do not extend an active marker; expired markers permit the original fully guarded preparation. Preview and queue summaries still include delayed requests; execution selects due records before applying the batch limit. Historical scans may advance past a cooling page only through the existing durable deferral path, without recording another attempt. The first historical failure can still receive one direct-queue retry before a marker is established. This is a scheduling correction, not a change to the HTML/Reading admission policy or to legacy seals.
