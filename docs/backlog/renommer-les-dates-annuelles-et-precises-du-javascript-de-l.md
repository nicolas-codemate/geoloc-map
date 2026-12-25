# Renommer les dates annuelles et précises du JavaScript de l'administration

- origin: #85
- category: technical_debt
- source: 06-implement phase 2
- fact: `assets/admin/time_rule_summary.js` (`ANNUAL_DATE_PATTERN`, `annualDateMatches`, `annualSortKeys`, `preciseSortKeys`, commentaires des lignes 134, 135 et 156) et `assets/admin/time_rule_dates.js` (`isPreciseDateInThePast`, `preciseDate`, `ANNUAL_TAG_SUFFIX`) gardent les noms `annual` et `precise`, alors que `docs/glossary.md` nomme désormais ces jours `fixed month day` et `full date` et range `annual date` et `precise date` parmi les termes à ne plus employer.
- consequence: un lecteur du code trouve deux noms pour le même concept selon qu'il lit le PHP ou le JavaScript.
- why_out_of_scope: le ticket 85 ne modifie pas le JavaScript, et le renommage ne touche que `src/`.
