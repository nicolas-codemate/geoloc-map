# Clé de l'état des sources : un identifiant de source plutôt que les noms

- origin: #98
- category: technical_debt
- source: 08a-simplify
- fact: `GeolocationSourceStatusStore::buildCacheKey()` utilise le nom de la carte et le nom de l'objet ; il faut donc effacer l'état à la main sur chaque chemin d'écriture (`AdministrationGeolocatedObjectEditController`, `AdministrationGeolocatedObjectDeleteController`, `AdministrationMapEditController`, `AdministrationMapDeleteController`, `MapConfigurationImporter`), et le marqueur `StoredGeolocationSourceStatus::clearedAt` plus le paramètre `definitionReadAt` de `MapLive` protègent contre un rafraîchissement en cours.
- consequence: un futur chemin d'écriture (dupliquer une carte, nouveau champ JSON) qui oublie `forget()` montrera l'état d'une source remplacée ; un enregistrement sans changement de source efface aussi l'état.
- why_out_of_scope: la solution de fond (un jeton de révision non secret stocké sur `GeolocatedObjectDefinition`, utilisé comme clé par la page publique et l'administration) demande une migration et une refonte du stockage d'état.
