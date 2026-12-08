# Ne plus conseiller un créneau vide pour un créneau qui commence à 23:59 et passe minuit

- origin: #71
- category: bug
- source: 08a-simplify
- fact: dans `TimeSlotsRequirementsValidator::buildValidTimeSlot()`, la branche `$startTime > $endTime` construit `overnightTimeSlotMessage` (« Saisissez deux créneaux : de {{ start }} à 23:59 et de 00:00 à {{ end }} ») sans vérifier les créneaux conseillés. Pour `23:59`-`06:00`, le conseil inclut `23:59`-`23:59`, que le même validateur refuse comme créneau vide.
- consequence: l'administrateur qui suit le conseil se voit refuser le premier créneau ; le bon conseil serait un seul créneau `00:00`-`06:00`.
- why_out_of_scope: branche du conseil sur deux créneaux antérieure au ticket, qui ne traite que les créneaux finissant à `00:00`.
