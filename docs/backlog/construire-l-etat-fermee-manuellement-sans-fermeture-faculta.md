# Construire l'état « fermée manuellement » sans fermeture facultative

- origin: #120
- category: technical_debt
- source: 08a-simplify
- fact: `MapScheduleState` porte `?ManualClosure $manualClosure`, renseignée seulement quand `reason` vaut `ScheduleStateReason::ManualClosure`. `MapScheduleStateDescriber` lève deux `LogicException` pour l'état impossible « raison fermeture manuelle, fermeture nulle », couvert par le test `testRefusesToDescribeAManualClosureStateWithoutItsClosure`.
- consequence: deux branches défensives et un test n'existent que pour un état que le type permet ; un constructeur nommé `MapScheduleState::closedManually(ManualClosure $closure)` les supprimerait.
- why_out_of_scope: refonte de la forme de `MapScheduleState` partagée par le calculateur, le descripteur et leurs tests, jugée trop large pour la passe de simplification.
