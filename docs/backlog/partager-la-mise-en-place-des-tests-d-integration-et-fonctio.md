# Partager la mise en place des tests d'intégration et fonctionnels de `MapLive`

- origin: #19
- category: technical_debt
- source: 08a-simplify
- fact: `MapLiveConfigurationChangeTest` recopie de `MapLiveCacheTest` le `setUp()` (démarrage du noyau, vidage du pool `geolocated_objects`), le `MockHttpClient` qui associe URL et latitude, ses constantes et le câblage `MapConfigBuilder` + `MapLive` (une quarantaine de lignes). `MapConfigurationReloadTest::extractLiveProps()` est une copie de `CustomMessageTest::extractLiveProps()`.
- consequence: un changement de constructeur de `MapLive` ou `MapConfigBuilder`, ou du balisage des props live, doit être reporté dans chaque copie.
- why_out_of_scope: factoriser touche des tests existants que ce ticket n'avait pas à modifier.
