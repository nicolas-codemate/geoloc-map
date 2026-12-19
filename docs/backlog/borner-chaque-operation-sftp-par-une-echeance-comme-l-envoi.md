# Borner chaque opération SFTP par une échéance, comme l'envoi d'e-mail

- origin: #86
- category: technical_debt
- source: 06-implement phase 3
- fact: `BackupDestinationFilesystemAdapterFactory::createSftpAdapter()` passe `timeout: BackupTimeLimits::CONNECTION_TIMEOUT_IN_SECONDS` (5 s) à `SftpConnectionProvider`. phpseclib remet `curTimeout` à zéro à chaque paquet (`Net/SFTP.php`, `send_sftp_packet()` et `get_sftp_packet()`) : le délai borne l'attente de chaque paquet du serveur, pas l'opération entière. L'envoi d'e-mail, lui, a une vraie échéance par envoi (`SmtpSendDeadline`, `DeadlineBoundSocketStream`).
- consequence: un serveur SFTP lent qui répond à chaque paquet dans les 5 s peut garder une opération (envoi d'un gros fichier) au-delà des 8 s annoncées et du budget de 10 s de l'envoi après une sauvegarde, donc retarder la fin de la requête dans le worker FrankenPHP. `docs/operations.md` dit désormais que l'opération peut durer plus longtemps.
- why_out_of_scope: une vraie échéance par opération demande un wrapper de flux comme celui du SMTP, ce que le ticket n'attend pas ; il demande seulement de corriger la documentation.
