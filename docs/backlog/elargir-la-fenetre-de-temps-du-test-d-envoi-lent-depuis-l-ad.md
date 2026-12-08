# Élargir la fenêtre de temps du test d'envoi lent depuis l'administration

- origin: #83
- category: test_gap
- source: 06-implement plan
- fact: `tests/Functional/AdministrationBackupEmailTest.php`, `testASlowMailServerStopsTheSendWithinItsTimeLimitAndShowsTheFailure`, mesure la durée réelle de l'enregistrement avec `hrtime()` et exige qu'elle soit entre 7,5 et 10 s (`assertGreaterThan(7.5, ...)`, `assertLessThan(10.0, ...)`), contre un serveur SMTP factice qui attend 3 s avant chaque réponse.
- consequence: sur une machine de CI chargée, la borne haute de 10 s peut être dépassée et le test échoue au hasard, la même fragilité que celle corrigée par #83 dans `DeadlineBoundSmtpSendTest`.
- why_out_of_scope: le ticket #83 liste nommément les tests de temps à revoir, et celui-ci n'y figure pas.
