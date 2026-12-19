# Réutiliser une seule session SMTP pour tous les destinataires d'un envoi

- origin: #79
- category: technical_debt
- source: 08a-simplify
- fact: `BackupEmailSender::send()` ferme le transport après chaque e-mail ; depuis #79, `BackupDestinationEmailSynchronizer` et `BackupDestinationTester`, par `BackupEmailRecipientLoop`, envoient un e-mail par destinataire, donc chaque destinataire paie une session SMTP complète (TCP, TLS, EHLO, AUTH).
- consequence: avec trois destinataires et un serveur lent, le bouton de test peut durer jusqu'à 3 × 8 s (`BackupTimeLimits::LONGEST_OPERATION_IN_SECONDS`) et un envoi planifié consomme son budget de temps en poignées de main.
- why_out_of_scope: garder la connexion ouverte entre envois demande de revoir la limite de temps par envoi (`DeadlineBoundSmtp…`) et la fermeture en mode worker.
