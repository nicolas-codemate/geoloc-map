# Comparer les noms de carte sans tenir compte de la casse de la même façon en base et à la lecture d'un fichier

- origin: #191
- category: bug
- source: 05-plan-validation (Michel)
- fact: `MapDefinitionRepository::existsMapNamedIgnoringCase()` compare avec `LOWER()` de SQLite, qui ne plie que l'ASCII ; `PivotNameRegistry::registerOrFindEarlierHolder()` compare avec `mb_strtolower()`, qui plie aussi le signe Kelvin (U+212A) en `k`.
- consequence: une base qui garde un nom importé de `GEOLOC_OBJECTS` contenant ce signe accepte ensuite une carte `kar` créée dans l'administration ; toute sauvegarde ou tout export qui contient les deux noms est alors refusé par la restauration et par l'import (doublon).
- why_out_of_scope: antérieur au ticket et propre à la comparaison de la base, que le ticket ne touche pas.
