# Rendre les styles de base des messages surchargeables sans dépendre de l'ordre du fichier

- origin: #101
- category: technical_debt
- source: 08a-simplify
- fact: `[role="alert"], [role="status"], [role="note"], .warning` (`assets/styles/admin.css`, bloc « Messages ») fixe `margin: 0 0 var(--space-4)` avec le même poids qu'une classe ; `.flash-message` ne l'emporte que parce qu'il est déclaré après.
- consequence: une classe de mise en page placée plus haut dans le fichier (ou un futur déplacement de `.flash-message`) remet silencieusement la marge à zéro, et aucun test ne couvre la mise en page.
- why_out_of_scope: changer le poids des règles de base des messages (par exemple avec `:where(...)`) touche tous les messages de l'administration, au-delà des constats du ticket.
