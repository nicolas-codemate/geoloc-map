# Déduire `hasMarkers` des marqueurs présents sur la carte de `MapLive`

- origin: #127
- category: technical_debt
- source: 08a-simplify
- fact: `MapLive` règle `hasMarkers` à la main à quatre endroits (`getMap()`, la branche « configuration introuvable » de `refreshMap()`, la branche fermée de `fetchGeolocationData()` et le compteur `$locatedObjectsCount` en fin de `fetchGeolocationData()`), et la paire `$map->removeAllMarkers(); $this->hasMarkers = false;` y figure deux fois.
- consequence: une nouvelle sortie anticipée qui change les marqueurs sans mettre à jour `hasMarkers` (ou l'inverse) recrée l'écart corrigé par #127 ; calculer `hasMarkers` une seule fois en fin de `refreshMap()` à partir de `$map->toArray()['markers']` rendrait la règle « `hasMarkers` reflète les marqueurs réellement présents » impossible à contourner.
- why_out_of_scope: refonte du composant au-delà de la ligne qui corrige le bug.
