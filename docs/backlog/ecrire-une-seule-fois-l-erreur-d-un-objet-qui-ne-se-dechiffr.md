# Écrire une seule fois l'erreur d'un objet qui ne se déchiffre pas en mode database

- origin: #204
- category: bug
- source: 06-implement phase 2
- fact: `DatabaseMapConfigurationSource::findByMapName()` appelle `readAndLogUnreadableObjects()`, qui écrit une ligne `error` par objet illisible à chaque appel ; `MapConfigBuilder::buildMapConfig()` l'appelle à chaque ouverture et à chaque rafraîchissement d'une carte. `MapConfigurationWarningLogger` ne couvre que les avertissements de `MapConfigBuilder`.
- consequence: un seul objet chiffré avec une autre clé écrit une ligne d'erreur par rafraîchissement et par visiteur, tant que la clé ou l'objet n'est pas corrigé.
- why_out_of_scope: le ticket et l'entrée du backlog ne visent que les avertissements de configuration ; cette ligne est une erreur, écrite par une autre classe.
