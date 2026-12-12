# Activer strict_requirements du routeur pour les générateurs d'adresses de carte

- origin: #99
- category: technical_debt
- source: 08a-simplify
- fact: `framework.router.strict_requirements` n'est pas défini dans `config/`, donc vaut `null` en production ; `MapPublicUrlGenerator::generateOrNull()` intercepte `InvalidParameterException`, qui ne survient alors jamais, et `MapAdministrationUrlGenerator` revérifie le nom lui-même.
- consequence: deux générateurs traitent le même problème de deux façons, dont une inopérante en production.
- why_out_of_scope: réglage global du routeur qui touche les adresses publiques.
