# Lire et normaliser les cartes du mode json dans la source json plutôt que dans MapConfigBuilder

- origin: #149
- category: technical_debt
- source: 08a-simplify
- fact: `MapConfigurationSourceInterface::isFrozenUntilRestart()` n'existe que pour que `MapConfigBuilder` décide de garder en mémoire la lecture d'une carte (`mapReadingsByMapName`) ; les quatre sources (`JsonMapConfigurationSource`, `DatabaseMapConfigurationSource`, `ConfiguredMapConfigurationSource`, la source de test `MutableMapConfigurationSource`) doivent y répondre, et `MapConfigBuilder` n'est plus `readonly` et garde un état entre requêtes en mode worker.
- consequence: une question propre au cache du builder est portée par l'interface partagée des sources, et toute nouvelle source doit y répondre.
- why_out_of_scope: déplacer la lecture tolérante et la journalisation des avertissements dans la source json change le chargement de cette source et la façon dont les tests observent les avertissements.
