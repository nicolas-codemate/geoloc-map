# Griser tous les boutons d'envoi d'un formulaire occupé, pas seulement « Enregistrer »

- origin: #150
- category: technical_debt
- source: 08a-simplify
- fact: « Réessayer » (`assets/admin/form_submission_feedback_controller.js`) passe à `requestSubmit()` le bouton principal de la barre d'enregistrement, trouvé par `SAVE_BAR_SUBMIT_BUTTON_SELECTOR` exporté de `assets/admin/save_shortcut_controller.js` ; Turbo ne désactive que ce bouton, alors que l'état occupé est déjà porté par le formulaire (`aria-busy`, lu par `form_submission_feedback_controller.js` et `save_shortcut_controller.js`).
- consequence: le module des retours d'envoi dépend du balisage de la barre d'enregistrement, et un autre bouton d'envoi, ou un formulaire sans `.save-bar`, reste cliquable en apparence pendant un envoi.
- why_out_of_scope: le ticket demande explicitement de passer le bouton principal à `requestSubmit()` ; désactiver tous les boutons d'un formulaire occupé (par exemple `form[aria-busy="true"] button[type="submit"]`) change l'affichage de tous les formulaires de l'administration.
