# Les verrous `flock` du limiteur de connexion et les entrées expirées du pool `cache.rate_limiter` ne sont jamais supprimés

- origin: #23
- category: bug
- source: 08-bug-hunt
- fact: après correction (limiteur par adresse IP), 300 tentatives depuis une même adresse laissent 1 fichier de pool et 1 fichier `sf.*.lock` ; chaque nouvelle adresse cliente en ajoute un, et rien dans l'application ne les supprime (ni `cache:pool:prune` planifié, ni nettoyage du répertoire temporaire). (chasse aux bugs de #23).
- consequence: une attaque depuis beaucoup d'adresses différentes fait grossir lentement le cache et le répertoire temporaire du conteneur, quelques Ko par adresse.
- why_out_of_scope: la croissance est désormais bornée par le nombre d'adresses clientes et non plus par les valeurs envoyées ; un nettoyage planifié des pools de cache concerne aussi le pool `geolocated_objects`, existant avant ce ticket.
