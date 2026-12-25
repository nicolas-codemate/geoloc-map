# Partager les dernières aides recopiées entre les tests de l'administration

- origin: #205
- category: technical_debt
- source: 08a-simplify
- fact: l'envoi du formulaire d'import est écrit dans `AdministrationConfigurationImportTest`, `ConfigurationReplacementSourceStatusTest`, `AdministrationConfigurationBackupAfterSaveTest` et `AdministrationBackupRestoreTest` ; le bloc qui attache un `TestHandler` au journal `monolog.logger.request` est dans cinq classes de `tests/Functional` ; `createExporter()`, `assertDatabaseFilesHoldTheMapNameButNoSecret()`, `writeBackupOfTheCurrentConfiguration()` et `readSessionFileContents()` ont chacun deux copies.
- consequence: renommer le bouton ou le champ du formulaire d'import demande quatre corrections.
- why_out_of_scope: ces copies ne font pas partie des aides nommées par le ticket, et les partager toucherait encore une dizaine de classes d'un diff qui en modifie déjà plus de cent vingt.
