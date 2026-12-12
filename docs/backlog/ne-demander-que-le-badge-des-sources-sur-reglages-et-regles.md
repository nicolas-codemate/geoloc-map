# Ne demander que le badge des sources sur les onglets Réglages et Règles horaires

- origin: #119
- category: technical_debt
- source: 08a-simplify
- fact: `templates/admin/map/_sheet_header.html.twig:10` pose `data-source-states-url` vers `admin_map_source_states` sur les trois onglets d'une carte ; `AdministrationMapSourceStatesController` construit à chaque appel la ligne de chaque objet (`GeolocatedObjectSourceStateVariables::build()`), et `assets/admin/source_states.js` n'en garde que le badge `map-*` sur `Réglages` et `Règles horaires`.
- consequence: toutes les 30 s par onglet ouvert, le serveur lit le cache de chaque objet et rend des fragments jetés par le navigateur.
- why_out_of_scope: le coût reste faible (une carte, quelques objets) et le corriger ajoute une variante de route ; à arbitrer hors de cette recette.
