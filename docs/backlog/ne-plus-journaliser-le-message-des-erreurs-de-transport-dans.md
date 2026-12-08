# Ne plus journaliser le message des erreurs de transport dans `MapLive::logFetchFailure()`

- origin: #81
- category: technical_debt
- source: 08a-simplify
- fact: `src/Twig/Components/MapLive.php:300` place encore `GeolocationSourceUrlRedactor::redactRequestedUrls($exception->getMessage())` dans le contexte `reason` du journal, alors que le reste du fichier décrit désormais les exceptions avec `ThrowableLogDescriber::describe()`.
- consequence: le masquage ne retire que les URL ; un message de transport qui cite un hôte, une erreur de résolution ou l'adresse d'un proxy hors URL arrive tel quel dans le journal, et `MapLive` garde deux façons de décrire une exception.
- why_out_of_scope: le ticket cite ce masquage comme une application conforme de la règle et ne le liste pas parmi les endroits à corriger.
