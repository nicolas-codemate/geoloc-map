# Écrire l'état d'une source seulement quand il change

- origin: #98
- category: technical_debt
- source: 08a-simplify
- fact: `MapLive` appelle `GeolocationSourceStatusStore::recordReceivedPosition()` pour chaque objet à chaque réponse de source, et pour chaque objet Simulation à chaque rafraîchissement de chaque visiteur (une lecture et une écriture de fichier dans le pool `geolocated_objects` par objet).
- consequence: sur une carte de 20 objets Simulation ouverte par 50 visiteurs avec un rafraîchissement de 5 s, environ 400 écritures de fichier de plus par seconde.
- why_out_of_scope: sauter l'écriture quand l'état affiché ne change pas (position reçue il y a moins d'une minute) modifie légèrement la précision de l'âge affiché ; à décider et à mesurer.
