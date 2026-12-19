# Reconnaître une erreur de configuration par une interface commune dans `prepare-source`

- origin: #87
- category: technical_debt
- source: 08a-simplify
- fact: `src/Command/PrepareConfigurationStorageModeCommand.php` attrape cinq classes `Invalid*Exception` nommées une à une, plus la `RuntimeException` du conteneur qui signale un `GEOLOC_DATA_DIR` vide.
- consequence: une nouvelle vérification de variable d'environnement oubliée dans cette liste arrête bien le démarrage, mais avec une trace brute au lieu du message d'une ligne ; la `RuntimeException` attrape aussi des pannes sans rapport avec la configuration.
- why_out_of_scope: demande une interface implémentée par toutes les exceptions de configuration et une exception propre à `GeolocDataDirectory`.
