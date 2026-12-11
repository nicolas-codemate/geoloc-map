# Le résumé des règles horaires existe en double, en PHP et en JavaScript, sans test qui les compare

- origin: #96
- category: technical_debt
- source: 08a-simplify
- fact: `assets/admin/time_rule_summary.js` (`summarizeRule`, `normalizeTimeInput`, motifs de dates et d'heures) recopie `TimeRuleSummaryFormatter::summarize()`, `FrenchTimeTransformer` et `FrenchDateFormat`. Le projet n'a aucun test JavaScript, et rien ne vérifie que le résumé calculé dans la page est identique à celui du serveur.
- consequence: un changement de libellé ou de regroupement fait d'un seul côté donne un résumé différent avant et après l'enregistrement, sans qu'aucun test échoue.
- why_out_of_scope: faire rendre le résumé par le serveur (composant Live sous `/admin`, ou réponse 422 qui calcule les résumés) change l'architecture de l'éditeur, bien au-delà d'une passe de simplification.
