# Isoler un destinataire refusé dans l'envoi des sauvegardes par e-mail

- origin: #73
- category: bug
- source: 08-bug-hunt sonde 8
- fact: avec deux destinataires dont le second est refusé au `RCPT` (550), Symfony Mailer abandonne tout le message (`RSET`) : le premier destinataire, accepté, ne reçoit rien. `BackupEmailSender::createEmailTo()` envoie un seul e-mail à tous les destinataires (`->to(...$recipientAddresses)`) et `mail_rejected` arrête toute la destination. Reproduit : deux enregistrements successifs laissent `lastSentBackupId = null` et `lastFailure = mail_rejected`.
- consequence: une seule adresse erronée prive tous les destinataires de toutes les sauvegardes jusqu'à sa correction, et le message d'erreur ne dit pas laquelle des adresses corriger.
- why_out_of_scope: comportement antérieur à ce ticket (#33), documenté dans `docs/operations.md` (un e-mail pour tous les destinataires) ; choisir un e-mail par destinataire est une décision produit.
