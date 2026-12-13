# Calculer les jours de la grille directement en heure murale

- origin: #121
- category: technical_debt
- source: 08a-simplify
- fact: `MapScheduleStateCalculator::calculateDaySchedule()` produit des `OpeningPeriod` en instants (décalages UTC, changements d'heure), puis `DayScheduleFormatter` relit `getTransitions()`, coupe les périodes au recul d'heure, revient aux minutes du jour et fusionne les chevauchements ; `DaySchedule` expose aussi un `DayMatcher` brut que le formateur réinterprète (nouvel appel à `FrenchHolidayCalculator`, trois `LogicException`).
- consequence: le changement d'heure est traité dans deux classes : chaque correction sur ce sujet doit être faite deux fois, comme pour les défauts trouvés par la chasse aux bugs de ce ticket.
- why_out_of_scope: refonte du modèle `DaySchedule` qui change aussi le rendu d'une borne placée dans l'heure sautée du printemps (aujourd'hui ignorée) : décision produit à prendre à part.
