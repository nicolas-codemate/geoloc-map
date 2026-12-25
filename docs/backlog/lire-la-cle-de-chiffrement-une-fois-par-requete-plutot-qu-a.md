# Lire la clé de chiffrement une fois par requête plutôt qu'à chaque valeur chiffrée

- origin: #183
- category: technical_debt
- source: 08a-simplify
- fact: `GeolocEncryptionKeyLoader::load()` est appelé par `SodiumKms` pour chaque chiffrement et chaque déchiffrement ; sans `GEOLOC_ENCRYPTION_KEY`, chaque appel relit `encryption.key` (`GeolocEncryptionKeySource::find()` : `file_exists`, `file_get_contents`, décodage base64). Une installation configurée par la page `/admin/setup` a toujours sa clé dans ce fichier.
- consequence: chaque rafraîchissement de `MapLive` relit le fichier une fois par objet qui a des paramètres de requête (environ 5 à 10 µs par lecture), et l'export, l'import ou une sauvegarde une fois par objet de toutes les cartes ; le coût croît avec le nombre d'objets et de visiteurs.
- why_out_of_scope: garder la clé le temps d'une requête (remise à zéro par `kernel.reset`) contredit la règle du CLAUDE.md « read at each call, never cached » ; changer cette règle revient à l'utilisateur.
