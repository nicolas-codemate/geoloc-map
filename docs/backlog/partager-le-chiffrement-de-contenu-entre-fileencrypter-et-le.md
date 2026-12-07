# Partager le chiffrement de contenu entre FileEncrypter et le stockage de l'import en attente

- origin: #29
- category: technical_debt
- source: 08a-simplify
- fact: `PendingConfigurationImportStore` recopie le chiffrement de `FileEncrypter` (identifiant de clé `'geoloc_master'`, `envelopeEncrypter->encrypt()`, `Envelope::fromBytes()` puis `decrypt()`, gestion de `KeyManagementExceptionInterface`) ; seule la donnée authentifiée (AAD) diffère.
- consequence: l'identifiant de clé est écrit en trois endroits (`FileEncrypter`, `PendingConfigurationImportStore`, `config/packages/key_management.yaml`) ; un renommage ou une rotation de clé doit tous les retrouver.
- why_out_of_scope: demande de modifier `FileEncrypter`, utilisé par les sauvegardes, hors du diff de ce ticket.
