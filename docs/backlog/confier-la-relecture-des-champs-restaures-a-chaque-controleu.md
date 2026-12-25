# Confier la relecture des champs restaurés à chaque contrôleur plutôt qu'à des événements rejoués

- origin: #87
- category: technical_debt
- source: 08a-simplify
- fact: `assets/admin/unsaved_changes_controller.js` (`replayRestoredValues`) rejoue des événements `input`/`change` sur les champs restaurés par le navigateur, et quatre contrôleurs (`time_rules_editor_controller.js`, `geolocated_object_editor_controller.js`, `map_rename_confirmation_controller.js`, `embed_code_size_controller.js`) relisent aussi ces champs dans leur `connect()`.
- consequence: deux mécanismes font le même travail : un champ restauré est traité deux fois quand l'éditeur est déjà connecté, et chaque nouvel éditeur doit penser à sa propre relecture.
- why_out_of_scope: changer `replayRestoredValues` en simple `markEdited()` demande une nouvelle vérification navigateur de tous les éditeurs.
