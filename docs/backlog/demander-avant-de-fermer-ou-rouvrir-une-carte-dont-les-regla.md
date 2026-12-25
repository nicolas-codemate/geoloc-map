# Demander avant de fermer ou rouvrir une carte dont les Réglages ne sont pas enregistrés

- origin: #217
- category: product
- source: 08-bug-hunt
- fact: sur `Réglages`, modifier un champ puis confirmer « Fermer la carte » ou « Rouvrir la carte » : les modifications sont perdues sans la question « Quitter sans enregistrer ? » (4 fois sur 4 sur `main`). `docs/administration.md` ne l'annonce que pour « Supprimer la carte ».
- consequence: une saisie est perdue alors que la carte existe toujours.
- why_out_of_scope: comportement antérieur, voulu selon un commentaire de `assets/admin/unsaved_changes_controller.js` ; à arbitrer.
