# Décider au même endroit quand une page 404 de l'administration retient les messages en attente

- origin: #203
- category: technical_debt
- source: 08a-simplify
- fact: `templates/admin/not_found.html.twig` cache toujours les messages en attente, `templates/admin/map/not_found.html.twig` seulement pour une requête `X-Requested-With: XMLHttpRequest`. « Tester la source » (`assets/admin/geolocation_source_tester_controller.js`) n'envoie pas cet en-tête, d'où le « toujours » de la première.
- consequence: une suppression de carte envoyée deux fois montre son message sur la page 404, une suppression d'objet envoyée deux fois le reporte à la page suivante ; une nouvelle page atteinte en arrière-plan doit penser à sa propre condition.
- why_out_of_scope: la condition placée une fois dans `admin/layout.html.twig` change la page « Page introuvable », que ce ticket ne touche pas, et demande d'ajouter l'en-tête à « Tester la source ».
