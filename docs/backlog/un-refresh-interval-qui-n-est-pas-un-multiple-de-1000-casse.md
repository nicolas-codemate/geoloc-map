# Un `refresh_interval` qui n'est pas un multiple de 1000 casse l'affichage de la carte

- origin: #19
- category: bug
- source: 08-bug-hunt
- fact: `$mapConfig->refreshInterval / 1000` donne un float (1.5 pour 1500) ; `CacheItem::expiresAfter()` lève `InvalidArgumentException: Expiration date must be an integer, a DateInterval or null, "float" given.` hors du `try` de `getObjectCoordinates()` (`src/Twig/Components/MapLive.php:232`).
- consequence: une carte configurée avec `refresh_interval: 1500` renvoie une erreur serveur au premier affichage.
- why_out_of_scope: ligne antérieure au ticket, non modifiée par le diff.
