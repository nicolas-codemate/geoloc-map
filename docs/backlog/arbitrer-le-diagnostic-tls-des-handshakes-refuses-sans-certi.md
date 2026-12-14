# Arbitrer le diagnostic TLS des handshakes refusés sans certificat et des redirections

- origin: #148
- category: product
- source: 08-bug-hunt
- fact: `GeolocationSourceTester` classe désormais une erreur de transport en `TlsCertificate` à partir de `ssl_verify_result` (au-dessus de 1, ou égal à 1 avec un certificat dans `certinfo`, capturé par `capture_peer_cert_chain`). Mesuré sur `CurlHttpClient` : un handshake refusé sans certificat (serveur HTTP derrière une adresse `https://`, alerte TLS, fermeture après le ClientHello) donne `Unreachable`, là où `main` donnait `TlsCertificate` parce que le message contient `SSL routines` ; une redirection depuis un hôte `https://` vers un hôte dont le handshake est coupé donne `TlsCertificate`, là où `main` donnait `Unreachable` (curl garde la liste de certificats du premier hôte).
- consequence: dans ces deux cas, le bouton « Tester la source » affiche un diagnostic différent de celui d'avant la PR ; aucune règle fondée sur les informations structurées de la réponse ne reproduit `main` sur les deux groupes (détail mesuré dans `.claude-work/148/bug-hunt/fix-report.md`).
- why_out_of_scope: choisir entre l'ancien et le nouveau diagnostic pour ces cas rares est une décision produit, pas une correction.
