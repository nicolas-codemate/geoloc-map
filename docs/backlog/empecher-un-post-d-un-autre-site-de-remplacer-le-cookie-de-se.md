# Empêcher un POST d'un autre site de remplacer le cookie de session de l'administration

- origin: #163
- category: bug
- source: 08-bug-hunt
- fact: un `POST` sans cookie vers n'importe quelle page de `/admin` (`/admin/logout`, `/admin/backups/create`), avec `Sec-Fetch-Site: cross-site` et `Accept: text/html`, répond 302 vers `/admin/login` avec un nouveau cookie de session (`MOCKSESSID=…; secure; httponly; samesite=lax`, reproduit en test fonctionnel sur la branche, les deux chemins) : `AdministrationLoginEntryPoint::start()` écrit le message « Votre session a expiré… » et la page d'origine dans une session neuve.
- consequence: un formulaire auto-soumis sur un site tiers que l'administrateur visite envoie ce POST sans le cookie (`SameSite=Lax`), et la réponse de cette navigation remplace son cookie de session dans le navigateur : l'administrateur est déconnecté sans jeton, malgré la protection CSRF de la déconnexion.
- why_out_of_scope: antérieur à ce ticket (`AdministrationLoginEntryPoint` n'est pas modifié) et touche toutes les routes `/admin`, pas seulement la déconnexion ; la correction (ne pas ouvrir de session pour une requête d'un autre site) change le comportement « session expirée » documenté.
