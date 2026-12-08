# Aligner la précision des coordonnées importées sur les 7 décimales du formulaire

- origin: #71
- category: product
- source: 08-bug-hunt probe 1
- fact: `PivotMapConfigurationValidator` (via `DefaultLatitudeRequirements`) accepte des coordonnées par défaut de plus de 7 décimales, alors que `MapSettingsType` les affiche avec `'scale' => 7`. Reproduit : une carte importée à `48.123456789` / `2.987654321` s'affiche `48.1234568` / `2.9876543`, et un enregistrement du formulaire sans changement stocke ces valeurs arrondies et écrit un instantané « modification ».
- consequence: une carte importée avec plus de 7 décimales perd sa précision au-delà du centimètre au premier enregistrement de ses réglages, et cet enregistrement sans changement crée un instantané.
- why_out_of_scope: arbitrage produit à trancher (arrondir à 7 décimales à l'import, refuser plus de 7 décimales à l'import, ou conserver la précision dans le formulaire) ; le ticket fixe 7 décimales pour le formulaire seulement.
