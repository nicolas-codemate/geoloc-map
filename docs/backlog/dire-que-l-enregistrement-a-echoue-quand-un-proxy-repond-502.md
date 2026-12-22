# Dire que l'enregistrement a échoué quand un proxy répond 502 ou 413 sans page

- origin: #217
- category: product
- source: 08-bug-hunt
- fact: `showNetworkFailure` (`assets/admin/form_submission_feedback_controller.js`) n'affiche « Enregistrement impossible » que si la requête n'a reçu aucune réponse. Pour une réponse 502 en `text/plain`, une 413 vide ou une réponse coupée, Turbo laisse la page telle quelle (lu dans le code).
- consequence: l'utilisateur clique « Enregistrer » et rien ne se passe, sans message.
- why_out_of_scope: comportement antérieur à #217, sans lien avec le second envoi.
