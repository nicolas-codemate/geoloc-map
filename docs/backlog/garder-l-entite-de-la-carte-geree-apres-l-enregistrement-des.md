# Garder l'entité de la carte gérée après l'enregistrement des plages horaires

- origin: #79
- category: bug
- source: 08-bug-hunt
- fact: `MapTimeRulesReplacer::replaceTimeRulesIfUnchanged()` appelle encore `$this->entityManager->clear()` (src/Service/MapTimeRulesReplacer.php:54) ; reproduit : après un enregistrement des plages horaires, `$entityManager->contains($mapDefinition)` vaut `false` pour la carte chargée par `AdministrationMapTimeRulesController`.
- consequence: aucun effet visible aujourd'hui (le contrôleur ne lit que `getName()` avant de rediriger), mais un futur `flush()` ou chargement paresseux sur cette carte échouerait sans bruit, exactement le risque que #79 a retiré de l'export.
- why_out_of_scope: le point 4 de #79 ne vise que le `clear()` de `MapConfigurationExporter::exportAsJson()` ; celui de `MapTimeRulesReplacer` existait avant et sert à relire les plages après un `DELETE` DQL.
