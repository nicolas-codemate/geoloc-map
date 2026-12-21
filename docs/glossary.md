# Glossary

One term per concept. The interface speaks French, the code and the documentation speak English: the table gives both, and the terms that must not be used any more.

- [Terms](#terms)
- [Historical names that stay](#historical-names-that-stay)
- [Internal names that keep an old word](#internal-names-that-keep-an-old-word)

## Terms

| Interface | Code and documentation | Not to use |
|-----------|------------------------|------------|
| carte | map | |
| règle horaire | time rule | `plage horaire` for a rule, `time range` (except the historical key `time_ranges`) |
| créneau | time slot | |
| date annuelle (`MM-JJ`) | fixed month day (`FixedMonthDay`) | `annual date`, `month day` |
| date précise (`AAAA-MM-JJ`) | full date (`FullDate`) | `precise date` |
| objet géolocalisé | geolocated object | `geolocatable object` |
| source (d'un objet) | geolocation source | |
| état des sources (d'une carte), état d'une source (d'un objet) | sources state, geolocation source state | `santé`, `health` |
| mode de stockage de la configuration (`json`, `database`) | configuration storage mode | `source` for this meaning |
| sauvegarde | backup | `snapshot`, `instantané` |
| destination de sauvegarde | backup destination | |
| format pivot | pivot format | |
| fermeture manuelle (`Fermer la carte`, `Fermée manuellement`) | manual closure | `fermeture forcée`, `forced closure` |
| à configurer | not configured yet: the `database` mode started without a usable key or without a password hash (`DatabaseConfigurationState`). Every case opens the setup page, except a key in `GEOLOC_ENCRYPTION_KEY` without a hash | |
| fichier de clé | key file: `encryption.key` of the data directory, read when `GEOLOC_ENCRYPTION_KEY` is empty (`EncryptionKeyOrigin::DataDirectoryFile`) | |
| page de configuration (`Configuration de l'administration`) | setup page: `/admin/setup`, which sets the key and the administrator password that a `database` mode installation lacks (`AdministrationSetup`) | |
| adresse de configuration | setup address: the address of the setup page with its one-time token, printed in the start logs while the installation is not configured yet, except with a key in `GEOLOC_ENCRYPTION_KEY` and no hash (`AdministrationSetupAddress`) | |
| import de GEOLOC_OBJECTS (`Aperçu de l'import de GEOLOC_OBJECTS`) | import of `GEOLOC_OBJECTS`: the import that the page `Cartes` of an empty base proposes, which stores the maps the way the `json` mode served them (`GeolocObjectsImportProposalReader`) | `initial import`, `import initial` |

The words in the last column are not used in a visible text: template, validation message, flash, administration JavaScript, backup e-mail, console output meant for the operator, documentation.

A `source` is the place where an object reads its position (`Source HTTP`, `Tester la source`). It never names where the application reads the maps from: that is the storage mode, chosen by `GEOLOC_CONFIG_STORAGE`.

The `source revision` of a stored object is a random value that changes each time its source changes (URL, query parameters, coordinate paths, type `Simulation` or `Source HTTP`): the state of the source is kept under it, so renaming the object keeps the state and changing its source starts a new one.

A `time rule` holds days and, for each of them, one or more `time slots`. A coordinate range (`Coordonnée hors plage`) is not a time rule: `plage` stays for values that go from a minimum to a maximum.

## Historical names that stay

These names belong to a format or to a configuration name, so they keep their old word.

| Name | Where | Why it stays |
|------|-------|--------------|
| `time_ranges` | the key of the pivot format of `GEOLOC_OBJECTS`, of the exports and of the imports | It is the exchange format of every import and export. |
| `app:configuration:prepare-source` | the console command that checks the settings and prints the storage mode | It is called by the entrypoint and by the scripts of the operator. |
| `Initial` | the reason of the backup written after the import of `GEOLOC_OBJECTS`, `initial` in the name of the file | The backups named `-initial-` by earlier versions, written at the start that imported `GEOLOC_OBJECTS`, must still be listed and restored. |

## Internal names that keep an old word

No operator sees these names, in the interface, in the logs or in the console.

| Name | Concept |
|------|---------|
| the classes `*MapConfigurationSource` | the object that reads the maps of the active storage mode (`JsonMapConfigurationSource`, `DatabaseMapConfigurationSource`, `ConfiguredMapConfigurationSource`), not the storage mode itself |
