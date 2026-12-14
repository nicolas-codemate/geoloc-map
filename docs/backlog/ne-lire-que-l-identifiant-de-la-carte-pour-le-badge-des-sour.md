# Ne lire que l'identifiant de la carte pour le badge des sources

- origin: #148
- category: technical_debt
- source: 08a-simplify
- fact: `AdministrationMapSourcesStateController`, relu toutes les 30 s sur les onglets « Réglages » et « Règles horaires », appelle `findMapSummaryByName()` (deux sous-requêtes `COUNT` jamais lues) puis `findGeolocatedObjectSourceRevisionsOfMap()`.
- consequence: deux allers-retours et deux comptages inutiles par relecture et par onglet ouvert.
- why_out_of_scope: gain faible ; une requête dédiée (identifiant et révisions par nom de carte) ajoute une méthode de dépôt.
