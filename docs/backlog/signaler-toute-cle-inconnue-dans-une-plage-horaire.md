# Signaler toute clé inconnue dans une plage horaire

- origin: #18
- category: technical_debt
- source: 08a-simplify
- fact: `MapConfigBuilder::buildMapConfig()` n'avertit que sur `start` et `end` ; toute autre clé inconnue d'une plage horaire (`start_time`, `from`…) est ignorée et les horaires retombent sur `00:00`–`23:59`.
- consequence: une faute de frappe dans la configuration rend une plage ouverte toute la journée, sans aucune trace dans le journal.
- why_out_of_scope: le ticket ne demande l'avertissement que pour `start` et `end`.
