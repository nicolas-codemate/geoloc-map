# Alléger le replacement des popups à chaque rafraîchissement

- origin: #11
- category: technical_debt
- source: 08a-simplify
- fact: `applyPopupPlacement()` (`assets/map/popup_layout.js`) appelle `popup.update()`, qui réécrit le contenu HTML de la popup et recalcule sa mise en page trois fois, alors que seuls `options.offset` et une classe changent ; le placement est réappliqué à chaque popup même quand il ne change pas, et `computeFitView()` recopie le calcul privé `_getBoundsCenterZoom()` de Leaflet.
- consequence: avec N popups ouvertes, chaque rafraîchissement force de l'ordre de 10 × N recalculs de mise en page ; une évolution du calcul de `fitBounds()` dans Leaflet ferait diverger la prévision du cadrage.
- why_out_of_scope: optimisation sans défaut observé sur les cartes actuelles (5 objets) ; la remplacer par `_updatePosition()` dépend d'une autre méthode privée de Leaflet.
