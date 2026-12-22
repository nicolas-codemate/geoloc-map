# Dire l'âge des positions dans le badge « Sources » de la liste des cartes

- origin: #98
- category: product
- source: 08-bug-hunt (sonde 3)
- fact: `MapGeolocationSourcesSummary::determineState()` et `MapGeolocationSourcesSummarizer::summarize()` comptent un objet comme reçu dès que `GeolocationSourceStatus::lastPositionReceivedAt` existe, sans lire sa date. Reproduit : deux objets dont la dernière position date de 6 jours affichent sur `/admin` et dans l'en-tête le badge vert « Positions reçues » (« Sources : positions reçues »), identique à celui d'une carte qui vient de recevoir ses positions ; seules les lignes de « Objets géolocalisés » disent « Position reçue il y a 6 j », toujours en vert.
- consequence: une carte fermée ou sans visiteur depuis plusieurs jours paraît saine dans la liste des cartes, alors que la piste de correction d'UX-02 demande de « reprendre ce signal [la dernière position et son âge] dans la liste des cartes ».
- why_out_of_scope: arbitrage produit à trancher (afficher l'âge de la plus ancienne position, ou ne plus afficher en vert au-delà de quel délai : intervalle de rafraîchissement, durée de « dernière position connue », délai fixe) ; les critères d'acceptation, eux, sont remplis.
