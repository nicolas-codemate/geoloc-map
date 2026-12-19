# Refuser le mode `json` en un seul endroit pour toutes les commandes de la base

- origin: #87
- category: technical_debt
- source: 08a-simplify
- fact: le bloc `resolve()` → `storesConfigurationInDatabase()` → erreur → `FAILURE` est recopié dans sept commandes (`ImportInitialMapConfigurationCommand`, `CreateConfigurationBackupCommand`, `ExportMapConfigurationCommand`, `ImportMapConfigurationCommand`, `ListConfigurationBackupsCommand`, `RestoreConfigurationBackupCommand`, `SendConfigurationBackupsToDestinationsCommand`).
- consequence: une nouvelle commande de la base qui oublie le bloc construit l'EntityManager en mode `json`, ce que CLAUDE.md interdit.
- why_out_of_scope: un marqueur sur les commandes et un écouteur `ConsoleEvents::COMMAND` dépassent la consolidation demandée.
