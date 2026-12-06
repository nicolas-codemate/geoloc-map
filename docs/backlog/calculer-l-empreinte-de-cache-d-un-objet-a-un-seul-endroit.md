# Calculer l'empreinte de cache d'un objet à un seul endroit

- origin: #18
- category: technical_debt
- source: 08a-simplify
- fact: `MapLive::generateCacheKey()` choisit elle-même les champs de l'objet qui entrent dans la clé (URL, paramètres, chemins, sandbox), ce qui a obligé à exposer `latitudeJsonPath` et `longitudeJsonPath` dans `GeolocatableObjectInterface`.
- consequence: un champ ajouté plus tard à la définition d'un objet partagera silencieusement l'entrée de cache tant que cette liste n'est pas mise à jour ; une empreinte calculée par `MapConfigBuilder` à partir de l'entrée de configuration brute éviterait l'oubli.
- why_out_of_scope: restructuration du modèle au-delà de la correction demandée.
