# Calculer les changements d'état d'un créneau depuis ses bornes

- origin: #59
- category: technical_debt
- source: 08a-simplify
- fact: `TimeRange::getStateChangeTimesOfDay()` parcourt encore les 1 440 minutes de la journée par créneau, alors que `TimeSlot` garantit désormais des bornes HH:MM valides avec un début avant la fin.
- consequence: calcul inutile à chaque calcul d'état d'horaire ; les changements d'état sont simplement le début de chaque créneau et sa fin plus une minute.
- why_out_of_scope: changement d'algorithme du calcul d'horaire, à couvrir par ses propres tests.
