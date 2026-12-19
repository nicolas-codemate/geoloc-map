# Échapper les noms affichés par `app:encryption:verify`

- origin: #87
- category: bug
- source: 08-bug-hunt
- fact: `src/Command/VerifyEncryptedDataCommand.php:119` passe à `$io->listing()` des lignes qui citent un nom de carte, un nom d'objet ou un chemin de fichier sans `OutputFormatter::escape()` ; contrairement à `SymfonyStyle::error()`, `listing()` n'échappe pas son texte.
- consequence: un nom d'objet contenant une balise de console (par exemple `<error>x</error>`) est interprété comme mise en forme au lieu d'être affiché tel quel dans le rapport de vérification.
- why_out_of_scope: ligne antérieure à ce ticket, que le diff ne modifie pas ; constat fait à la lecture, non reproduit.
