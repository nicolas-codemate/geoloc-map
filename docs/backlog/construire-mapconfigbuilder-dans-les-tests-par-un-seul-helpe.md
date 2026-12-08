# Construire MapConfigBuilder dans les tests par un seul helper de tests/Support

- origin: #83
- category: technical_debt
- source: 08a-simplify
- fact: `MapConfigBuilder` est construit à la main dans une dizaine d'endroits des tests (`tests/Unit/Service/MapConfigBuilderTest.php` lignes 54, 81, 109, 137, 218, 239, 258, 403, `DatabaseMapConfigurationSourceTest`, `GeolocatedObjectFormEquivalenceTest`, `TimeRuleFormEquivalenceTest`, `MapLiveComponentTest`, `MapLiveBuildingTrait`), chacun répétant `new PivotMapConfigurationValidator(Validation::createValidator()), new Clock()`.
- consequence: #83 a dû toucher chacun de ces endroits pour ajouter l'horloge ; le prochain changement du constructeur devra encore les modifier tous.
- why_out_of_scope: ces constructions existaient avant #83, et le ticket ne demandait de regrouper que cinq aides nommées.
