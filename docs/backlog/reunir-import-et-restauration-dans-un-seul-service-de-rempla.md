# Réunir import et restauration dans un seul service de remplacement protégé

- origin: #99
- category: technical_debt
- source: 08a-simplify
- fact: `AdministrationConfigurationImportConfirmController` enchaîne contrôle d'empreinte, sauvegarde « Avant import » et `replaceConfiguration()`, la même séquence que `ConfigurationBackupRestorer::restore()`, avec une règle différente pour les objets illisibles (l'import continue, la restauration refuse).
- consequence: un changement d'ordre ou de règle dans ce remplacement doit être fait deux fois, et les deux copies divergent déjà.
- why_out_of_scope: refonte du service de restauration et de la confirmation d'import, au-delà des constats UX du ticket.
