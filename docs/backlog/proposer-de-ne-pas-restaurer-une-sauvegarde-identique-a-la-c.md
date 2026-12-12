# Proposer de ne pas restaurer une sauvegarde identique à la configuration actuelle

- origin: #103
- category: product
- source: 06-implement phase 2
- fact: `templates/admin/backup/restore.html.twig` affiche toujours le bouton `Restaurer` et la liste de `_preview_maps.html.twig`, même quand `MapConfigurationImportPreview::changesNothing()` est vrai ; seul l'aperçu d'import (`configuration/preview.html.twig`) traite ce cas.
- consequence: restaurer une sauvegarde identique à la configuration actuelle crée une sauvegarde « Avant restauration » et remplace tout, sans rien changer ; la page n'indique pas qu'il n'y a rien à restaurer.
- why_out_of_scope: le ticket ne vise que l'import identique (UX-48) ; la restauration partage le gabarit `_preview_maps.html.twig`.
