# Ne plus consommer les messages en attente avec la page « Carte introuvable » d'un rafraîchissement en arrière-plan

- origin: #168
- category: bug
- source: 08-bug-hunt
- fact: `RendersUnknownMapPageTrait::renderUnknownMapPage()` rend `admin/map/not_found.html.twig`, qui étend `admin/layout.html.twig` et lit `app.flashes(...)`. Les points d'appel en arrière-plan `admin_map_source_states` et `admin_map_sources_state` (appelés par `assets/admin/source_states_controller.js`) répondent cette page pour une carte inconnue. Reproduit (sonde 5) : un message flash en attente, puis `GET /admin/maps/{carte supprimée}/source-states`, puis `GET /admin/maps/fleet/objects` n'affiche plus le message, avec ou sans le diff de #168.
- consequence: un administrateur qui supprime une carte dans un onglet pendant qu'un autre onglet rafraîchit l'état des sources de cette carte peut ne jamais voir le message de confirmation ou d'erreur de son action.
- why_out_of_scope: antérieur à #168, qui ne touche pas la page « Carte introuvable » ; #168 corrige le même défaut pour la nouvelle page « Page introuvable » (variable `hidePendingFlashMessages` du layout).
