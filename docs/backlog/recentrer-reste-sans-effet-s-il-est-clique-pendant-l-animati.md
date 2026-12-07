# Recentrer reste sans effet s'il est cliqué pendant l'animation d'un zoom à la molette

- origin: #63
- category: bug
- source: 08-bug-hunt
- fact: reproduit dans le navigateur (`.claude-work/63/bug-hunt/probe-5.md`) : molette sur la carte, puis clic sur « Recentrer » 60 à 160 ms plus tard ; le `fitBounds()` lancé par `centerMapOnMarker` est abandonné parce que l'animation de zoom de Leaflet est encore en cours et que `map.stop()` ne l'arrête pas. Le suivi repasse à `isAutoFollowEnabled = true` et le bouton est désactivé, alors que le second marqueur reste hors de l'écran. Même comportement sur `main`, où le bouton est masqué au lieu d'être désactivé.
- consequence: le visiteur ne voit pas tous les objets et ne peut pas relancer le recentrage avant le prochain rafraîchissement qui déplace la carte.
- why_out_of_scope: antérieur à ce ticket et identique sur `main` ; le corriger demande de savoir qu'une animation de zoom est en cours sans lire un champ privé de Leaflet.
