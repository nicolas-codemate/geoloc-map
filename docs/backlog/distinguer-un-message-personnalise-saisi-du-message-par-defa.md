# Distinguer un message personnalisé saisi du message par défaut sans comparer les textes

- origin: #97
- category: technical_debt
- source: 08a-simplify
- fact: `MapLive::hasConfiguredCustomMessage()` décide qu'un message a été saisi en le comparant à `MapConfig::DEFAULT_CUSTOM_MESSAGE`, parce que `MapConfigBuilder` et `MapConfig` remplacent un message vide par le texte par défaut dès la lecture de la configuration.
- consequence: un administrateur qui saisit exactement « Aucune donnée de géolocalisation » ne le voit pas sous « Carte fermée, réouverture … » ; tout autre écran qui aura besoin de la même distinction devra recopier la comparaison.
- why_out_of_scope: garder le message nullable jusqu'à l'affichage touche `MapConfig`, `MapConfigBuilder` et tous leurs appelants, au-delà de ce ticket.
