# Sortir le calcul des minutes sautées et des intervalles de MapScheduleStateCalculator

- origin: #145
- category: technical_debt
- source: 08a-simplify
- fact: `MapScheduleStateCalculator` (environ 620 lignes) mêle l'état des règles, la recherche du prochain changement, sa mise en cache, les journées affichées et l'arithmétique des intervalles d'heure murale (`findSkippedMinutesOnCalendarDate`, `findMinuteOfDay`, `applySkippedMinutes`, `isMinuteOpen`, `mergeWallClockIntervals`), alors que `WallClockTimeResolver` a été créé pour porter la résolution de l'heure murale.
- consequence: la prochaine correction liée au changement d'heure devra toucher les deux fichiers, et le calculateur reste difficile à lire.
- why_out_of_scope: déplacer ces méthodes vers `WallClockTimeResolver` et une liste d'intervalles dépasse une passe de simplification sans changement de comportement.
