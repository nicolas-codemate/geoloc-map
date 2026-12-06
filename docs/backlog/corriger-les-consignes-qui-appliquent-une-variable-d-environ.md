# Corriger les consignes qui appliquent une variable d'environnement avec `docker compose restart`

- origin: #23
- category: bug
- source: 06-implement phase 7
- fact: `docs/deployment.md` (section « Environment Variables », l.257 : « Restart required for env vars ») et `docs/configuration.md` (section « For Environment Variable Users », l.205, et l.752) disent d'appliquer un changement de `.env.prod.local` avec `docker compose -f compose.yaml -f compose.prod.yaml restart`. Vérifié avec un conteneur de test : après une modification du fichier `env_file`, `docker compose restart` garde l'ancienne valeur, seul `docker compose up -d` (qui recrée le conteneur) applique la nouvelle. La section « Encryption key » dit aussi « then restart the container » (l.371).
- consequence: un opérateur qui change `GEOLOC_OBJECTS`, `GEOLOC_CONFIG_SOURCE` ou `GEOLOC_ENCRYPTION_KEY` puis suit ces consignes garde l'ancienne configuration, sans message d'erreur.
- why_out_of_scope: consignes antérieures à ce ticket, sur des variables que ce ticket ne touche pas ; la nouvelle section « Administration » donne déjà `up -d`.
