# Audit éditorial des rubriques et mots-clés

La commande `AuditEditorialClassification.php` est une lecture seule des
révisions publiques actuelles des pages de l'espace principal sur FR et EN.
Elle ne dépend pas du cache HTML, des catégories de maintenance ni du graphe
SQL. Elle ne modifie aucun texte, compte, droit, cache ou index.

Depuis l'installation MediaWiki, avec la sélection de wiki habituelle :

    php maintenance/run.php extensions/Wikidebates/maintenance/AuditEditorialClassification.php --wiki=frwikidebates --limit=50
    php maintenance/run.php extensions/Wikidebates/maintenance/AuditEditorialClassification.php --wiki=enwikidebates --limit=50

Reprendre avec `--after=NEXT_AFTER --through=THROUGH`, en gardant la valeur
`through` retournée par la première réponse. Chaque page de résultats indique
le nombre de pages effectivement parcourues, les révisions changées ou non
publiques, les pages sans modèle canonique et les cas à relire.
`scan_end` signifie fin du parcours borné, pas instantané transactionnel ;
réexaminer les modifications concurrentes et relancer un parcours frais
après correction. Ne pas interpréter une page de résultats vide comme une
preuve que le wiki entier est complet.

Les champs signalent séparément `absent`, `empty`, `placeholder`,
`present` ou `review`. Les valeurs dynamiques, les doublons de paramètres,
les rubriques inconnues et les structures ambiguës ne sont pas assimilés
à des absences certaines. Le vocabulaire des rubriques vient du registre
FR/EN déjà utilisé par le portail. La pertinence sémantique des mots-clés
reste une décision éditoriale ; l'audit ne propose ni ne fabrique de valeurs.

## Raccordement au connecteur

Le code source du service MCP et de son collecteur n'est pas dans Core.
La commande constitue la primitive côté MediaWiki, non un nouvel accès au
serveur. Le propriétaire du service peut ajouter une tâche explicitement
autorisée en lecture seule `classification_audit` avec wiki FR/EN, curseur
et borne supérieure numériques, limite maximale 200 et résultat paginé.
Le collecteur doit conserver ses bornes de temps et de taille, refuser les
arguments hors contrat, exécuter uniquement cette commande connue et ne
pas exposer une interface shell ou SQL générique.

Une future lecture `page_read` doit utiliser l'API MediaWiki avec le titre
exact, la révision actuelle et les droits de lecture du compte autorisé.
La publication est une capacité distincte : utiliser une identité
MediaWiki explicitement autorisée, la révision de base, un contrôle du
delta des seuls champs demandés, un commentaire individualisé et la
balise `chatgpt`, puis relire la révision enregistrée. Un conflit de
révision doit être reporté sans écrasement. Aucun nouveau droit de
publication n'est accordé par cet audit ; aucun code ne doit emprunter le
compte du collecteur de diagnostics pour modifier les pages.

## Tests

Le test de la classification littérale est inclus dans `php tests/run.php`.
