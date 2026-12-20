# Signaler une date inexistante déjà présente dans le champ Dates d'une règle horaire

- origin: #165
- category: bug
- source: 08-bug-hunt probe 1
- fact: `initializeDateTags` et `renderTags` (`assets/admin/time_rule_dates.js`) créent une étiquette pour toute date que `parseTypedDate` sait lire, sans appeler `doesDateExist` ; reproduit après un enregistrement refusé (422) contenant `01/01/0000, 29/02/2025, 30/02` : étiquettes `30/02 · chaque année`, `01/01/0000 · passée`, `29/02/2025 · passée` et résumé `30/02, 01/01/0000 et 29/02/2025 : fermé`.
- consequence: une date refusée par le serveur et renvoyée dans le champ ressemble à une date valide ; seul le message du serveur dit qu'elle n'existe pas. Le champ d'ajout la refuse, mais une date arrivée par une autre voie (script non chargé, requête forgée) reste affichée comme valide.
- why_out_of_scope: antérieur à ce ticket et identique sur `main` ; le ticket porte sur le champ `Ajouter une date`, que ce diff corrige.
