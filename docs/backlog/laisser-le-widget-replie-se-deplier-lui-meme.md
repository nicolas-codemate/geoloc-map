# Laisser le widget replié se déplier lui-même

- origin: #94
- category: technical_debt
- source: 08a-simplify
- fact: `assets/admin/form_error_summary.js` importe `setEditorExpanded` de `time_rules_editor.js` et traite `[data-time-rule-editor]` comme un cas particulier.
- consequence: chaque nouveau bloc repliable demandera une modification du module générique du résumé.
- why_out_of_scope: remplacer par un événement générique (ou `hidden="until-found"` et `beforematch`) touche l'éditeur des règles horaires.
