# Marquer le champ d'heure refusé dans « Règles horaires »

- origin: #94
- category: product
- source: 06-implement (vérification navigateur)
- fact: une heure refusée (« 25:00 ») est rattachée au groupe « Créneaux horaires » par `TimeSlotsRequirements`, contrainte posée sur `TimeRuleSettings::getPivotTimeSlots()` et partagée avec le format pivot. Le champ d'heure n'a ni `aria-invalid` ni contour rouge ; le résumé mène au message du groupe, affiché juste au-dessus des créneaux.
- consequence: dans une règle à plusieurs créneaux, l'utilisateur doit lire le message pour trouver le champ en cause.
- why_out_of_scope: rattacher la violation au champ demande de changer les chemins de `TimeSlotsRequirementsValidator`, partagé avec la validation de `GEOLOC_OBJECTS`.
