# Écrire dans le glossaire la règle des suffixes Result et Status, énumérations comprises

- origin: #84
- category: technical_debt
- source: 08a-simplify
- fact: le ticket #84 pose la règle « `Result` pour un verdict retourné, `Status` pour un état persisté », appliquée classe par classe, mais `docs/glossary.md` ne l'écrit pas. Les énumérations `BackupDestinationSynchronizationStatus`, `ConfigurationReplacementStatus` et `ConfigurationBackupRecordingStatus` nomment `Status` le genre de verdict porté par un `*Result`, jamais persisté, alors que `EmailRecipientDeliveryStatus` et `BackupDestinationStatus` sont des états persistés.
- consequence: le prochain objet de résultat ou la prochaine énumération sera nommé au jugé, et le mélange défera la règle.
- why_out_of_scope: renommer ces énumérations dépasse la liste du ticket, qui ne cite que des objets de résultat.
