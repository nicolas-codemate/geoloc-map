# Les autres messages « Check GEOLOC_ENCRYPTION_KEY » ne nomment pas le fichier de clé

- origin: #182
- category: product
- source: 06-implement phase 1
- fact: seul `app:encryption:verify` nomme la source de la clé en usage ; `ExportMapConfigurationCommand` (« Check GEOLOC_ENCRYPTION_KEY. »), `CreateConfigurationBackupCommand`, `RestoreConfigurationBackupCommand`, `DatabaseMapConfigurationSource` (log), `UnreadableConfigurationExportException`, `UnreadableConfigurationBackupException`, `AdministrationBackupRestoreFromFileController` et le corps de l'e-mail de `BackupEmailSender` renvoient toujours vers `GEOLOC_ENCRYPTION_KEY`.
- consequence: un opérateur dont la clé vient de `<GEOLOC_DATA_DIR>/encryption.key` (variable vide) est envoyé vérifier une variable qu'il n'utilise pas quand un objet ou une sauvegarde ne se déchiffre pas.
- why_out_of_scope: le plan de #182 garde ces messages tels quels et ne fait nommer la source qu'à `app:encryption:verify`.
