# Corriger la doc des plages horaires : une règle sans `days` est ignorée, pas appliquée à tous les jours

- origin: #21
- category: bug
- source: 06-implement phase 7
- fact: le tableau « Time Range Configuration » de `docs/configuration.md` (ligne 142) dit pour `days` : « If omitted, applies to all days. » Or `MapConfigBuilder` lit `$timeRange['days'] ?? []` (`src/Service/MapConfigBuilder.php:58`), puis saute la règle avec le warning `Time range at index {index} has no valid days, skipping` (ligne 61). La nouvelle section « Configuration source » du même fichier dit, elle, qu'une règle sans jour est ignorée : le fichier se contredit.
- consequence: un exploitant qui omet `days` pour viser tous les jours obtient une règle silencieusement ignorée ; la règle suivante décide, ou la carte reste ouverte en permanence s'il n'y en a pas d'autre.
- why_out_of_scope: comportement du mode `json` antérieur à ce ticket ; corriger la doc (ou le comportement) touche les plages horaires, pas la persistance.
