# Lire la révision de source avec les objets plutôt que par une requête à part

- origin: #148
- category: technical_debt
- source: 08a-simplify
- fact: en mode `database`, `MapConfigBuilder::buildMapConfig()` appelle `MapConfigurationSourceInterface::findSourceRevisionsByMapName()` (une requête jointe sur le nom de la carte) avant `findByMapName()`, qui charge déjà les mêmes `GeolocatedObjectDefinition` portant `getSourceRevision()`. Le pivot ne peut pas porter la révision (`readMapTolerantly()` rejette les clés inconnues), d'où ce canal séparé et l'ordre de lecture à protéger.
- consequence: une requête SQL de plus à chaque rafraîchissement de chaque visiteur de la page publique ; la méthode d'interface renvoie toujours `[]` en mode `json`.
- why_out_of_scope: faire voyager la révision avec les objets chargés change le contrat de `findByMapName()` et de ses trois implémentations.
