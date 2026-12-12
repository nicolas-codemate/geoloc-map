# Déduire l'option « Restaurer sans sauvegarder » des données plutôt que d'un paramètre d'adresse

- origin: #99
- category: technical_debt
- source: 08a-simplify
- fact: `OffersRestoreWithoutPriorBackupTrait` fait voyager `offerRestoreWithoutPriorBackup=1` dans les redirections et les actions de formulaire ; `respondToConfigurationRestoreOutcome()` prend sept arguments, surtout des routes.
- consequence: une étape qui oublie le paramètre cache la case, et une adresse forgée l'affiche sans refus préalable.
- why_out_of_scope: exige d'exposer dans l'aperçu la présence d'objets illisibles sur toute la configuration stockée, un changement du calcul de l'aperçu.
