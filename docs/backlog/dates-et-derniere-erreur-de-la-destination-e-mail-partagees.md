# Dates et dernière erreur de la destination e-mail partagées entre conteneurs

- origin: #82
- category: technical_debt
- source: 08a-simplify
- fact: avec la clé stable `email://`, les dates (`lastAttemptedAt`, `lastSucceededAt`, `lastFailedAt`) et `lastFailure` de l'entrée sont communes à tous les conteneurs qui partagent le fichier d'état, alors que seuls les enregistrements par destinataire ont besoin de l'être.
- consequence: deux conteneurs passant par des serveurs d'envoi différents s'affichent mutuellement leur dernière erreur sur l'écran « Sauvegardes », et l'ordre des destinations d'une synchronisation dépend de la tentative de l'autre conteneur.
- why_out_of_scope: le ticket fixe la forme `email://` avec les destinataires dans l'entrée ; séparer les enregistrements par adresse du reste de l'entrée change à nouveau le format du fichier d'état.
