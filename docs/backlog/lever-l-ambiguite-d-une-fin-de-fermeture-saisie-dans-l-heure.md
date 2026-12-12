# Lever l'ambiguïté d'une fin de fermeture saisie dans l'heure répétée d'octobre

- origin: #120
- category: bug
- source: 08-bug-hunt
- fact: les colonnes `manual_closure_started_at` et `manual_closure_reopens_at` gardent une heure murale sans fuseau, relue dans `Europe/Paris`. Une fin saisie le 25/10/2026 à 2h30 est relue comme le second passage de 2h30 (02:30+01:00), alors qu'une règle horaire « à partir de 2h30 » s'ouvre au premier passage (02:30+02:00). Choisir le premier passage dans `ManualClosureReopeningReader` ne sert à rien : la relecture en base le défait.
- consequence: une nuit par an, une carte fermée « jusqu'à 2h30 » reste fermée une heure de plus qu'une règle horaire de même heure, et la page publique annonce entre-temps une heure déjà passée.
- why_out_of_scope: corriger impose de stocker les instants en UTC et de changer leur lecture, un changement de stockage que le plan avait écarté en acceptant ce risque.
