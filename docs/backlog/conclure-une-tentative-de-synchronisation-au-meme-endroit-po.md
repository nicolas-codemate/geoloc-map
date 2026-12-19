# Conclure une tentative de synchronisation au même endroit pour SFTP/S3 et pour l'e-mail

- origin: #86
- category: technical_debt
- source: 08a-simplify
- fact: `BackupDestinationRemoteDirectorySynchronizer` (lignes 92-113) et `BackupDestinationEmailSynchronizer` (lignes 100-118) terminent chacun une tentative par la même suite : journaliser le budget épuisé, enregistrer l'arrêt par budget s'il n'y a pas eu d'échec, sinon l'échec, sinon journaliser le succès. `BackupDestinationAttemptRecorder` ne fournit que les morceaux. Les deux copies diffèrent déjà : SFTP/S3 garde le premier échec (`$firstFailure ??= $exception`), l'e-mail remplace un refus de destinataire antérieur par l'échec suivant.
- consequence: un troisième type de destination recopierait ce bloc une troisième fois, et la règle « quel échec l'emporte » reste implicite dans chaque copie au lieu d'être écrite une fois.
- why_out_of_scope: réunir les deux fins demande de nommer et de tester la différence de priorité entre les échecs, ce qui dépasse la passe de simplification d'un découpage sans changement de comportement.
