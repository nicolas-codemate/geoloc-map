# Nommer le paramètre refusé dans « Tester la source »

- origin: #94
- category: product
- source: 08a-simplify
- fact: `AdministrationGeolocationSourceTestController::describeFieldErrors()` ne rattache une violation à un champ que si `$form->has($propertyPath)` ; une violation sur `queryParameters[0].key` n'y passe pas et s'affiche sans nom de champ ni marquage, alors qu'un enregistrement l'affiche « Paramètre 1 – Clé : … ».
- consequence: un paramètre de requête refusé pendant le test n'est ni nommé ni marqué, contrairement au chemin de la latitude ou de la longitude.
- why_out_of_scope: le ticket cite les chemins ; valider via le formulaire (`validation_groups`) changerait le rendu du fragment de test et les ids ciblés par le script.
