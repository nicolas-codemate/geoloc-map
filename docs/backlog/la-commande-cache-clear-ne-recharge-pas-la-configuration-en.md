# La commande `cache:clear` ne recharge pas la configuration en mode worker FrankenPHP

- origin: #19
- category: bug
- source: 06-implement phase 3
- fact: `docs/configuration.md` (section "Option 1: Clear Cache", l.152-160) affirme que `bin/console cache:clear` applique les changements de `geoloc.json` sans redémarrage. En mode worker FrankenPHP, le worker en cours garde son conteneur et donc le paramètre `geoloc_objects` résolu au démarrage ; `JsonMapConfigurationSource` garde le tableau dans une propriété readonly.
- consequence: un opérateur qui édite `geoloc.json` puis lance `cache:clear` croit la configuration appliquée alors que les workers servent toujours l'ancienne tant qu'ils ne redémarrent pas.
- why_out_of_scope: affirmation de documentation antérieure à ce ticket, non vérifiée en conditions réelles ici ; le ticket ne change pas la durée de vie de la configuration JSON.
