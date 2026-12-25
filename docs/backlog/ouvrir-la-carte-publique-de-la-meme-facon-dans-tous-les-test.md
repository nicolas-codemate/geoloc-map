# Ouvrir la carte publique de la même façon dans tous les tests de l'administration

- origin: #205
- category: technical_debt
- source: 08a-simplify
- fact: `PublicPageVisitorTrait::createVisitorClient()` garde le noyau entre deux requêtes, alors que huit appels construisent `new KernelBrowser($client->getKernel())` sans le garder, dont `PublicMapPageAfterManualClosureTrait`, `AdministrationTimeRulesFormTest` et `AdministrationGeolocatedObjectFormTest`.
- consequence: rien ne dit si le redémarrage du noyau est voulu dans ces huit tests, et un nouveau test choisit l'une des deux façons au hasard.
- why_out_of_scope: garder le noyau dans ces tests change ce qu'ils vérifient, ce que le ticket interdit.
