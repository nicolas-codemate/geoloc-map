# Préciser le sens de « depuis » quand la source n'a pas été appelée pendant une période

- origin: #98
- category: product
- source: 08-bug-hunt (sonde 4)
- fact: `GeolocationSourceStatus::withFailure()` garde `failingSince ?? $failedAt` quel que soit le temps écoulé entre deux appels, et `GeolocationSourceStatusDescriber` affiche « depuis » + ce délai. Reproduit : un échec mardi 10 h, carte fermée jusqu'à jeudi 9 h (aucun appel), un échec jeudi 10 h : la liste affiche « Injoignable depuis 2 j » pour deux appels seulement ; mercredi, après un seul appel en échec, elle affiche déjà « Injoignable depuis 1 j ».
- consequence: le responsable lit une panne continue de plusieurs jours là où la page publique n'a constaté qu'un ou deux échecs isolés.
- why_out_of_scope: arbitrage produit à trancher (garder le comportement actuel, recommencer la durée après une période sans appel, ou reformuler en « dernier essai il y a … ») ; le comportement actuel est cohérent avec la phrase de `docs/administration.md` et épinglé par `GeolocationSourceStatusTest::testNextFailureKeepsTheEarlierStartAndTakesTheNewCause`.
