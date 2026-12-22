# Regrouper les avertissements affichés après un import ou une restauration

- origin: #200
- category: product
- source: 08-bug-hunt
- fact: `AnnouncesConfigurationReplacementTrait::redirectAfterSuccessfulReplacement()` ajoute un message par avertissement : après l'import d'un fichier de 300 cartes sans leurs clés facultatives, `/admin` affiche 1500 `<p role="alert">` au-dessus de la liste des cartes.
- consequence: la liste est repoussée très bas après l'import, la restauration ou l'import de GEOLOC_OBJECTS d'un gros fichier aux valeurs absentes ; aucune donnée n'est fausse et les messages ne s'affichent qu'une fois.
- why_out_of_scope: le ticket demande l'affichage existant des deux autres parcours ; le changer les touche tous les trois.
