# Partager la fin d'un remplacement réussi entre l'import, l'import de GEOLOC_OBJECTS et la restauration

- origin: #184
- category: technical_debt
- source: 08a-simplify
- fact: `AdministrationGeolocObjectsImportConfirmController::redirectAfterSuccessfulImport()`, `AdministrationConfigurationImportConfirmController::redirectAfterSuccessfulImport()` et `RestoresConfigurationTrait::redirectAfterSuccessfulRestore()` répètent les messages d'avertissement, `addFlashesNamingThePreviousState()`, `warnWhenConfigurationBackupFailed()` et la redirection vers `admin_map_list`.
- consequence: un changement de la façon dont les avertissements ou les sauvegardes sont annoncés après un remplacement doit être fait trois fois.
- why_out_of_scope: deux des trois copies existaient avant ce ticket ; les réunir touche la restauration.
