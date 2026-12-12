# Ne pas réécrire le fichier de session à chaque relecture de l'état des sources

- origin: #119
- category: technical_debt
- source: 08a-simplify
- fact: `config/packages/framework.yaml` ne fixe pas `framework.session.metadata_update_threshold` ; chaque relecture de `/admin/source-states` ou `/admin/maps/{mapName}/source-states` (toutes les 30 s, `assets/admin/source_states.js`) met à jour la date d'usage de la session et réécrit son fichier, verrou compris.
- consequence: une écriture disque toutes les 30 s par onglet d'administration visible, et une navigation qui tombe pendant une relecture attend le verrou de session.
- why_out_of_scope: réglage global de la session, qui touche toute l'administration au-delà de cette recette.
