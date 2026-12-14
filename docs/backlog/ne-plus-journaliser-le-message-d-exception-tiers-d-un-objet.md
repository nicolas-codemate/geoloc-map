# Ne plus journaliser le message d'exception tiers d'un objet indéchiffrable

- origin: #85
- category: bug
- source: 04-create-plan, vérifié en 08b
- fact: `src/Service/GeolocatedObjectDefinitionLoader.php:37` range `$exception->getMessage()` d'une `KeyManagementExceptionInterface` ou d'une `ValueNotConvertible` (Doctrine) dans `UnreadableGeolocatedObject::failureReason` ; `src/Service/DatabaseMapConfigurationSource.php:59-65` l'écrit dans un journal `error` et `src/Command/VerifyEncryptedDataCommand.php:95` l'affiche.
- consequence: un message d'exception tiers atteint les journaux et la sortie de commande, ce que la contrainte de CLAUDE.md (« No ... third-party exception message in a log, message or view ») interdit.
- why_out_of_scope: le comportement existe sur `main`, et le ticket 85 ne touche pas au chargement des objets chiffrés.
