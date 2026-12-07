# Lire une carte stockée au format pivot en un seul endroit

- origin: #29
- category: technical_debt
- source: 08a-simplify
- fact: la boucle « carte stockée, `GeolocatedObjectDefinitionLoader::loadGeolocatedObjectsOfMap()`, puis `MapDefinitionConverter::toPivot()` avec les objets lisibles » existe trois fois : `DatabaseMapConfigurationSource::toPivotWithReadableGeolocatedObjects()`, `MapConfigurationExporter::exportAsJson()` et `MapConfigurationImporter::readStoredMapsByName()`.
- consequence: un changement de lecture des cartes stockées (ordre, filtre, objets indéchiffrables) doit être fait trois fois, sinon l'aperçu et l'export divergent de ce que la carte publique affiche.
- why_out_of_scope: le rapprochement touche `DatabaseMapConfigurationSource`, que ce ticket ne modifie pas.
