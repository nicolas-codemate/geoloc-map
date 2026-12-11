# Une seule source d'erreurs pour les fichiers refusés (import et restauration)

- origin: #94
- category: technical_debt
- source: 08a-simplify
- fact: `_form_error_summary.html.twig` reçoit `refusedFileErrors` et `refusedFileFieldId` en plus du formulaire, et `backup/index.html.twig` et `configuration/index.html.twig` gardent leur bloc `[data-refused-file-errors]` en `role="alert"` : les mêmes erreurs sont listées deux fois, et le champ fichier ne reçoit pas `aria-invalid`.
- consequence: deux alertes annoncées pour un même refus, et un paramètre d'inclusion propre à deux écrans dans un gabarit partagé.
- why_out_of_scope: passer par `$form->get(...)->addError()` dans les deux contrôleurs change le rendu et les tests existants de l'import et de la restauration.
