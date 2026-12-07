# Aligner `compose.prod.yaml` sur son commentaire « image publiée sur DockerHub »

- origin: #34
- category: technical_debt
- source: 08a-simplify
- fact: `compose.prod.yaml` garde le bloc `build:` actif et la ligne `image: nicolascodemate/geoloc-map:<version>` en commentaire, alors que son commentaire annonce l'image publiée ; `docker compose pull` échoue tel quel (`pull access denied for geoloc-map`), et `docs/administration.md` (section « Image version ») comme `docs/deployment.md` expliquent la modification à faire.
- consequence: chaque opérateur qui veut épingler une version doit éditer le fichier livré, et l'explication vit à plusieurs endroits.
- why_out_of_scope: changer le comportement par défaut du fichier de déploiement (construire ou tirer l'image) est une décision de livraison, pas de documentation.
