# Unifier la lecture stricte et la lecture tolérante du fichier GEOLOC_OBJECTS

- origin: #184
- category: technical_debt
- source: 08a-simplify
- fact: `PivotMapConfigurationValidator::validate()` / `PivotMapSectionValidator::validateMapInFile()` / `PivotNameRegistry` et `readFileTolerantly()` / `readMapInFileTolerantly()` / `PivotServedMapNameRegistry` refont chacun la vérification de la racine, les libellés de position et le dédoublonnage des noms, alors que `PivotReadingMode` sépare déjà les deux lectures au niveau d'une carte.
- consequence: une règle ajoutée à l'une des deux lectures du fichier sera oubliée dans l'autre.
- why_out_of_scope: refonte du validateur partagé par l'import strict, la restauration et le mode json, au-delà de ce que le ticket demande.
