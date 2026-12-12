# Relier le libellé « Type de règle » d'une règle horaire à son groupe de choix

- origin: #103
- category: bug
- source: 06-implement phase 3, 08a-simplify
- fact: `templates/admin/map/_time_rule.html.twig:52` rend le champ `rule.mode` (une liste de boutons radio) avec un `<label>` sans `for` valide, comme l'était `Type de source` avant ce ticket ; seul `Type de source` a reçu un `fieldset` + `legend` dans `form_theme.html.twig`.
- consequence: un lecteur d'écran annonce les boutons radio de `rule.mode` sans nom de groupe.
- why_out_of_scope: le ticket (UX-33) ne nomme que `Type de source` ; le gabarit des règles horaires n'est pas modifié ici.
- piste: surcharger `choice_row` dans `templates/admin/form_theme.html.twig` quand `expanded` est vrai, au lieu de l'option `row_element: 'fieldset'` que seul `sourceType` passe ; cela couvre aussi `rule.holidays` (`_time_rule.html.twig:45`) et tout futur groupe de choix.
