# « Réessayer » puis « Enregistrer » envoient deux fois le même formulaire

- origin: #95
- category: bug
- source: 08-bug-hunt
- fact: sur « Réglages », après un échec réseau, cliquer « Réessayer » puis « Enregistrer » avant la réponse envoie deux POST ; le serveur enregistre deux fois et la page affiche deux fois le message vert (reproduit sur une instance de vérification locale).
- consequence: double enregistrement (et double sauvegarde de configuration) et message de confirmation dupliqué.
- why_out_of_scope: le bouton « Réessayer » et l'envoi du formulaire (`form_submission_feedback.js`) ne sont pas modifiés par ce ticket.
