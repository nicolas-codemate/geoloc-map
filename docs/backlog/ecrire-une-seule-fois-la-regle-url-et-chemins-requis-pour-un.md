# Écrire une seule fois la règle « url et chemins requis pour une source HTTP »

- origin: #29
- category: technical_debt
- source: 08a-simplify
- fact: `PivotMapConfigurationValidator::validateSource()` réécrit la règle de `GeolocatedObjectSettings::validateHttpSourceFields()` ; il a fallu sortir `NOT_A_STRING_MESSAGE` de `GeolocatedObjectUrlRequirements` et `CoordinateJsonPathRequirements` et ajouter `HTTP_SOURCE_STRING_KEYS`.
- consequence: si la règle du formulaire change, l'import ne suit pas, alors que le ticket exige un seul jeu de règles.
- why_out_of_scope: la contrainte de classe partagée (`GeolocatedObjectSourceRequirements`) impose de refondre le formulaire d'objet livré par #27.
