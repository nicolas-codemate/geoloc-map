# Ne pas générer un lien public vide pour une carte nommée « .. »

- origin: #99
- category: bug
- source: 08-bug-hunt
- fact: `MapPublicUrlGenerator::generateOrNull()` passe le nom stocké au routeur ; hors mode debug, le générateur d'URL de Symfony renvoie `''` pour un segment `..` (`vendor/symfony/routing/Generator/UrlGenerator.php:194-206`), et la méthode ne transforme pas ce `''` en `null` (reproduit par la sonde 7 du bug hunt).
- consequence: dans la liste de l'administration, le lien « Voir la carte » et le code d'intégration d'une carte nommée `..` pointent vers une adresse vide.
- why_out_of_scope: antérieur à ce ticket (adresse publique) et limité aux lignes écrites hors validation, `MapNameRequirements` refusant ce nom.
