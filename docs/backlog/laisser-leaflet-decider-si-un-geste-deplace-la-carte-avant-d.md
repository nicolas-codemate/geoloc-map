# Laisser Leaflet décider si un geste déplace la carte avant de couper le suivi

- origin: #63
- category: technical_debt
- source: 08a-simplify
- fact: `assets/controllers/map_controller.js` refait geste par geste la décision des gestionnaires de Leaflet (signe de `deltaY` de la molette, `L.Map.Keyboard.prototype.keyCodes`, écouteur en capture sur `.leaflet-control-zoom`, `canZoomTowards()` pour les limites de zoom), alors que `dblclick`, `boxzoomend` et le pincement coupent le suivi même au zoom maximal.
- consequence: une option Leaflet changée (`scrollWheelZoom: false`, `keyboard: false`) laisse la molette ou une touche couper le suivi sans déplacer la carte ; chaque nouveau geste demande sa propre règle.
- why_out_of_scope: le comportement livré est vérifié dans le navigateur ; passer à « un geste lève un drapeau, le `movestart` suivant coupe le suivi » est une refonte du mécanisme de #11 avec son propre cas limite (programme lancé dans les 40 ms d'un zoom à la molette).
