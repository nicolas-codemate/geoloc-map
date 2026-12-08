# Donner à chaque cause de panne une seule portée (instantané, destinataire, destination)

- origin: #79
- category: technical_debt
- source: 08a-simplify
- fact: `BackupDestinationFailure` expose `concernsTheWholeDestination()` (lu par la boucle SFTP/S3) et `concernsOneEmailRecipientOnly()` (lu par la boucle e-mail), et les deux valent `true` pour `RecipientRejected`.
- consequence: chaque nouvelle cause oblige à remplir deux tables libres de se contredire, et chaque appelant doit savoir laquelle interroger.
- why_out_of_scope: remplacer les deux méthodes par une énumération de portée touche toutes les boucles d'envoi, au-delà de ce que #79 change.
