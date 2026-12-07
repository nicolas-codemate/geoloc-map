# Une valeur de `CADDY_SERVER_EXTRA_DIRECTIVES` écrite dans `.env.prod.local` est ignorée sans message

- origin: #34
- category: product
- source: 06-implement phase 2
- fact: `compose.prod.yaml` et `compose.yaml` posent `CADDY_SERVER_EXTRA_DIRECTIVES: ${CADDY_SERVER_EXTRA_DIRECTIVES:-}` dans `environment:`, que Compose lit dans le shell ou le fichier `.env`, et `environment:` l'emporte sur `env_file`. Vérifié : avec la ligne dans le fichier d'`env_file`, `printenv` dans le conteneur donne `CADDY_SERVER_EXTRA_DIRECTIVES=` vide et `/admin/login` répond 200.
- consequence: une restriction de `/admin` écrite dans `.env.prod.local`, comme toutes les autres variables du produit, ne s'applique pas et rien ne le signale ; un `up -d` lancé depuis un autre shell, sans la valeur, recrée aussi le conteneur sans restriction.
- why_out_of_scope: le comportement de `compose.yaml` et `compose.prod.yaml` est antérieur à ce ticket, qui ne change aucun comportement ; la documentation décrit désormais le piège et le contournement.
