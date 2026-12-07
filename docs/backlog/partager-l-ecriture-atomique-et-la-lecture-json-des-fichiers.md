# Partager l'écriture atomique et la lecture JSON des fichiers d'état de GEOLOC_DATA_DIR

- origin: #32
- category: technical_debt
- source: 08a-simplify
- fact: `BackupDestinationStatusStore` reprend presque ligne à ligne `ScheduledConfigurationBackupRunStore` : fichier temporaire puis `rename()` avec nettoyage, lecture gardée (`readFile`, `json_decode`, `is_array`), `STORED_DATE_FORMAT` et contrôle de date par aller-retour ; `ConfigurationBackupStore::write()` porte une troisième copie du fichier temporaire puis `rename()`.
- consequence: une correction de l'écriture atomique ou du contrôle de date doit être faite à trois endroits, et un quatrième magasin en ferait une quatrième copie.
- why_out_of_scope: l'extraction modifie `ScheduledConfigurationBackupRunStore` et `ConfigurationBackupStore::write()`, livrés par #30 et #31.
