# Séparer les deux modes de construction de TimeRange et valider TimeSlot à la construction

- origin: #20
- category: technical_debt
- source: 08a-simplify
- fact: le constructeur de `TimeRange` accepte à la fois `startTime`/`endTime` et `?array $timeSlots`, et ignore les deux premiers quand le troisième est fourni ; le mode historique enveloppe des chaînes non vérifiées dans un `TimeSlot` (par exemple `new TimeSlot('closed', '23:59')`), si bien que `TimeSlot` ne peut pas se valider dans son constructeur et que chaque appelant doit penser à `assertValid()` ou `assertValidAlongside()`.
- consequence: un futur appelant (formulaires et import de #25) peut construire un `TimeSlot` invalide sans erreur, ou passer des heures que `TimeRange` ignore en silence.
- why_out_of_scope: refonte de l'API du modèle, alors que les tests existants qui appellent le constructeur positionnel ne doivent pas être modifiés dans ce ticket.
