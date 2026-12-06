# Une entrée de configuration au type invalide provoque une erreur serveur à chaque rafraîchissement

- origin: #19
- category: bug
- source: 08-bug-hunt
- fact: `MapConfigBuilder::buildMapConfig()` passe les valeurs JSON sans contrôle de type aux constructeurs de `MapConfig`, `Coordinates` et `GeolocatableObject`. Reproduit : `refresh_interval: "5000"`, `default_latitude: "48.8575"` ou un objet `name: 42` lèvent un `TypeError` ; l'action live `POST /_components/MapLive/refreshMap` répond 500 à chaque rafraîchissement, et le rechargement de la page aussi.
- consequence: une faute de frappe dans `GEOLOC_OBJECTS` (nombre écrit entre guillemets) rend la carte inutilisable, sans message clair pour l'opérateur.
- why_out_of_scope: absence de validation antérieure au ticket ; le ticket ne traite que la carte supprimée ou renommée.
