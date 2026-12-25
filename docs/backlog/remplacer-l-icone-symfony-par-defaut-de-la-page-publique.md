# Remplacer l'icône Symfony par défaut de la page publique

- origin: #103
- category: product
- source: 06-implement phase 3
- fact: `templates/base.html.twig` déclare encore l'icône par défaut de Symfony, alors que l'administration utilise désormais `assets/images/favicon.svg`.
- consequence: l'onglet d'une carte publique et celui de l'administration n'ont pas la même icône.
- why_out_of_scope: le plan limite l'icône à l'administration ; la page publique est hors périmètre.
