# Le budget de 10 s de l'envoi après une sauvegarde dure une heure de plus au passage à l'heure d'hiver

- origin: #86
- category: bug
- source: 08-bug-hunt
- fact: `BackupDestinationTimeBudget::startingAt()` (`src/Model/BackupDestinationTimeBudget.php:24`) calcule son échéance avec `modify('+10 seconds')` sur l'horloge de l'application, en Europe/Paris. La sonde 4 de la chasse a montré que, sur PHP 8.6, `modify('+60 seconds')` à 02:59:30 CEST le 25/10/2026 donne 03:00:30 CET, soit 3660 s réelles ; le même calcul pour `BoundedLockWait` a été corrigé sur cette branche en passant par UTC, ce calcul-ci est resté tel que sur `main`.
- consequence: une sauvegarde enregistrée dans les 10 dernières secondes de l'heure d'été envoie aux destinations sans limite de budget effective pendant une heure, ce qui peut retenir la requête de l'administrateur dans le worker FrankenPHP jusqu'à la limite de 60 s de PHP.
- why_out_of_scope: la ligne et son appel sont inchangés depuis `main` ; le ticket ne touche pas au calcul du budget.
