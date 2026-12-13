# Partager l'accès au prochain changement mémorisé entre les tests de MapLive

- origin: #145
- category: technical_debt
- source: 08a-simplify
- fact: `MapLiveManualClosureTest` et `MapLiveClosingNoticeTest` déclarent chacun `NEXT_SCHEDULE_CHANGE_CACHE_KEY_PREFIX` (copie de la constante privée de `MapScheduleStateCalculator`) et le même filtrage des clés du pool ; `MapLiveClosingNoticeTest` et `MapScheduleStateCalculatorTest` écrivent chacun à la main le tableau mémorisé (`searchedAtTimestamp`, `validUntilTimestamp`, `nextChangeTimestamp`, `nextChangeDirection`).
- consequence: un changement du préfixe ou du format de l'entrée mémorisée demande de corriger trois fichiers de test.
- why_out_of_scope: ces tests sont les tests de non-régression ajoutés par la chasse aux bogues, que cette passe ne doit pas remanier.
