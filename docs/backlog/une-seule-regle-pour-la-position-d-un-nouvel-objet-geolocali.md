# Une seule règle pour la position d'un nouvel objet géolocalisé

- origin: #27
- category: technical_debt
- source: 08a-simplify
- fact: `MapDefinition::appendGeolocatedObject()` numérote avec `$this->geolocatedObjects->count()`, ce qui charge et déchiffre tous les objets de la carte, alors que l'administration utilise `MapDefinitionRepository::findNextGeolocatedObjectPosition()` (`MAX(position) + 1`) ; `CLAUDE.md` porte une règle pour écarter la première sur les pages d'objets.
- consequence: deux règles qui divergent dès qu'une suppression laisse un trou : `count()` peut rendre une position déjà prise.
- why_out_of_scope: `appendGeolocatedObject()` sert au convertisseur et à l'import initial, hors des pages de ce ticket.
