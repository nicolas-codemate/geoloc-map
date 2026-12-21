# Relire une carte en mode database réécrit ses avertissements de configuration à chaque requête

- origin: #184
- category: bug
- source: 08-bug-hunt sonde 5
- fact: `MapConfigBuilder::readMap()` ne garde la lecture tolérante en cache que pour une source figée jusqu'au redémarrage (mode json). En mode database, chaque `buildMapConfig()` relit la carte et rejournalise ses avertissements : mesuré, 3 lectures de `delivery_fleet` (1500 ms, 90 s, URL `/api/van`) donnent 9 appels au journal, contre 6, 0, 0 en mode json.
- consequence: en production, ces lignes sortent avec chaque requête qui journalise une erreur (`fingers_crossed`) : pour une carte dont l'URL relative échoue à chaque rafraîchissement Live, 4 lignes stderr par rafraîchissement et par visiteur au lieu d'une.
- why_out_of_scope: le mécanisme existe avant ce ticket pour toute base qui contient ces valeurs ; le corriger touche le rechargement des cartes modifiées en mode database.
