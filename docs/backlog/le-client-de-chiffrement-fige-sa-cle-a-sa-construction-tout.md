# Le client de chiffrement fige sa clé à sa construction : tout consommateur doit éviter de le construire sans clé

- origin: #182
- category: technical_debt
- source: 08a-simplify
- fact: la clé passe par le DSN `sodium://?keys[geoloc_master]=%env(geoloc_encryption_key:GEOLOC_ENCRYPTION_KEY)%` (`config/packages/key_management.yaml`), lu une fois quand le client partagé est construit. Pour qu'une clé écrite plus tard soit prise sans redémarrage, `RunScheduledConfigurationBackupHandler` reçoit ses services par closures et `ConfiguredMapConfigurationSource` passe par `EmptyMapConfigurationSource` : la règle n'est portée que par des commentaires.
- consequence: un nouveau chemin (route publique, composant Live) qui construirait le client pendant l'état « à configurer » ignorerait la clé écrite par #183 jusqu'au redémarrage du worker, sans erreur visible.
- why_out_of_scope: la correction de fond (un client `service://` construit sur un `KeyLoaderInterface` qui lit `GeolocEncryptionKeySource::find()` à chaque appel) remplace le processeur de variable et touche la configuration du bundle expérimental ; elle relève de #183, qui écrit la clé à chaud.
