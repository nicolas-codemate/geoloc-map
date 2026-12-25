# Refuser l'enregistrement quand Chrome remet d'anciennes valeurs dans une page rechargée par le bouton Précédent

- origin: #217
- category: bug
- source: 08-bug-hunt
- fact: dans Chrome, ouvrir `Règles horaires` par les liens de `/admin`, charger une autre page dans le même onglet, importer un fichier qui remplace la carte, revenir par le bouton Précédent, enregistrer : 303. Chrome recharge la page, dont le champ caché `displayedMapId` porte alors le nouvel identifiant, puis remet les anciennes valeurs visibles. Même résultat sur `main` avant #217. Sur `Réglages`, seul le champ modifié revient. Firefox n'est pas touché.
- consequence: les règles importées sont remplacées par les anciennes ; la page affiche seulement « Modifications non enregistrées ».
- why_out_of_scope: comportement antérieur, qui demande de quitter `/admin` par la barre d'adresse ; le champ caché ne peut pas le voir, il faut comparer les valeurs restaurées à celles de la page.
