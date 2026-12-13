# Détecter les valeurs de formulaire restaurées par le navigateur sur la page « Règles horaires »

- origin: #121
- category: bug
- source: 08-bug-hunt probe 4
- fact: après une modification non enregistrée, une navigation complète puis « Précédent », Chromium restaure la valeur saisie (`9h`) sans déclencher `input` ni `change` ; `hideOutdatedSavedFeedback()` (`assets/admin/time_rules_editor.js`) ne s'exécute donc pas : la phrase d'état, la grille et le cadre restent affichés et décrivent `8h`, sans « Modifications non enregistrées ». Un clic sur « Enregistrer les règles horaires » enregistre alors `9h`.
- consequence: l'administrateur voit un aperçu et un résumé qui ne correspondent pas à ce qu'il s'apprête à enregistrer, et peut enregistrer une modification qu'il croyait abandonnée.
- why_out_of_scope: antérieur à ce ticket (la phrase d'état se comporte ainsi sur `main`, et la branche ne touche pas `assets/admin/`) ; la grille et le cadre en héritent par l'attribut `data-saved-rules-feedback`.
