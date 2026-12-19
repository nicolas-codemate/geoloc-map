# Porter les contrôleurs de l'administration sur des éléments existants plutôt que sur des `div` en `display: contents`

- origin: #87
- category: technical_debt
- source: 08a-simplify
- fact: `assets/styles/admin.css` déclare `.controller-scope { display: contents !important }` pour des `div` qui ne portent que `data-controller` (`templates/admin/_confirmation_dialog.html.twig:1`, `templates/admin/map/_embed_code.html.twig:5`), et les sélecteurs `.table-actions` sont recopiés pour les traverser.
- consequence: chaque sélecteur `parent > enfant` doit être recopié à chaque nouvel emplacement de ces gabarits partiels.
- why_out_of_scope: déplacer les contrôleurs (paramètre d'action pour l'identifiant du dialogue, `copy-text` sur le bouton) touche cinq gabarits et leur mise en page.
