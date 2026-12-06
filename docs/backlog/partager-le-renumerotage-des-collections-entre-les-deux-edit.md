# Partager le renumérotage des collections entre les deux éditeurs JS de l'administration

- origin: #27
- category: technical_debt
- source: 08a-simplify
- fact: `assets/admin/geolocated_object_editor.js` reprend mot pour mot `INDEXED_ATTRIBUTE_NAMES`, `FIRST_FIELD_SELECTOR`, `rewriteIndexedAttributes()`, le clonage depuis `<template>` et la gestion du focus de `assets/admin/time_rules_editor.js` ; seule l'expression régulière diffère.
- consequence: une correction du renumérotage (nouvel attribut indexé, état des boutons radio) doit être faite deux fois, et un troisième éditeur de collection en ferait une troisième copie.
- why_out_of_scope: extraire un module partagé modifie l'éditeur des plages horaires (#25), sans test navigateur pour le couvrir.
