# Placer la mémorisation de la prochaine ouverture dans MapScheduleStateCalculator

- origin: #97
- category: technical_debt
- source: 08a-simplify
- fact: `MapLive::findNextOpening()` et `buildNextOpeningCacheKey()` mémorisent le résultat de `MapScheduleStateCalculator::calculateNextChange()` dans le pool `geolocated_objects`, à l'intérieur du composant de carte.
- consequence: l'état horaire affiché dans l'administration (`calculate()`) refait la recherche sur un an sans profiter de cette mémorisation, et la recopierait s'il en avait besoin.
- why_out_of_scope: l'administration n'interroge pas ce calcul à chaque rafraîchissement ; déplacer le cache demande de donner un pool au calculateur.
