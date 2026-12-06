# La durée de vie du cache des positions ne suit pas une baisse de `refresh_interval`

- origin: #19
- category: bug
- source: 08-bug-hunt
- fact: `MapLive::getObjectCoordinates()` enregistre la position avec `expiresAfter($mapConfig->refreshInterval / 1000)`, et `generateCacheKey()` n'inclut pas l'intervalle. Reproduit : intervalle passé de 3600000 à 1000, page rechargée, trois rafraîchissements à 1,1 s d'écart : aucun appel HTTP, position figée.
- consequence: après une baisse de l'intervalle, une page rechargée garde l'ancienne position jusqu'à une heure.
- why_out_of_scope: code du cache antérieur au ticket et non modifié par le diff.
