# Séparer la contrainte « URL absolue » de la contrainte « URL requise pour une source HTTP »

- origin: #59
- category: technical_debt
- source: 08a-simplify
- fact: en mode `json`, `readObjectsTolerantly` garde une URL non absolue en reconstruisant le texte de l'erreur formatée et en filtrant la liste d'erreurs sur cette chaîne exacte.
- consequence: si `formatMessage`, le message de `GeolocatedObjectUrlRequirements` ou le format du chemin change, l'exception cesse de jouer sans qu'aucun test ne casse, et le mode `json` se met à écarter ces objets.
- why_out_of_scope: demande de découper `GeolocatedObjectUrlRequirements`, partagé avec le formulaire et l'import.
