# Sortir la fermeture manuelle de la ligne map_definition

- origin: #120
- category: technical_debt
- source: 08a-simplify
- fact: la fermeture manuelle, état d'exploitation, vit dans les colonnes `manual_closure_started_at` et `manual_closure_reopens_at` de `map_definition`. `MapDefinitionRepository::computeConfigurationFingerprint()` doit retirer ces colonnes par leur nom, et `MapConfigurationImporter::replaceConfiguration()` doit relire chaque fermeture avant `deleteAllMapDefinitions()` puis la reposer par `closeManually()`.
- consequence: toute future colonne d'exploitation sur la carte devra être ajoutée à ces deux cas particuliers, sinon une fermeture bloquera un import en attente ou disparaîtra à l'import.
- why_out_of_scope: le ticket demandait la donnée sur la carte ; une table séparée indexée par nom de carte supprimerait les deux cas particuliers mais change le stockage choisi.
