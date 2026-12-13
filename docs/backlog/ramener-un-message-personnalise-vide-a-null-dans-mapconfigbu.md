# Ramener un message personnalisé vide à null dans MapConfigBuilder

- origin: #147
- category: technical_debt
- source: 08a-simplify
- fact: `MapConfigBuilder::buildMapConfig()` passe `custom_message` tel quel, `''` ou `'  '` compris ; `MapLive::showCustomMessage()` et `MapSettings::getCustomMessageOrNull()` refont chacun le test `'' !== trim(...)`.
- consequence: tout nouveau lecteur de `MapConfig::$customMessage` doit refaire ce test, sinon il prend un message vide du fichier JSON pour un message saisi.
- why_out_of_scope: ramener le vide à null affiche le message par défaut au lieu d'un message vide sur une carte du mode `json`, un changement visible que le ticket exclut.
