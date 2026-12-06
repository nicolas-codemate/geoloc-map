# Refuser les coordonnées infinies ou hors plage renvoyées par une source

- origin: #28
- category: bug
- source: 08-bug-hunt
- fact: `GeolocatableObject::fetchGeolocationData()` n'exige que `is_numeric()` sur les deux valeurs : `{"lat": 1e999, "lng": 2.1}` donne une latitude `INF`, et `{"lat": 123.4, "lng": 2.1}` ou `{"lat": 48.1, "lng": 181}` sont acceptés tels quels. Reproduit avec `MockHttpClient` : le test de source annonce « La source répond. » avec `Latitude : INF` et le lien `https://www.openstreetmap.org/?mlat=INF&mlon=2.1#map=17/INF/2.1`.
- consequence: le test d'une source annonce un succès pour un point impossible à placer, et la page publique reçoit les mêmes valeurs puisqu'elle passe par le même code.
- why_out_of_scope: comportement antérieur du code de récupération partagé avec la page publique ; le tableau des causes du ticket ne prévoit pas de cause « coordonnée hors plage ».
