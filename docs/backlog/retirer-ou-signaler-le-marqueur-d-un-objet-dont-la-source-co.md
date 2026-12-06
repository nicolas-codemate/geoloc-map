# Retirer ou signaler le marqueur d'un objet dont la source configurée ne répond plus

- origin: #19
- category: product
- source: 08-bug-hunt
- fact: dans `MapLive::fetchGeolocationData()`, un objet dont la récupération échoue fait `continue` et garde le marqueur hydraté au rafraîchissement précédent. Reproduit : l'URL (ou le chemin JSON de latitude) d'un objet est changée vers une source qui répond HTTP 500 ; la nouvelle URL est bien interrogée, mais le marqueur reste à la latitude 45.7 lue sur l'ancienne URL, qui n'est plus configurée. Avec un seul objet, `hasMarkers` passe à false alors que la carte porte toujours le marqueur.
- consequence: une page publique affiche une position venant d'une source qui n'est plus configurée, sans le signaler.
- why_out_of_scope: garder le dernier marqueur quand une récupération échoue est un comportement antérieur à ce ticket ; le supprimer demande d'arbitrer entre « dernière position connue » et « aucune donnée ».
