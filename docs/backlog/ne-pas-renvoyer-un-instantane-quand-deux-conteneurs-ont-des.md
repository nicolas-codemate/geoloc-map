# Ne pas renvoyer un instantané quand deux conteneurs ont des listes de destinataires différentes

- origin: #79
- category: bug
- source: 08-bug-hunt
- fact: `BackupDestinationStatusStore::loadForRun()` ne garde que l'entrée de la liste configurée et reprend l'autre entrée `email://…` par `BackupDestinationStatus::carriedOverToRecipients()`. Reproduit avec deux synchroniseurs partageant le fichier d'état, l'un sur `ops@example.com, zz-typo@example.org` (refusée), l'autre sur `ops@example.com, zz@example.org` : l'entrée bascule à chaque passe et `zz@example.org` reçoit deux fois le même instantané ; les dates de la destination repartent à « jamais » à chaque bascule.
- consequence: un e-mail en double par instantané refusé côté ancienne liste, tant que tous les conteneurs n'ont pas été recréés avec la même valeur de `GEOLOC_BACKUP_EMAIL_RECIPIENTS`.
- why_out_of_scope: suppose une configuration incohérente et transitoire (un conteneur recréé, l'autre non, contre la consigne `docker compose up -d`) ; la corriger demande de garder plusieurs entrées e-mail dans le fichier d'état, ce qui change le format décidé par #79.
