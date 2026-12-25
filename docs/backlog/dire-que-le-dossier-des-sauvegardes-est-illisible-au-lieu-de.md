# Dire que le dossier des sauvegardes est illisible au lieu de « Aucune sauvegarde pour l'instant »

- origin: #199
- category: bug
- source: 08-bug-hunt
- fact: `ConfigurationBackupStore::list()` et `find()` (`src/Service/ConfigurationBackupStore.php`) rendent une liste vide et `null` quand le processus n'a pas les droits sur `backups/`. Vérifié sous l'utilisateur 33 : avec le dossier en 0600 ou 0000, la page « Sauvegardes » affiche « Aucune sauvegarde pour l'instant. », l'aperçu, le téléchargement et la restauration répondent 404, et `app:backup:restore` dit « does not exist » alors que les fichiers sont là. En 0300, seule la liste est vide.
- consequence: un administrateur dont le dossier a perdu ses droits croit ses sauvegardes supprimées, sans aucun message ni log sur la vraie cause.
- why_out_of_scope: même comportement sur `main`, et le ticket 199 ne vise que la lecture du fichier d'une sauvegarde. Les conteneurs documentés tournent en `root`, que ces droits ne bloquent pas : il faut un autre utilisateur.
