# Ne plus vider tout le gestionnaire d'entités à chaque export de la configuration

- origin: #72
- category: technical_debt
- source: 08a-simplify
- fact: `MapConfigurationExporter::exportAsJson()` appelle `EntityManagerInterface::clear()` avant chaque export, donc aussi après chaque enregistrement de l'administration (`RecordsConfigurationBackupAfterSaveTrait`) et deux fois par restauration ; les contrôleurs comme `AdministrationGeolocatedObjectEditController` et `AdministrationMapCreateController` lisent encore l'entité détachée après `recordConfigurationBackupAfterSave()`.
- consequence: aujourd'hui seuls des accesseurs sont appelés après l'export, mais un futur `flush()` ou un chargement paresseux sur ces entités détachées ne ferait rien ou échouerait sans bruit ; arrondir les coordonnées à l'écriture (comme SQLite les rend) ou relire avec `Query::HINT_REFRESH` dans le dépôt supprimerait cet effet de bord.
- why_out_of_scope: le plan a retenu `clear()` comme correction du défaut 3 ; changer de mécanisme touche l'entité ou le dépôt, au-delà des six défauts du ticket.
