# Purger tous les pools de cache prunables plutôt qu'une liste écrite en dur

- origin: #61
- category: technical_debt
- source: 08a-simplify
- fact: `ExpiredCacheEntriesPruningListener` reçoit deux pools nommés (`cache.rate_limiter`, `geolocated_objects`). Symfony rassemble déjà l'ensemble des pools prunables (services tagués `cache.pool` implémentant `PruneableInterface`, `CachePoolPrunerPass`) pour `cache:pool:prune`.
- consequence: un futur pool sur disque ajouté à l'application grossira sans limite tant que personne ne pense à l'ajouter au listener, comme `geolocated_objects` avant ce ticket.
- why_out_of_scope: le ticket nomme les deux pools à purger ; élargir la purge à tous les pools change son périmètre.
