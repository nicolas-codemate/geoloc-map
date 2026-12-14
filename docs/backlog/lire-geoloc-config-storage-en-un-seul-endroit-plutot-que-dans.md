# Lire GEOLOC_CONFIG_STORAGE en un seul endroit plutôt que dans chaque service

- origin: #91
- category: technical_debt
- source: 08a-simplify
- fact: onze classes de `src/` (huit commandes, `ConfigurationBackupScheduleProvider`, `AdministrationAvailability`, `ConfiguredMapConfigurationSource`) déclarent chacune `#[Autowire(env: 'GEOLOC_CONFIG_STORAGE')]` sur une chaîne brute, puis appellent elles-mêmes `ConfigurationStorageMode::fromEnvironmentValue()`.
- consequence: le renommage de #91 a dû toucher chacune de ces classes, et chaque nouvelle commande dépendante du mode doit recopier l'attribut et la conversion ; une faute de frappe dans le nom n'échoue que pour la classe concernée, à l'exécution.
- why_out_of_scope: structure antérieure à ce ticket, qui ne fait que renommer la variable ; injecter un `ConfigurationStorageMode` déjà résolu change le constructeur de onze services.
