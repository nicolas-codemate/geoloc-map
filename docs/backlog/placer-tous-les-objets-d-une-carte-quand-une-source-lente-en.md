# Placer tous les objets d'une carte quand une source lente en sert plus de douze

- origin: #206
- category: bug
- source: 08-bug-hunt
- fact: `MapLive::findCoordinatesOfEveryObject()` lance toutes les requêtes ensemble avec un délai de 5 s compté depuis le lancement (`src/Service/MapConfigBuilder.php`, `SOURCE_TIMEOUT_IN_SECONDS`), et le client HTTP n'ouvre que 6 connexions par serveur. Mesuré avec un serveur local qui répond en 2 s : 12 positions reçues pour 30 objets, et 12 pour 60 ; les autres échouent en attendant une connexion.
- consequence: une carte de plus de douze objets sur une même source lente n'en montre que douze, et les logs accusent la source alors qu'elle répond.
- why_out_of_scope: même code et même comportement sur `main` ; le ticket 206 porte sur la reprise dans le navigateur, pas sur l'appel des sources.
