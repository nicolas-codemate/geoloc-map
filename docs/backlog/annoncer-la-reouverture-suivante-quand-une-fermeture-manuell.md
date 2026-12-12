# Annoncer la réouverture suivante quand une fermeture manuelle se termine à la dernière minute d'une plage

- origin: #120
- category: product
- source: 08-bug-hunt
- fact: `MapLive::findOpeningAfterManualClosure()` demande `MapScheduleStateCalculator::isOpen()` à l'instant de fin de la fermeture, et `TimeSlot::contains()` inclut la minute de fin d'une plage. Avec des règles du lundi au vendredi de 8h à 18h et une fermeture jusqu'au vendredi 18h, la page publique affiche « Carte fermée, réouverture vendredi à 18h », la carte s'ouvre de 18:00:00 à 18:00:59, puis affiche « Carte fermée, réouverture lundi à 8h ».
- consequence: un opérateur qui ferme « jusqu'à la fin du service » en tapant l'heure de fin de la plage fait réapparaître les objets pendant une minute et annonce une réouverture qui n'en est pas une.
- why_out_of_scope: le comportement suit la règle documentée (fin de plage incluse) ; choisir entre annoncer la fin saisie et annoncer l'ouverture suivante des règles est un arbitrage produit.
