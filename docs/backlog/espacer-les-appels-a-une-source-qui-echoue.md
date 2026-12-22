# Espacer les appels à une source qui échoue

- origin: #204
- category: technical_debt
- source: 08a-simplify
- fact: `MapLive::findCoordinatesWithoutCallingTheSource()` n'évite l'appel que si la position en cache est plus récente que l'intervalle de rafraîchissement. Après un échec, `handleSourceFailure()` enregistre l'état de la source, mais rien ne le lit avant l'appel suivant : chaque visiteur rappelle la source à chaque rafraîchissement.
- consequence: une source qui ne répond pas occupe un processus de FrankenPHP jusqu'à 5 s (`SOURCE_TIMEOUT_IN_SECONDS`) par rafraîchissement et par visiteur, et écrit une ligne `critical` à chaque fois ; avec un intervalle de 5 s, quelques dizaines de visiteurs peuvent ralentir les autres cartes et `/admin`.
- why_out_of_scope: retenir un échec pendant un intervalle retarde d'autant la reprise d'une source rétablie, ce qui change le comportement de la carte.
