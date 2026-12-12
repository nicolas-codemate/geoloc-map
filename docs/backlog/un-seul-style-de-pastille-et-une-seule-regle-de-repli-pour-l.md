# Un seul style de pastille et une seule règle de repli pour la liste des cartes

- origin: #98
- category: technical_debt
- source: 08a-simplify
- fact: `assets/styles/admin.css` copie la pastille `.schedule-state` dans `.source-state` (mêmes déclarations, mêmes couleurs pour `-receiving`/`-open` et `-waiting`/`-closed`) ; les règles `.map-list` (`flex-wrap: nowrap`, `width: 1%`, `min-width: 10rem`) sont annulées dans deux media queries (`≤ 48rem` et `48.0625rem–72rem`).
- consequence: toute retouche de la pastille ou de la liste des cartes se fait en deux ou trois endroits, et le seuil de 72rem devra être réajusté à la prochaine colonne.
- why_out_of_scope: renommer les classes touche les tests qui les ciblent et demande une nouvelle vérification visuelle à toutes les largeurs.
