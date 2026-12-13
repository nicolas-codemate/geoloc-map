# Griser « Enregistrer » pendant un renvoi lancé par « Réessayer »

- origin: #129
- category: technical_debt
- source: 08a-simplify
- fact: le bouton « Réessayer » de `assets/admin/form_submission_feedback.js` appelle `form.requestSubmit()` sans bouton d'envoi ; Turbo (`forms.submitter: "disabled"`) ne désactive que le bouton qui a envoyé le formulaire, alors que `save_shortcut.js` passe déjà le bouton principal à `requestSubmit(saveButton)`.
- consequence: pendant un renvoi par « Réessayer », « Enregistrer » reste cliquable en apparence ; le clic est désormais ignoré sans retour visuel.
- why_out_of_scope: le double envoi est déjà empêché ; griser le bouton est une amélioration d'affichage que le ticket ne demande pas.
