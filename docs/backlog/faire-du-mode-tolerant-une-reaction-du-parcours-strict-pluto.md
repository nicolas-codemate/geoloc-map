# Faire du mode tolérant une réaction du parcours strict plutôt qu'un second parcours

- origin: #59
- category: technical_debt
- source: 08a-simplify
- fact: `PivotMapConfigurationValidator` porte deux parcours des cartes et des règles horaires : `validateMap` / `validateTimeRange` / `validateDays` (strict) et `readMapTolerantly` / `read*Tolerantly` (tolérant). Seuls les objets réutilisent le parcours strict (`readObjectsTolerantly` appelle `validateObject`). Les deux divergent déjà : un jour invalide écarte toute la règle à l'import, seulement ce jour en mode `json`.
- consequence: chaque nouvelle clé ou forme de règle doit être écrite deux fois, sinon l'import et le mode `json` cessent d'appliquer les mêmes règles.
- why_out_of_scope: refonte du validateur bien au-delà d'une passe de nettoyage, avec un risque sur le comportement des configurations existantes.
