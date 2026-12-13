# Retirer les périodes d'ouverture calculées pour rien dans DaySchedule

- origin: #145
- category: technical_debt
- source: 08a-simplify
- fact: `MapScheduleStateCalculator::calculateDaySchedule()` construit encore `DaySchedule::$openingPeriods` (parcours des instants candidats, `OpeningPeriod`, début du jour suivant) en plus de `$wallClockIntervals` ; aucun code de `src/` ni de `templates/` ne lit plus `openingPeriods`, seul `MapScheduleStateCalculatorTest` l'interroge. `DayScheduleCalculationContext::$candidateTimesOfDay` n'existe que pour ce calcul.
- consequence: chaque jour de la grille et chaque jour particulier paie un calcul inutile, et deux descriptions d'une même journée peuvent diverger sans qu'un test le voie.
- why_out_of_scope: les tests du changement d'heure portent sur `openingPeriods` et le ticket interdit d'en changer les assertions.
