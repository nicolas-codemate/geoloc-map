# Lire les dimensions de l'icône du marker au lieu de constantes figées

- origin: #11
- category: technical_debt
- source: 08a-simplify
- fact: `assets/map/popup_layout.js` fige `MARKER_ICON_WIDTH = 25`, `MARKER_ICON_HEIGHT = 41` et `POPUP_DEFAULT_OFFSET_Y = 7`, alors que Symfony UX Map fixe l'icône par défaut (`iconSize: [25, 41]`, `popupAnchor: [0, -41]`, `vendor/symfony/ux-leaflet-map/assets/dist/map_controller.js:200-202`) et accepte des icônes personnalisées par marker.
- consequence: la première icône personnalisée, ou un changement de l'icône par défaut du bundle, décale sans erreur le placement des popups, le test de chevauchement et la marge du cadrage.
- why_out_of_scope: toutes les cartes utilisent aujourd'hui l'icône par défaut ; lire `marker.options.icon.options` touche chaque calcul du module.
