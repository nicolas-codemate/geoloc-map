# Partager la résolution d'une heure murale en instants entre les règles horaires et la fermeture manuelle

- origin: #134
- category: technical_debt
- source: 08a-simplify
- fact: `ManualClosureReopeningReader::findInstantsOfWallClockTime()` refait la recherche des décalages UTC de `MapScheduleStateCalculator` (`collectUtcOffsetsAndClockChanges()` et `buildSortedCandidates()`, privées) : transitions du fuseau sur ±1 jour, essai de chaque décalage, comparaison `Y-m-d H:i`, tri par instant. Les deux copies diffèrent déjà : le calculateur ajoute aussi le décalage en vigueur au début de la recherche.
- consequence: la règle « une fermeture rouvre à la même minute qu'une règle horaire » repose sur deux copies ; une correction de l'heure sautée ou répétée faite d'un côté ne touchera pas l'autre.
- why_out_of_scope: extraire un service partagé oblige à remanier le calculateur des règles horaires, que ce ticket ne modifie pas.
