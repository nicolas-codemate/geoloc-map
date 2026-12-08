# Comparer l'instantané le plus récent après passage par le chemin d'import plutôt que clé par clé

- origin: #76
- category: technical_debt
- source: 08a-simplify
- fact: `ConfigurationBackupRecorder::decodeWithRoundedDefaultCoordinates()` arrondit en dur `default_latitude` et `default_longitude` de l'instantané avant de le comparer à l'export ; toute autre règle appliquée à l'entrée (arrondi, nettoyage, nouvelle valeur par défaut) devra y être ajoutée à la main.
- consequence: une règle d'entrée oubliée dans cette liste fait écrire un instantané à un enregistrement sans changement.
- why_out_of_scope: comparer « ce que l'instantané restaurerait » demande de faire passer l'instantané par `MapDefinitionConverter` et les objets chiffrés, une refonte du comparateur au-delà de ce ticket.
