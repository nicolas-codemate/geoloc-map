# Ne pas annoncer « L'import a été annulé » quand l'import a déjà eu lieu

- origin: #217
- category: bug
- source: 08-bug-hunt
- fact: sur l'aperçu d'un import, cliquer « Remplacer la configuration » puis « Annuler » 15 à 75 ms plus tard : l'import est enregistré et la page affiche « L'import a été annulé : la configuration n'a pas changé. » (7 essais sur 24 sur `main`, 10 sur 24 sur la branche de #217). `AdministrationPendingConfigurationCancelController` ne vérifie pas qu'un import est encore en attente ; la restauration depuis un fichier passe par le même contrôleur.
- consequence: l'administrateur croit sa configuration intacte alors qu'elle vient d'être remplacée.
- why_out_of_scope: contrôleur que #217 ne touche pas ; le ticket vise le second envoi du même formulaire.
