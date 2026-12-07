# Lire une seule fois par worker chaque carte du mode json et ses avertissements

- origin: #59
- category: technical_debt
- source: 08a-simplify
- fact: `MapConfigBuilder::buildMapConfig()` appelle `PivotMapConfigurationValidator::readMapTolerantly()` à chaque requête publique et à chaque `refreshMap`, soit une soixantaine d'appels au validateur Symfony (environ 1,5 à 2 ms mesurés pour 10 objets et 6 règles), puis `logWarnings()` réécrit les mêmes avertissements à chaque fois, alors que la source `json` est figée jusqu'au redémarrage.
- consequence: une seule clé fautive dans `GEOLOC_OBJECTS` produit une ligne de journal par visiteur et par intervalle de rafraîchissement (50 visiteurs à 10 s : environ 430 000 lignes par jour).
- why_out_of_scope: mettre en cache la lecture par carte et par worker change le cycle de vie du builder et la façon dont les tests observent les avertissements.
