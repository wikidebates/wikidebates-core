# Diagnostic des dernières contributions

Le bouton doit rester disponible si le parseur renvoie un élément
`class="error"` dans une réponse HTTP réussie. La tentative suivante
effectue une nouvelle requête, sans réutiliser de fragment récent.

Le lecteur SQL conserve exactement ses contrôles de visibilité,
budgets et certificats. Les refus journalisent seulement un code
de phase et un motif interne borné dans le groupe Wikidebates,
jamais le titre, le SQL, les commentaires ou les auteurs.

La commande `DiagnoseRecentDebateChanges.php` permet d'inspecter un
débat sans publier de certificat ni modifier de données. Elle peut
être exécutée depuis un fichier privé temporaire avec MW_INSTALL_PATH
pointant sur le MediaWiki déjà déployé. Elle distingue la présence
du code natif, la configuration, le contrôle du graphe, la file
des changements, la racine, le parcours et le résultat natif.
Sur un ancien Core, le motif précis d'une erreur après la preuve
de racine n'est pas forcément disponible. Le résultat CLI ne prouve
pas l'identité des travailleurs HTTP. Ne jamais fabriquer de
certificat ni forcer l'ouverture du lecteur pour contourner un refus.

Les cas MariaDB FR/EN exercent aussi le véritable ApiParse avec les
paramètres du bouton, avant et après publication du certificat,
pour une visite anonyme ou authentifiée et pour une liste vide.
