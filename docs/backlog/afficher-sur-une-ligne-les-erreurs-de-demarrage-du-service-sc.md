# Afficher sur une ligne les erreurs de démarrage du service scheduler

- origin: #170
- category: bug
- source: 06-implement
- fact: `CheckConfigurationBackupScheduleCommand::__invoke()` affiche ses refus (`InvalidBackupScheduleException`, `ScheduledConfigurationBackupUnavailableException`) avec `$io->error()`, en bloc `[ERROR]` coupé à 80 colonnes et sur la sortie standard, alors que `docs/operations.md` (section « Scheduled backups », lignes 231, 237 et 243) les montre chacun sur une seule ligne. `frankenphp/docker-entrypoint.sh` lance cette commande au démarrage du service `scheduler`.
- consequence: un `grep` sur la phrase documentée, par exemple `GEOLOC_BACKUP_SCHEDULE is "61 * * * *": a cron expression is expected`, ne trouve rien dans `docker logs` du service `scheduler`, qui redémarre en boucle.
- why_out_of_scope: #170 vise les erreurs de `app:configuration:prepare-source` ; `check-schedule` est une autre commande, dont le message de succès passe aussi par la sortie standard.
