# Ranger les noms des champs du formulaire de fermeture hors de ManualClosureReopeningResult

- origin: #84
- category: technical_debt
- source: 08a-simplify
- fact: `ManualClosureReopeningResult::DATE_FIELD_NAME` et `TIME_FIELD_NAME` sont lus par `templates/admin/map/_close_confirmation.html.twig` et par `AdministrationMapCloseController` pour nommer les champs du formulaire, avant qu'aucun résultat n'existe.
- consequence: le gabarit et le contrôleur dépendent d'un objet de résultat pour connaître les noms des champs ; ces constantes appartiennent à `ManualClosureReopeningReader` ou au formulaire de fermeture.
- why_out_of_scope: placement antérieur au ticket, que le renommage rend seulement visible.
