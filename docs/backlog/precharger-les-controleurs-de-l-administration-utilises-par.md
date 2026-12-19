# Précharger les contrôleurs de l'administration utilisés par la page

- origin: #87
- category: technical_debt
- source: 08a-simplify
- fact: `assets/admin/controller_loader.js` charge chaque contrôleur par `import()` dynamique, qu'AssetMapper ne précharge pas ; l'éditeur de règles attend environ trois allers-retours réseau successifs (`admin.js` → contrôleur → modules auxiliaires), et le `MutationObserver` du chargeur reste actif toute la session sur tout le document.
- consequence: sur une connexion lente, la page s'affiche mais reste inerte quelques centaines de millisecondes ; chaque insertion DOM relance une recherche `[data-controller]`.
- why_out_of_scope: des `<link rel="modulepreload">` par page et un balayage sur les événements Turbo à la place de l'observateur demandent une vérification navigateur dédiée.
