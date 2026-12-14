# Donner à DayMatcher le format français de ses dates

- origin: #85
- category: technical_debt
- source: 08a-simplify
- fact: l'association « jour fixe MM-JJ → `FrenchDateFormat::DayAndMonth`, date complète → `FrenchDateFormat::DayMonthAndYear` » est écrite dans cinq fichiers : `src/Model/DayMatcher.php` (`nameParticularDay`), `src/Service/TimeRuleSummaryFormatter.php` (`describeDays`), `src/Validator/ExistingTimeRuleDaysValidator.php`, `src/Form/DataTransformer/DayListTransformer.php` (`findFrenchDateFormat`) et `src/Enum/FrenchDateFormat.php`, qui renvoie vers les motifs de `DayMatcher`.
- consequence: un nouveau type de date ou un changement de format oblige à modifier cinq fichiers qui peuvent diverger sans qu'un test échoue.
- why_out_of_scope: le ticket 85 unifie le nom du concept MM-JJ, pas sa mise en forme ; regrouper ce format touche le formulaire et le validateur de l'administration, hors du diff.
