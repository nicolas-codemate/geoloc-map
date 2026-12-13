# Relire les instants UTC dans le fuseau par défaut au niveau du type Doctrine

- origin: #134
- category: technical_debt
- source: 08a-simplify
- fact: les colonnes `manual_closure_started_at` / `manual_closure_reopens_at` utilisent `datetime_utc_immutable`, qui relit les instants en UTC ; c'est le constructeur de `ManualClosure` qui les replace dans `date_default_timezone_get()`. Les propriétés de `MapDefinition` sont en `Europe/Paris` après `closeManually()` et en UTC après un rechargement.
- consequence: tout futur lecteur qui lit ces propriétés sans passer par `ManualClosure`, ou toute nouvelle colonne UTC, doit refaire la conversion, sous peine d'afficher ou de comparer des heures UTC.
- why_out_of_scope: un type Doctrine personnalisé (stocké en UTC, relu dans le fuseau par défaut) change le mapping et la lecture DQL des dépôts, au-delà de ce correctif.
