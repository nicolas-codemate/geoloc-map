# Construire une seule fois les variables de la page « Sauvegardes »

- origin: #32
- category: technical_debt
- source: 08a-simplify
- fact: `AdministrationBackupListController` et `AdministrationBackupRestoreFromFileController::renderBackupList()` construisent chacun toutes les variables de `admin/backup/index.html.twig` ; ce ticket y ajoute `backupDestinationOverviews` des deux côtés.
- consequence: chaque nouvelle section de la page demande une injection et une variable de plus dans les deux contrôleurs, et un oubli casse le rendu de la page de refus de restauration.
- why_out_of_scope: la duplication existe sur `main` depuis #30 ; ce ticket ne fait que l'allonger.
