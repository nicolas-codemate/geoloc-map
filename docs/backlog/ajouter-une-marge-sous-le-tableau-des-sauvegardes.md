# Ajouter une marge sous le tableau des sauvegardes

- origin: #101
- category: bug
- source: 06-implement phase 2
- fact: `.table-card` (`assets/styles/admin.css`) n'a pas de `margin-bottom`, alors que `main > section` (même fichier) n'a pas de marge haute : dans `templates/admin/backup/index.html.twig`, la section « Restaurer depuis un fichier » suit directement `<div class="table-card">`. Mesuré dans le navigateur à 1440 et 390 px : les deux cartes se touchent.
- consequence: sur la page Sauvegardes, le tableau et le formulaire de restauration se collent sans espace, ce qui se lit comme une seule carte coupée.
- why_out_of_scope: antérieur à ce ticket, ni le tableau ni l'espacement entre cartes ne figurent dans les constats UX-26 à UX-38.
