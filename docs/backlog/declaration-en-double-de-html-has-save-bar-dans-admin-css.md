# Déclaration en double de `html:has(.save-bar)` dans admin.css

- origin: #103
- category: technical_debt
- source: 06-implement phase 3
- fact: `assets/styles/admin.css` déclare deux fois `html:has(.save-bar) { scroll-padding-bottom: 6rem; }` (autour des lignes 862 et 868).
- consequence: aucune conséquence visible, mais deux copies à tenir à jour.
- why_out_of_scope: nettoyage sans rapport avec les finitions de ce ticket.
