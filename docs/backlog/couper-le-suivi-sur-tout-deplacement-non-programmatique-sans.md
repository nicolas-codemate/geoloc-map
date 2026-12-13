# Couper le suivi sur tout déplacement non programmatique, sans fenêtre de temps

- origin: #147
- category: technical_debt
- source: 08a-simplify
- fact: `assets/controllers/map_controller.js` coupe le suivi sur un `movestart` non programmatique seulement s'il arrive moins de `USER_GESTURE_TO_MOVE_START_MAX_DELAY_MS` (250 ms) après un événement de `USER_GESTURE_EVENT_TYPES`, et garde à part `dragstart` et `boxzoomend`. Les déplacements du contrôleur passent tous par `moveMapProgrammatically()`, mais le `setView` que `ux-leaflet-map` lance après un rendu Live n'y passe pas.
- consequence: la fenêtre de 250 ms suit le délai de 40 ms de la molette de Leaflet ; une option `wheelDebounceTime` relevée ou une image lente la fait manquer, et la liste des événements doit suivre chaque nouveau geste.
- why_out_of_scope: il faut d'abord marquer comme programmatique le déplacement fait par le bundle au rendu Live, puis vérifier dans le navigateur qu'il n'en reste aucun autre ; c'est une refonte du mécanisme livré ici.
