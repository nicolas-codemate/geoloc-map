# Définir la vue de départ d'une nouvelle carte en un seul endroit

- origin: #100
- category: technical_debt
- source: 08a-simplify
- fact: le centre 46.6 / 2.4 est écrit deux fois : `AdministrationMapCreateController::NEW_MAP_DEFAULT_LATITUDE` / `NEW_MAP_DEFAULT_LONGITUDE` côté PHP et `FALLBACK_CENTER` (avec `FALLBACK_ZOOM_LEVEL = 5`) dans `assets/admin/map_center_picker.js`. `MapConfig::DEFAULT_COORDINATE = 0.` reste le centre par défaut d'un import sans centre.
- consequence: changer la vue de départ demande de modifier le PHP, le JS, un test et `docs/administration.md` ensemble, sans qu'aucun test n'échoue si l'un est oublié ; deux « centres par défaut » différents coexistent.
- why_out_of_scope: réunir les deux demande de faire passer la vue de départ du serveur à l'aperçu par des attributs `data-` et de trancher le sens de `MapConfig::DEFAULT_COORDINATE`, ce que le ticket ne demande pas.
