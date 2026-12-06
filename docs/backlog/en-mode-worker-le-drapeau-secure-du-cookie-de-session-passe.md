# En mode worker, le drapeau `Secure` du cookie de session passe d'une requête HTTPS aux requêtes HTTP suivantes

- origin: #23
- category: bug
- source: 08-bug-hunt
- fact: reproduit sur un second processus FrankenPHP en mode worker (même Caddyfile que la pile de dev) servant HTTP et HTTPS : avant toute requête HTTPS, `/admin/login` en HTTP répond `Set-Cookie: PHPSESSID=...; path=/; httponly; samesite=lax` et la connexion réussit ; après 16 `GET https://localhost:9104/admin/login`, la même page en HTTP répond `...; secure; httponly; samesite=lax`, curl ne garde aucun cookie, et le POST du bon mot de passe renvoie `302 Location: http://probe.test/admin/login`. `cookie_secure: auto` est résolu une fois par worker et non par requête (chasse aux bugs de #23).
- consequence: un opérateur qui sert l'application à la fois en HTTP et en HTTPS par les mêmes workers ne peut plus se connecter en HTTP dès qu'un worker a servi une session en HTTPS. En HTTPS seul (cas de la production documentée) la connexion tient, vérifié sur 10 requêtes séquentielles et 24 parallèles.
- why_out_of_scope: comportement de la gestion de session de Symfony sous FrankenPHP en mode worker, pas du code de ce ticket, qui garde la valeur par défaut `auto` ; seule une configuration mixte HTTP/HTTPS l'atteint, la production documentée est en HTTPS seul.
