# Un destinataire retiré puis remis dans la liste reçoit toutes les sauvegardes manquées

- origin: #82
- category: product
- source: 08-bug-hunt
- fact: destinataires `ops@example.com, other@example.org` ; sauvegardes 1 et 2 envoyées ; `ops@example.com` retiré pendant que les sauvegardes 3 à 7 sont enregistrées, puis remis : la synchronisation suivante lui envoie cinq e-mails (sauvegardes 3 à 7). Sur `main`, la reprise (`carriedOverToRecipients()`) effaçait l'enregistrement d'un destinataire retiré, qui ne recevait que la plus récente.
- consequence: jusqu'à `GEOLOC_BACKUP_RETENTION_COUNT` e-mails (30 par défaut) au retour d'un destinataire, chacun consommant le budget de temps de la synchronisation ; `docs/operations.md` dit qu'une nouvelle adresse ne reçoit que la plus récente.
- why_out_of_scope: arbitrage produit. Garder l'enregistrement d'un destinataire absent de la liste est ce qui évite le double envoi quand deux conteneurs partagent le fichier d'état avec des listes différentes (exigence du ticket) ; le fichier ne permet pas de distinguer « retiré de ce conteneur » de « configuré dans l'autre ». Choix à faire : accepter le rattrapage, ou plafonner l'envoi à la plus récente pour un destinataire dont le dernier envoi est ancien.
