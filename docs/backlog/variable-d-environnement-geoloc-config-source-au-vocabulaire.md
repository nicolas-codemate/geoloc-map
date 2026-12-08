# Variable d'environnement GEOLOC_CONFIG_SOURCE au vocabulaire du glossaire

- origin: #82
- category: product
- source: 06-implement phase 3
- fact: `GEOLOC_CONFIG_SOURCE` et la variable shell `CONFIGURATION_SOURCE` de `frankenphp/docker-entrypoint.sh` gardent le mot « source » pour désigner le mode de stockage de la configuration, alors que le glossaire dit `storage mode` ; le ticket garde « source » dans `prepare-source`.
- consequence: l'opérateur lit `storage mode` dans la documentation et `GEOLOC_CONFIG_SOURCE` dans son fichier `.env`, deux mots pour une même chose.
- why_out_of_scope: le ticket ne demande pas de renommer la variable ; le glossaire la liste comme nom historique.
