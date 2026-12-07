# Retirer les marqueurs de la carte quand elle sort de ses plages horaires

- origin: #56
- category: bug
- source: 08-bug-hunt
- fact: hors des plages horaires, `MapLive::fetchGeolocationData()` (`src/Twig/Components/MapLive.php`) sort tôt avec `$this->hasMarkers = false` sans retirer les marqueurs déjà posés. Reproduit : horloge simulée à 10:00 dans une plage 08:00-10:01, `getMap()` pose « Vehicle », l'horloge avance de 120 s, `refreshMap()` donne `hasMarkers=false markers=["Vehicle"]`.
- consequence: la charge envoyée au navigateur porte encore les marqueurs alors que `hasMarkers` annonce une carte vide, ce qui contredit la règle « `hasMarkers` reflète les marqueurs réellement présents sur la carte » ; le comportement attendu hors plage (marqueurs masqués ou conservés sous le message) reste à trancher.
- why_out_of_scope: branche identique sur `main`, que le ticket (consacré aux échecs de récupération) ne touche pas.
