# Partager l'échappement des listes affichées par les commandes console

- origin: #169
- category: technical_debt
- source: 08a-simplify
- fact: `ImportMapConfigurationCommand::escapeLines()` et `RestoreConfigurationBackupCommand::escapeLines()` sont identiques (`array_map(OutputFormatter::escape(...), $lines)`), et `CreateConfigurationBackupCommand`, `ExportMapConfigurationCommand` et `VerifyEncryptedDataCommand` répètent le même `array_map` avant `$io->listing()`.
- consequence: `SymfonyStyle::listing()` et `text()` n'échappent pas leur texte, contrairement à `success()`, `error()` et `warning()` ; chaque nouvelle commande qui liste un nom ou un chemin doit penser à échapper, et un oubli ramène le défaut de #169 sans qu'aucun outil le signale.
- why_out_of_scope: toucher cinq commandes que ce ticket ne modifie pas.
