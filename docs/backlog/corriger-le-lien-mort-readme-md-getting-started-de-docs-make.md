# Corriger le lien mort `/README.md#getting-started` de `docs/makefile.md`

- origin: #34
- category: bug
- source: 06-implement phase 1
- fact: `docs/makefile.md` ligne 7 pointe vers `/README.md#getting-started`, mais `README.md` n'a aucun titre « Getting started » (ses titres sont `Installation`, `Start the Application`...).
- consequence: le lien ne mène à aucune section, le lecteur arrive en haut du README.
- why_out_of_scope: lien antérieur à ce ticket, dans une page qui ne parle pas du mode `database`.
