# Construire les champs du formulaire du test de parité avec TimeRuleSettings

- origin: #145
- category: technical_debt
- source: 08a-simplify
- fact: `TimeRuleSummaryParityTest::describePivotDaysAsFormFields()` recopie la répartition des jours en champs de formulaire (`DayMatcher::fromString`, `match` sur `getType()`, `FrenchHoliday::areAllIncluded`, `inCalendarOrder`) que fait `TimeRuleSettings::fromTimeRuleDefinition()` ; la copie garde en plus les jours non reconnus.
- consequence: le test vérifie la fixture contre sa propre copie, pas contre le code qui remplit vraiment le formulaire : une évolution de `TimeRuleSettings` passerait inaperçue.
- why_out_of_scope: la version de production écarte les jours non reconnus, il faut décider comment le test les traite.
