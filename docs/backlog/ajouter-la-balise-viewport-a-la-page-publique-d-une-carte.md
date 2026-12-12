# Ajouter la balise viewport à la page publique d'une carte

- origin: #97
- category: bug
- source: 08-bug-hunt
- fact: seuls `templates/admin/layout.html.twig` et `templates/admin/https_required.html.twig` déclarent `<meta name="viewport" content="width=device-width, initial-scale=1">` ; la page publique d'une carte ouverte directement (« Voir la carte ») n'en a pas, et un navigateur mobile à 390 px la met en page sur 980 px de large (mesuré avec Playwright, `isMobile`).
- consequence: ouverte hors iframe sur un téléphone, la carte et ses messages (« Carte fermée, réouverture … », « Chargement en cours… ») s'affichent réduits, comme une page de bureau.
- why_out_of_scope: le gabarit de la page publique n'est pas touché par ce ticket et le défaut existe sur `main`.
