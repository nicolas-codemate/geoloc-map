# Recalculer une infobulle quand sa taille change plutôt qu'à chaque rafraîchissement

- origin: #63
- category: technical_debt
- source: 08a-simplify
- fact: `isPopupCentredOnItsCurrentWidth()` dans `assets/map/popup_layout.js` recalcule la formule de positionnement interne de Leaflet (`-Math.round(width / 2) + offset.x`) et la compare au `style.left` écrit par Leaflet, à chaque rafraîchissement et pour chaque infobulle, pour rattraper une feuille de style arrivée après la première mise en page (#4).
- consequence: la vérification dépend de la façon dont Leaflet arrondit et écrit la position ; une version de Leaflet qui la change rendrait la vérification fausse sans qu'aucun test ne le signale.
- why_out_of_scope: le correctif actuel est vérifié dans le navigateur ; un `ResizeObserver` par infobulle ouverte est un autre mécanisme, à valider à part.
