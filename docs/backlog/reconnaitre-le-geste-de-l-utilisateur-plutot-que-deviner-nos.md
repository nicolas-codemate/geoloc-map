# Reconnaître le geste de l'utilisateur plutôt que deviner nos propres déplacements

- origin: #11
- category: technical_debt
- source: 08a-simplify
- fact: `assets/controllers/map_controller.js` distingue un déplacement de l'utilisateur par le drapeau `isProgrammaticMoveInProgress`, levé au `moveend` suivant, protégé par l'appel de la méthode privée Leaflet `map._stop()` ; le double-clic sur « Recentrer » est absorbé par un délai de 500 ms (`RECENTER_BUTTON_KEPT_AFTER_CLICK_MS`).
- consequence: une montée de version de Leaflet qui renomme `_stop()` casse la détection sans erreur ; un double-clic plus lent que 500 ms zoome encore la carte et coupe le suivi.
- why_out_of_scope: écouter `dragstart`, `wheel`, `dblclick`, `touchstart`, `keydown` sur le conteneur (et garder le bouton affiché mais désactivé pendant le suivi) réécrit le mécanisme que la chasse aux bugs vient de stabiliser et vérifier.
