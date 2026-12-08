# La suite complète frôle la limite mémoire de PHP et plante par intermittence

- origin: #83
- category: bug
- source: 06-implement phase 3
- fact: `docker compose exec php php -i` donne `memory_limit => 128M`. Chaque exécution complète de `make test` (2514 tests) affiche `Memory: 127.00 MB`, sur 6 exécutions propres. Deux exécutions ciblées de 435 et 505 tests ont planté une fois chacune avec « Allowed memory size of 134217728 bytes exhausted » dans `vendor/symfony/dom-crawler/Crawler.php:1087` (`Dom\HTMLDocument::createFromString`), puis ont réussi à la relance sans autre changement.
- consequence: une exécution de la suite peut s'arrêter en erreur fatale sans qu'aucun test ne soit en cause, ce qui contredit l'objectif de déterminisme du ticket.
- why_out_of_scope: la limite est celle du conteneur et la consommation vient de l'accumulation des clients et des crawlers sur toute la suite, pas d'un test du ticket ; la mesure sur `main` n'a pas été faite.
