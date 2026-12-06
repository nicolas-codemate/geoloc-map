# Regrouper les aides des tests fonctionnels de l'administration dans tests/Support

- origin: #27
- category: technical_debt
- source: 08a-simplify
- fact: `fetchMapId()` et `createLoggedInAdministrationClientWithMaps()` sont recopiées dans au moins six tests d'administration (dont `AdministrationGeolocatedObjectFormTest` et `AdministrationGeolocatedObjectDeleteTest`), à côté de `tests/Support/TemporarySqliteDatabaseTrait.php` qui porte déjà `storeMapConfigurations()` et `hashAdminPassword()`.
- consequence: un changement de la mise en place des tests d'administration (hachage, connexion, schéma) se fait dans sept fichiers ou plus.
- why_out_of_scope: touche les tests des tickets précédents.
