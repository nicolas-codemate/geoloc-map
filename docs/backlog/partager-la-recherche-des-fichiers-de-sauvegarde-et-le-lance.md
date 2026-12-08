# Partager la recherche des fichiers de sauvegarde et le lancement des migrations dans les tests

- origin: #71
- category: technical_debt
- source: 08a-simplify
- fact: `findBackupFileNames()` existe désormais en cinq copies privées (`AdministrationMapFormTest`, `AdministrationConfigurationBackupAfterSaveTest`, `AdministrationBackupListTest`, `AdministrationBackupEmailTest`, `AdministrationBackupDestinationSendTest`) ; le lancement de `doctrine:migrations:migrate <version>` existe en trois variantes (`TimeRulePositionMigrationTest::runMigrationsCommand()`, `QueryParametersEncryptionTest::runMigrationsTo()`, `TemporarySqliteDatabaseTrait::createDatabaseSchema()`), qui ne passent pas toutes `--all-or-nothing`.
- consequence: un changement du motif des fichiers de sauvegarde ou des options de migration doit être reporté dans chaque copie ; une copie oubliée fait tester une liste vide ou un autre chemin de migration.
- why_out_of_scope: regrouper ces aides touche quatre classes de test que ce ticket ne modifie pas.
