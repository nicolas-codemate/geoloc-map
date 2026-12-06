# Reconnaître une erreur TLS sans lire le texte du message de transport

- origin: #28
- category: technical_debt
- source: 08a-simplify
- fact: `GeolocationSourceTester` distingue une erreur de certificat d'une source injoignable en cherchant `SSL|certificate` dans le message de `TransportExceptionInterface`, après avoir retiré les parties entre guillemets et l'hôte demandé, que curl recopie dans ce message.
- consequence: une autre formulation de curl ou du client natif, ou une nouvelle façon dont l'adresse apparaît dans le message, fausse le diagnostic sans qu'aucun test ne le signale.
- why_out_of_scope: il faudrait que le client HTTP expose un code d'erreur de transport structuré, ce qui dépasse ce ticket.
