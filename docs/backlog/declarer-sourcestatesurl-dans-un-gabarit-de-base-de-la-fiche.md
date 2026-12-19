# Déclarer `sourceStatesUrl` dans un gabarit de base de la fiche d'une carte

- origin: #87
- category: technical_debt
- source: 08a-simplify
- fact: `templates/admin/layout.html.twig:37` lit `sourceStatesUrl|default`, que chaque onglet de la fiche reconstruit à la main (`map/form.html.twig`, `map/time_rules.html.twig`, `geolocated_object/list.html.twig`, `map/list.html.twig`).
- consequence: un nouvel onglet qui oublie la ligne perd en silence le rafraîchissement de l'état des sources, sans erreur ni test.
- why_out_of_scope: un gabarit de base commun aux onglets réorganise l'héritage des gabarits de la fiche.
