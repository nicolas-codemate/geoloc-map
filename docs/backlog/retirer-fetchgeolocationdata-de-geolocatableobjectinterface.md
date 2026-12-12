# Retirer fetchGeolocationData() de GeolocatableObjectInterface

- origin: #97
- category: technical_debt
- source: 08a-simplify
- fact: `MapLive` appelle désormais `requestGeolocationSource()` puis `extractCoordinates()`, comme `GeolocationSourceTester` ; `GeolocatableObjectInterface::fetchGeolocationData()` n'a plus d'appelant dans `src/`, seulement `GeolocatableObjectTest` et `GeolocatedObjectFormEquivalenceTest`.
- consequence: chaque implémentation de l'interface, doublures de test comprises, porte une troisième façon de lire une position que la production n'utilise plus.
- why_out_of_scope: suppression d'une méthode publique et réécriture de tests que ce ticket n'a pas de raison d'ouvrir.
