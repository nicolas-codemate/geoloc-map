# Résumé d'erreurs sur la confirmation de restauration d'une sauvegarde stockée

- origin: #94
- category: product
- source: 08-bug-hunt
- fact: `POST /admin/backups/{backupId}/restore` peut répondre 422 avec ses erreurs dans `templates/admin/backup/restore.html.twig`, sans le résumé `_form_error_summary.html.twig` ajouté aux autres écrans.
- consequence: un refus sur cette page ne reçoit ni le focus ni l'annonce au lecteur d'écran, contrairement aux autres écrans de l'administration.
- why_out_of_scope: écran absent de la liste du ticket ; la page est courte et le refus reste visible sous le titre.
