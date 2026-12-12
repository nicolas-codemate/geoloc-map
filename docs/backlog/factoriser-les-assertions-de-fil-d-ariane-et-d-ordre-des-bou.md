# Factoriser les assertions de fil d'Ariane et d'ordre des boutons dans les tests

- origin: #103
- category: technical_debt
- source: 08a-simplify
- fact: les mêmes assertions de fil d'Ariane sont copiées dans `AdministrationBackupListTest`, `AdministrationBackupRestoreTest` et `AdministrationConfigurationImportTest`, et le sélecteur `.button-row.align-end` → `children('a, button, form')->first()` est répété six fois.
- consequence: un changement du balisage du fil d'Ariane ou de la rangée de boutons oblige à modifier une dizaine d'endroits.
- why_out_of_scope: un trait d'assertions (comme `ErrorSummaryAssertionsTrait`) est un rangement des tests, sans effet sur le produit.
