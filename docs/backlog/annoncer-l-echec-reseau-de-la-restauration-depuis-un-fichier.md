# Annoncer l'échec réseau de la restauration depuis un fichier et de l'aperçu d'import

- origin: #94
- category: product
- source: 08-bug-hunt
- fact: réseau coupé, « Restaurer depuis le fichier » (`/admin/backups`) et « Voir l'aperçu » (`/admin/configuration`) rendent leur bouton sans rien afficher : aucun `[role="alert"]`, aucun créneau d'échec. Le créneau « Enregistrement impossible » n'existe que dans `templates/admin/_save_bar_status.html.twig`, inclus par les trois formulaires à barre d'enregistrement.
- consequence: l'utilisateur qui restaure ou importe sans réseau ne sait pas si sa demande est partie ; il peut croire sa configuration restaurée.
- why_out_of_scope: comportement antérieur (Turbo seul), et UX-22 ne vise que l'enregistrement de « Réglages ».
