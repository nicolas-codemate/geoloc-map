# Refuser proprement un paramètre de requête non UTF-8 à l'enregistrement d'un objet

- origin: #56
- category: bug
- source: 08-bug-hunt
- fact: enregistrer un objet dont une valeur de paramètre de requête contient l'octet `\xC3\x28` répond 500 : le type JSON de Doctrine lève « Could not convert PHP type "array" to "json" ... Malformed UTF-8 characters » au `flush`.
- consequence: l'administrateur qui colle une valeur mal encodée obtient une erreur serveur au lieu d'une erreur de formulaire ; rien n'est enregistré.
- why_out_of_scope: antérieur à ce ticket, dans le formulaire d'objet que le ticket ne modifie pas.
