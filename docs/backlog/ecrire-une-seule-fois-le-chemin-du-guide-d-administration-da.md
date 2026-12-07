# Écrire une seule fois le chemin du guide d'administration dans les messages d'exception

- origin: #34
- category: technical_debt
- source: 08a-simplify
- fact: le chemin `docs/administration.md` est écrit dans cinq messages de quatre classes (`InvalidEncryptionKeyException`, `InvalidAdministratorPasswordHashException`, `InvalidBackupDestinationException`, `InvalidBackupEmailConfigurationException`, cette dernière redéfinissant sa propre constante `DOCUMENTATION_POINTER`), et la documentation recopie ces messages mot pour mot.
- consequence: déplacer ou renommer une section du guide oblige à modifier quatre classes, trois assertions de test et les citations de la documentation, sans rien qui signale un oubli.
- why_out_of_scope: refactorisation du code des exceptions, alors que ce ticket ne modifie que la documentation et les pointeurs qu'elle exige.
