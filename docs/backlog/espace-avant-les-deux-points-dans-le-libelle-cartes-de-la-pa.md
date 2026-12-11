# Espace avant les deux-points dans le libellé « Cartes : » de la page des sauvegardes

- origin: #95
- category: bug
- source: 06-implement phase 1
- fact: `templates/admin/backup/index.html.twig` ligne 58 écrit `Cartes : ` avec une espace ordinaire avant les deux-points ; `tests/Unit/FrenchTypographyTest.php` (`testAnInterfaceSourceFileWritesFrenchTypography`) échoue sur ce fichier, que ce ticket ne touche pas.
- consequence: la suite de tests échoue sur la branche de base ; le libellé coupe une ligne entre « Cartes » et « : » sur mobile.
- why_out_of_scope: antérieur à ce ticket (introduit par #108), dans un gabarit que la phase 1 n'ouvre pas.
