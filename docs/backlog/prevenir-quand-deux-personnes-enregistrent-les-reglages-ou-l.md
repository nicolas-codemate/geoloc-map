# Prévenir quand deux personnes enregistrent les Réglages ou le même objet en même temps

- origin: #217
- category: product
- source: 06-implement
- fact: `AdministrationMapEditController` et `AdministrationGeolocatedObjectEditController` enregistrent sans comparer de version : deux onglets ouverts sur la même carte ou le même objet enregistrent tous les deux, et le second remplace le premier. `Règles horaires` refuse le second grâce à `timeRulesVersion`.
- consequence: les changements de la première personne disparaissent sans message.
- why_out_of_scope: #217 vise le remplacement de la carte par un import ; ce refus demande une version des réglages et des objets en base.
