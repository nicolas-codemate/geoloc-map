# Construire les règles d'une carte de la base hors de MapScheduleStateCalculator

- origin: #204
- category: technical_debt
- source: 08a-simplify
- fact: `MapScheduleStateCalculator::buildTimeRuleContainer(MapDefinition)` ne calcule aucun horaire : elle convertit l'entité au format pivot puis appelle `MapConfigBuilder`. Elle est la seule raison pour laquelle le calculateur reçoit `MapConfigBuilder` et `MapDefinitionConverter`, et `determineOpeningStateForMapDefinition()` répète le test de fermeture manuelle de `determineOpeningState()` pour ne pas construire les règles d'une carte fermée.
- consequence: la carte publique charge avec le calculateur une conversion d'entité dont elle ne se sert pas, et un changement de priorité entre fermeture et règles doit être écrit à deux endroits.
- why_out_of_scope: créer ce service touche la liste des cartes, l'en-tête de toutes les fiches et trois fichiers de test que le ticket ne vise pas.
