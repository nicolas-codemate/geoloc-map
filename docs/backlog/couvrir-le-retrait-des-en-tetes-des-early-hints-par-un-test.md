# Couvrir le retrait des en-têtes des Early Hints par un test sur un vrai serveur

- origin: #172
- category: test_gap
- source: 08-bug-hunt phase 5
- fact: `MapController::sendEarlyHintsOfTheMapPage()` retire par `header_remove()` les en-têtes envoyés avec la 103. Aucun test ne peut l'observer : la CLI de PHPUnit n'envoie pas de 103 et ne garde aucune liste d'en-têtes (`headers_list()` reste vide), donc supprimer la boucle de retrait laisse tous les tests verts. Le comportement a été vérifié à la main sur FrankenPHP (200, 404 en concurrence avec une suppression de carte, 500 sur table supprimée).
- consequence: une régression qui renverrait `Cache-Control` et `Date` en double après une 103 passerait la CI.
- why_out_of_scope: il faut un test qui interroge un vrai FrankenPHP, une infrastructure de test que le projet n'a pas.
