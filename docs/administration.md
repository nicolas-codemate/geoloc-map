# Administration

This guide describes the pages under `/admin`, where the maps of the `database` mode are created and edited, exported and imported. The installation of the `database` mode is in the [Installation guide](installation.md#install). The backups, the encryption key and the security settings are in the [Operations guide](operations.md).

- [Access](#access), the [Setup page](#setup-page) of a new installation, and [Login](#login).
- Maps and their settings: [Manage maps](#manage-maps), [Manage time rules](#manage-time-rules) (the order of the rules, several slots in one rule), [Manage geolocated objects](#manage-geolocated-objects) and [Test a source](#test-a-source) before you save it.
- [Edits at the same time](#edits-at-the-same-time): what happens when two people save the same map.
- A whole configuration: [Export and import](#export-and-import), from the administration or from the console, and the [import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects) into an empty base.
- The backups of the configuration: [The "Sauvegardes" page](#the-sauvegardes-page).

## Access

The administration pages are under `/admin`. They are protected by one password, the password of the administrator.

The administration is enabled when the three conditions are true:

- `GEOLOC_CONFIG_STORAGE` is `database`.
- An encryption key is usable, in `GEOLOC_ENCRYPTION_KEY` or in the key file of the data directory (see [Encryption key](operations.md#encryption-key)).
- `ADMIN_PASSWORD_HASH` holds a bcrypt or argon2 hash (see [Generate the password hash](installation.md#generate-the-password-hash)), or, when it is empty, the base holds one in its table `administrator_password`.

Otherwise, every path under `/admin` answers 404, and the start logs what is missing (see [Not configured yet](installation.md#not-configured-yet)). In `database` mode, the one exception is the [setup page](#setup-page), `/admin/setup`, opened by the setup address of the logs. With a key in `GEOLOC_ENCRYPTION_KEY` and no hash, there is no exception: no setup address is written, and the setup page answers 404 too. In `json` mode, `ADMIN_PASSWORD_HASH` is ignored.

When the administration is enabled, an address under `/admin` that matches no page shows the page `Page introuvable` (status 404) with a link `Voir la liste des cartes`: an object or a backup that no longer exists, or a mistyped address. A visitor who is not logged in sees the login page first. A confirmation or error message waiting to be shown is not shown on this page: it stays for the next page. The address of an unknown map shows `Carte introuvable` instead (see [Manage maps](#manage-maps)). A disabled administration answers with the generic 404 page, which tells nothing about it.

`/admin` and every path under it never show a map, in both modes. A map named `admin` cannot be reached: rename it. Maps named `administrator` or `admin-fleet` are not affected.

In `database` mode, a value of `ADMIN_PASSWORD_HASH` that is not a complete hash stops the container at startup (see [The "$" in the hash](installation.md#the--in-the-hash)), and so does a hash of the base that is not one. An empty value does not stop the container: the hash of the base is used, and without one the administration is disabled.

### Setup page

The page `Configuration de l'administration`, at `/admin/setup`, sets what a `database` mode installation lacks: the encryption key, the administrator password, or both. It opens only from the setup address that the container writes in its logs at each start while the installation is not configured yet, and over HTTPS only. A key in `GEOLOC_ENCRYPTION_KEY` without a hash writes no address: the administration stays disabled until `ADMIN_PASSWORD_HASH` is set (see [Not configured yet](installation.md#not-configured-yet)). How to find this address, and what to do when it answers 404 or 403, is in [The setup address](installation.md#the-setup-address).

The page asks only what is missing:

- No key, and no encrypted data in the data volume: the page shows a key it generated, with `Copier la clé` and `Télécharger la clé` (a file `geoloc-map-encryption-key.txt`). Copy it outside the server, in a password manager for example, then check `J'ai copié la clé en lieu sûr`: the page refuses to save without it. Reloading the page shows the same key. After a restart of the container, the page offers another key: the key shown before was not saved.
- No key, but the base holds encrypted query parameters or `backups/` holds backups: the field `Clé de chiffrement` asks the key they were encrypted with. The key is saved only when it decrypts every encrypted value of the base, or, when the base holds none, at least one backup. Otherwise the page shows `Cette clé ne déchiffre pas les données déjà enregistrées.`
- No hash: the password, typed twice, 12 characters at least (`Le mot de passe doit compter au moins 12 caractères.`).
- No usable key, but the key file `encryption.key` exists: it cannot be read, its content is not a key, or it is a link to a missing file. The page never replaces it, since it can be the only copy of a key: it shows no form, and asks to fix or remove the file, then to reload the page. Nothing is saved until then, the password neither.

`Enregistrer la configuration` writes the key file first (see [Key file](operations.md#key-file)), then the hash in the base. When the page set the password, it opens `Cartes`, logged in, with `La configuration de l'administration est enregistrée.`: with an empty base, `Cartes` proposes the import of `GEOLOC_OBJECTS` (see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)). When it set the key only, the hash was already set: the login page shows `La clé de chiffrement est enregistrée. Connectez-vous avec le mot de passe de l'administration.` From then on, `/admin/setup` answers 404.

When the hash cannot be stored after the key was written, the page shows `La clé de chiffrement est enregistrée, mais pas le mot de passe.`, and asks the password only at the next try. When the key or the password was set elsewhere since the page was shown, in another browser or by hand, the page says so and shows only what is still missing. When another browser saved the whole setup first, this browser is sent to the login page, with a warning when the key it showed was not saved: `La clé de chiffrement affichée dans ce navigateur n'a pas été enregistrée : ne l'utilisez pas.`

The setup writes the line `Administration configured.` in the channel `admin_authentication` of the logs, level `INFO`, with `client_ip`, followed by `Administrator logged in.` when the page logs the administrator in (see [Login](#login)). A setup address that reaches the application over HTTP logs the warning `Administration setup: the setup address was opened over HTTP, so it is disabled.`, which also says to set `TRUSTED_PROXIES` behind a reverse proxy that handles HTTPS. A key file or a hash that cannot be written logs an error that starts with `Administration setup failed: `, and a key file that exists without a usable key an error that starts with `Administration setup refused: `.

## Login

The login page is `/admin/login`. It asks for the password only. Every other path under `/admin` redirects to the login page until the administrator is logged in. The `Déconnexion` button of the administration pages logs the administrator out. A page opened before the last login (logged out and in again from another tab) carries an expired logout form: its `Déconnexion` button keeps the session open and leads to `Cartes` with `Le formulaire a expiré. Rechargez la page et recommencez.`, where `Déconnexion` works. Opening the login page with an open session redirects to `Cartes`.

The `Afficher le mot de passe` button of the form shows the typed password as plain text, and shows it hidden again when pressed once more. The field goes back to hidden when the form is sent.

Every administration page has a title ending with `— geoloc-map` and a site icon. The product name at the left of the header links to `Cartes`.

The page shows the hint `Mot de passe perdu ? La personne qui a installé l'application peut le redéfinir.` There is no reset page: the password is the hash in `ADMIN_PASSWORD_HASH`, or the hash stored in the base when the variable is empty. A new one is set in `ADMIN_PASSWORD_HASH` with the steps of [Generate the password hash](installation.md#generate-the-password-hash): it is used instead of the stored hash.

- After 5 failed attempts from the same client IP address, the login page refuses that address until 15 minutes have passed since its first attempt. The page then shows `Trop de tentatives de connexion. Réessayez dans quelques minutes.` The limit applies per IP address, not to the account: attempts from another address cannot lock the administrator out. IPv6 addresses of the same /64 network count as one address.
- A request that does not come from the login page (no valid CSRF token) is refused and does not count as an attempt: another website cannot use up the attempts of the administrator through their browser.
- Behind a reverse proxy, every client has the IP address of the proxy unless `TRUSTED_PROXIES` is set (see [Behind a reverse proxy](operations.md#behind-a-reverse-proxy)).
- The session is stored in the container. Recreating the container (`up -d` after a change, a new image) logs the administrator out. A form saved after the session was lost is not saved: the login page shows `Votre session a expiré, vos dernières modifications n'ont pas été enregistrées.`, and the login returns to the page the form was on (taken from the `Referer` header, only when it is a page of the administration on the same address). The typed values are not restored: they are never kept in the browser. `Déconnexion` on a page whose session was lost leads to the login page without any message, and the login that follows leads to `Cartes`. A login page left open during the recreation shows `Le formulaire a expiré. Rechargez la page et recommencez.`: reload the page and log in again.
- The session cookie is `HttpOnly`, `SameSite=Lax` and always `Secure`. HTTPS is mandatory for `/admin`: a request that reaches the application over HTTP answers 403 with the page `Connexion sécurisée requise`, before any session starts, and the log (channel `admin_authentication`) gets a warning. The public maps do not use a session and are not concerned.
- The attempts and the locks of the login limiter are cleaned by the application: a lock file is removed when the lock is released, and the web server deletes the expired entries of every cache pool of the application (login limiter, position cache, ...) every 15 minutes. There is nothing to schedule, and the `scheduler` service is not needed.

Each login and each refused login writes one JSON line on the error output of the container (`docker compose logs php`), in the channel `admin_authentication`:

- `Administrator logged in.`, level `INFO`, with `client_ip`.
- `Administrator login refused.`, level `WARNING`, with `client_ip` and `reason` (for example `Invalid credentials.`, `Invalid CSRF token.` or `Too many failed login attempts, please try again in %minutes% minutes.`).

The password is never written in the logs.

## Manage maps

The home page of the administration, `/admin`, lists the maps in `database` mode, by name. Each row shows the name of the map with its public address, its schedule state in the column `Horaires` (`Ouverte`, `Fermée` or `Fermée manuellement`, computed when the page is displayed: the subtitle gives that time, `Horaires à 17h`, and asks to reload the page to refresh it, and a legend under it explains that `Ouverte` shows the geolocated objects on the public page, that `Fermée` shows `Carte fermée`, with the next reopening when one is known, and that `Fermée manuellement` is a map closed from the administration, whatever its time rules; see [Close a map](#close-a-map)), the state of its sources in the column `Sources` (`1 source en échec`, `Aucune position reçue`, `2 objets sans position`, `Positions reçues`, or `Aucun objet`; see [Source state](#source-state)), the number of geolocated objects and of time rules, a button `Modifier` that opens the `Réglages` tab of the map, a button `Copier le code d'intégration` that copies the iframe code to embed the map in a website (width `100%`, height `400`; the `Réglages` tab can change them, see below), and a link `Voir la carte` to its public page. The copy is also announced to screen readers (`Code d'intégration copié`), and the button keeps its width while it reads `Code copié`. When the browser refuses the copy, the code is shown and selected: copy it with Ctrl+C; the button widens to read `Sélectionné : copiez avec Ctrl+C`. Without any map, the page offers to create the first one, and to import the maps of `GEOLOC_OBJECTS` when it holds some (see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)).

The name of a map opens its pages. They share a header with the name, the badges `Horaires : ouverte`, `Horaires : fermée` or `Fermée manuellement` and `Sources : …`, the public address, the button `Fermer la carte` (`Rouvrir la carte` while the map is closed manually) and the copy button, and three tabs:

- `Réglages` (`/admin/maps/{mapName}/edit`): the settings of the map, described below, and its deletion.
- `Objets géolocalisés` (`/admin/maps/{mapName}/objects`): see [Manage geolocated objects](#manage-geolocated-objects).
- `Règles horaires` (`/admin/maps/{mapName}/time-rules`): see [Manage time rules](#manage-time-rules).

The addresses of these pages carry the name of the map, like its public address and in the same case: `/admin/maps/fleet/edit`. They stay the same after an import or a restore that keeps the map. An address whose name matches no map, in this case, shows the page `Carte introuvable` (status 404) with a link `Voir la liste des cartes`: an address saved before this version, which carried a number (`/admin/maps/3/edit`), the address of a renamed or deleted map, or `/admin/maps/Fleet/edit` for the map `fleet`. A number opens a map only when a map has that number as its name.

A map whose name contains `/` or is `.` or `..`, which only a base filled outside the administration can hold, has neither an address in the administration nor a public address: a browser resolves `.` and `..` in an address before sending it. The list shows `Adresse indisponible` and no `Modifier` button, with `Modification impossible : le nom contient « / » ou vaut « . » ou « .. ». Corrigez-le dans un export, puis importez ce fichier.`

A map imported from `GEOLOC_OBJECTS` with a name that the form refuses, such as `my car` or `Admin`, keeps the public address that the `json` mode served, and its pages in the administration. Its `Réglages` tab refuses to save until the map is renamed (see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)).

The tabs show the number of objects and of time rules. Creating a map opens its `Objets géolocalisés` tab, to add its objects; saving its settings stays on `Réglages`. A form that has changes not saved yet shows `Modifications non enregistrées` next to its save button, which stays at the bottom of the screen. On the `Réglages` and `Règles horaires` tabs, a button `Annuler les modifications` appears with that mention (it is not there before the first change) and reloads the page without asking: its label already says that the changes are dropped. Opened in a new tab (Ctrl+click, Cmd+click, Shift+click or middle click), it leaves the current tab, its changes and the mention as they are. The creation of a map and the form of an object keep `Annuler`, which goes back to the list. Leaving such a form through a link or a tab asks `Quitter sans enregistrer ?`; closing or reloading the browser tab asks too, with the confirmation of the browser. The Back and Forward buttons of the browser are not covered: they can leave without asking. When the browser shows the page again after Back, or after a reload in Firefox, with values that differ from the saved ones, the page shows `Modifications non enregistrées` as after an edit; on `Règles horaires`, the sentence, the grid and the frame disappear as well. Confirming `Supprimer la carte` in its window does not ask either: the changes are deleted with the map. Saving never asks, and the green confirmation of a previous save disappears at the first change. `Ctrl+S` (`Cmd+S` on a Mac) saves the form of the page like its save button, on the `Réglages`, `Objets géolocalisés` (object form) and `Règles horaires` pages; on a page without a save button, the browser keeps its own behaviour. While a confirmation window is open, `Ctrl+S` does nothing.

The create page and the `Réglages` tab change the settings of a map: name of the map, default latitude and longitude, default zoom level, refresh interval, duration of the last known position and custom message. A new map starts on the center of metropolitan France (latitude 46.6, longitude 2.4, zoom level 12), so it can be created with its name alone. The section `Vue de départ` explains that the default view is what the public map shows when it opens, and as long as no object has a position (closed map, unavailable source); as soon as an object is located, the map frames it, without zooming closer than the default zoom level. A map shows the default view, with the latitude, the longitude and the zoom level on its right (below it on a narrow screen): moving and zooming the map fills them, and typing them moves it. Pasting a pair such as `48.8566, 2.3522` into the latitude or the longitude field fills both. Its tiles come from OpenStreetMap, like the public page. If the map cannot load, the fields stay usable. A field that can stay empty is marked `(facultatif)`. Every value is checked when the form is sent:

| Field | Rule |
|-------|------|
| Map name (`Nom de la carte`) | 1 to 255 characters among letters, digits, `_` and `-`. It is part of the public address. `admin` (in any case) and any name starting with `_` are refused. Two names that differ only by case (`fleet` and `Fleet`) are the same name. |
| Latitude | A number from -90 to 90. |
| Longitude | A number from -180 to 180. |
| Zoom level | A whole number from 0 to 19. |
| Refresh interval | A whole number of seconds from 1 to 86400. It is stored in milliseconds, as `refresh_interval` of `GEOLOC_OBJECTS`. |
| Show the last known position for | A whole number of minutes from 0 to 10080 (7 days). It is stored in seconds, as `last_known_position_max_age` of `GEOLOC_OBJECTS`. `0` removes the marker of an object at the first failure of its source. |
| Custom message | 500 characters at most. The help under the field names the two cases where it appears on the public page: the map is open but no object has a position (it replaces `Aucune donnée de géolocalisation`, shown when the field is empty), and the map is closed (it is shown under `Carte fermée, réouverture lundi à 8h`). |

A map imported with a refresh interval that is not a whole number of seconds (for example 1500 ms) is shown rounded up (2 s) in the edit form, with the stored value named under the field. A duration of the last known position that is not a whole number of minutes (for example 90 s) is shown rounded up the same way: `Valeur enregistrée : 90 s, affichée arrondie à 2 min. Elle sera enregistrée à 2 min si vous validez.` Nothing changes until the form is saved, and rounding up never polls the source faster than configured.

The `Réglages` tab of an existing map also has a section `Intégration`, below the form, to choose the size of the iframe: the width, `100 %` (default) or a number of pixels, and the height in pixels (default 400). The field `Code d'intégration` follows these values as they are typed, and its button copies it. A value that is empty or not a positive whole number keeps the default. These values are not saved and are not part of the form: the button `Copier le code d'intégration` of the list and of the header of the map always copies the default size.

Open map pages follow a saved change at their next refresh, except the default center, zoom level and refresh interval, which apply when the page is reloaded.

Renaming a map changes its public address: `/old_name` answers 404 and the iframes that use it show an error. Its addresses in the administration change too: `/admin/maps/old_name/edit` shows `Carte introuvable`, so update a bookmark of it. As soon as the name differs from the saved one, the form shows `Renommer la carte change son adresse publique : /old_name ne répondra plus et les iframes qui l'utilisent cesseront de fonctionner. Son adresse dans l'administration change aussi.` and refuses a new name until the box confirming the rename is checked.

`Supprimer la carte`, at the bottom of the `Réglages` tab, opens a confirmation window, without leaving the page (the page `/admin/maps/{mapName}/delete` shows the same content and still answers). It gives the number of objects and time rules deleted with it (`La suppression efface aussi son contenu : 1 objet géolocalisé et 2 règles horaires.`) and the warning that the public address stops working, including on the sites where the map is embedded. The deletion needs that window and its button `Supprimer la carte`: a request without its token is refused and deletes nothing. Its public address answers 404 at once.

Just before the deletion, the current configuration is saved in an `Avant suppression` backup, and the message names it: `La carte « fleet » a été supprimée. L'état précédent est dans la sauvegarde « Avant suppression » du …`. When the newest backup already holds this configuration, no file is written and the message names that backup, for example `« Modification »`. To get the map back, restore that backup on the page `Sauvegardes` (see [Restore](operations.md#restore)): the restore replaces the whole configuration, so the changes saved since the deletion are lost too. The deletion is never refused because of this backup:

- When an object cannot be decrypted (see [Wrong key](operations.md#wrong-key)), no backup is written, and the page shows `Aucune sauvegarde de l'état précédent : des objets ne peuvent pas être déchiffrés (…).`
- When the backup cannot be written (full disk, permissions, lock file), the page shows `Aucune sauvegarde de l'état précédent : elle n'a pas pu être écrite.`

### Close a map

`Fermer la carte`, in the header of the three tabs of a map, closes it by hand, for example while a vehicle fleet is stopped for a few days, without touching its time rules. It opens a confirmation window, without leaving the page (the page `/admin/maps/{mapName}/close` shows the same content and still answers). The window says `La page publique affiche « Carte fermée » et ne montre plus les objets géolocalisés, quelles que soient les règles horaires. Les pages déjà ouvertes suivent à leur prochain rafraîchissement.`

The fieldset `Réouverture automatique (facultatif)` has two optional fields, `Date` (for example `15/12/2026`) and `Heure` (for example `8h30`), read like the dates and the times of the time rules in the time zone of the application:

| Entry | Result |
|-------|--------|
| Both fields empty | The map stays closed until `Rouvrir la carte`. |
| A date and a time | The map opens again at that moment. |
| A time alone | The date is today. |
| A time repeated when the clocks go back | The first one still to come: 2h30 on 25/10/2026 is the 2h30 before the change, like a time rule, and the 2h30 after the change once the first one is past. |
| A date alone | Refused: `Saisissez aussi l'heure de réouverture.` |

The reopening must be in the future. A refused entry shows the page `Fermer la carte « fleet » ?` again, with status 422, the typed values and the message under the field concerned:

| Entry | Message |
|-------|---------|
| A date that is not `JJ/MM/AAAA` | `Saisissez une date comme 15/12/2026.` |
| A date that does not exist | `Le 31/02/2027 n'existe pas.` |
| A time that cannot be read | `Saisissez une heure comme 8h, 8h30 ou 08:30.` |
| A time skipped when the clocks go forward | `L'heure 2h30 n'existe pas le 29/03/2026 (changement d'heure).` |
| A moment that is not after the current one | `Choisissez une réouverture à venir.` |

A closed map shows `Fermée manuellement` in the column `Horaires` of the list and in its header, instead of the state computed from its time rules, and shows `Rouvrir la carte` in place of `Fermer la carte`. The closure takes priority over every time rule: the rules are not read while it lasts. Its confirmation names the end, for example `La carte « fleet » est fermée jusqu'à réouverture.` or `La carte « fleet » est fermée jusqu'au mardi à 8h.` (`jusqu'à 18h aujourd'hui` when the end is today, and the date is added from 7 days on, as in the sentence of the `Règles horaires` tab). Closing again a map that is already closed replaces the end.

The public page shows `Carte fermée`, then `Carte fermée, réouverture mardi à 8h` when the end is known, with the custom message of the map under it. The reopening shown is the first moment the map is open again: the end of the closure when the time rules are open then, otherwise the next opening of the time rules after that end. Open pages follow the closure at their next refresh.

`Rouvrir la carte` opens a window `Rouvrir la carte « fleet » ?` (the page `/admin/maps/{mapName}/reopen` shows the same content and still answers) that says `La carte suit de nouveau ses règles horaires dès maintenant.` Its confirmation says `La carte « fleet » est rouverte : elle suit de nouveau ses règles horaires.` Both actions come back to the tab they were started from, and need the token of their window: a request without it is refused and changes nothing.

There is no scheduled task: the end is compared with the current time each time the state of the map is needed, so a closure with an end stops by itself when the end is reached. The closure stays stored after its end, ignored, until the map is closed again or reopened.

The closure is an operating state, not a setting of the map:

- It is not part of the export, of the import, of the backups or of the format `GEOLOC_OBJECTS`, and closing or reopening a map writes no backup and does not change its modification date.
- An import or a restore keeps the closure of every map that has exactly the same name, in the same case, in the file: the import neither closes nor reopens a map. A map missing from the file loses its closure with the map.
- Renaming a map keeps its closure, and deleting a map deletes it.
- It exists in `database` mode only: in `json` mode the closures are not read and the maps follow their time rules.
- Confirming `Fermer la carte` or `Rouvrir la carte` does not ask about the changes not saved yet on the `Réglages` and `Règles horaires` tabs, like `Supprimer la carte`: they are dropped.

## Manage time rules

The time rules of a map decide when it shows its objects. The `Règles horaires` tab of a map, `/admin/maps/{mapName}/time-rules`, edits them. It is the same data as `time_ranges` of `GEOLOC_OBJECTS`.

A map without rule is always open. A rule is read in two steps, as the panel `Comment les règles s'appliquent` next to the rules says. The day chooses the rule: the rules are read one by one, from the first to the last, by priority, and the reading stops at the first rule that has the current day among its days. The time then decides in that rule only: the map is open during its slots and closed outside them, even when a rule further down would open it. When no rule has the current day, the map is closed. For example, with `Lundi : 8h à 12h` in priority 1 and `Lundi : 14h à 18h` in priority 2, the map is closed on Monday at 15h, since rule 2 is never read. Put the exceptions first. For example, place `Jours fériés : fermé` before `Du lundi au vendredi`: otherwise a public holiday that falls on a Wednesday follows the Wednesday hours. The arrows next to a rule (`Monter` and `Descendre` for a screen reader) change its priority, `Ajouter une règle` and `Supprimer la règle` add and remove one. `Supprimer la règle` leaves a `Règle supprimée` line at the place of the rule, with a `Rétablir` button that puts the rule back with its values; the line stays until the page is left. Nothing is saved before `Enregistrer les règles horaires`.

Each saved rule is shown as one line with its priority and its summary. `Modifier` opens its form below the line, `Replier` or `Terminé` closes it again; a new rule, and every rule after a refused save, opens with its form. Closing a form keeps what was typed in it. The form of a rule asks for its mode first (`Mode`), then its days, then its slots when the mode is `Créneaux horaires`. The public holidays and the dates of a rule are under `Jours fériés et dates particulières`, open when the rule has some.

Next to `Ajouter une règle`, three models add a rule already filled, to check before saving:

- `Jours fériés fermés`: all public holidays, `Fermé toute la journée`, placed first.
- `Heures de bureau`: Monday to Friday, `9h` to `12h` and `14h` to `18h`, placed last.
- `Ouvert tous les jours`: the seven days, `Ouvert toute la journée`, placed last.

The hours are read in the time zone of the application, shown at the top of the page. A rule has days and a mode.

Days of a rule (at least one, of any kind, in any combination):

| Kind | Entry | Example |
|------|-------|---------|
| Weekdays | Checkboxes `Lundi` to `Dimanche`, and three shortcuts | `Lundi`, `Mardi` |
| All public holidays | Checkbox `Tous les jours fériés`, a shortcut that checks the 11 holidays | `french_holidays` |
| Specific public holidays | Checkboxes, one per French holiday (including Easter Monday, Ascension and Whit Monday, whose date changes each year) | `easter_monday` |
| Dates | One entry `Dates`, shown as removable tags: `JJ/MM` for a date that comes back every year, `JJ/MM/AAAA` for one date only | `24/12` (each year), `24/12/2025` (once) |

The shortcuts above the weekdays are `Du lundi au vendredi`, `Week-end` and `Tous les jours`. A shortcut replaces the selection of the weekdays (it does not add to it) and leaves the public holidays and the dates alone. The shortcut that matches the selection is shown active; clicking an active shortcut unchecks its days. Like a click on a weekday, a shortcut updates the summary of the rule and the `Modifications non enregistrées` mention.

`Dates` lists the dates as tags: `24/12 · chaque année` for a date without a year, `24/12/2025` for a full date, and `24/12/2025 · passée` once that day is behind (read from the date of the browser). `Ajouter une date` opens a field: `Ajouter` or the Enter key adds the date, Escape closes and empties the field, and the field is refused with a message under it when the text is not a date (`Saisissez une date comme 24/12 ou 24/12/2025.`), when the date does not exist (`Le 30/02 n'existe pas.`) or when it is already in the list (`Le 24/12 est déjà dans la liste.`). The cross of a tag removes the date and moves the focus to the next tag, or to `Ajouter une date`. Adding or removing a date updates the summary of the rule and the `Modifications non enregistrées` mention. Typing in the field shows the mention too: a date typed and not added yet is added when the rules are saved, and when it would be refused, nothing is saved and the field shows the message. Without JavaScript, `Dates` is one text field with the dates separated by commas.

`Tous les jours fériés` checks the 11 holidays, and unchecking it unchecks them. Unchecking one holiday unchecks `Tous les jours fériés` (shown half checked while some holidays remain checked), and checking the 11th one checks it. A rule stored as `french_holidays` is shown with `Tous les jours fériés` and the 11 holidays checked.

Modes of a rule:

- `Créneaux horaires`: the map is open during the slots of the rule, each with a start and an end, and closed the rest of the day. A rule has several slots to leave a break, for example `8h` to `12h` and `14h` to `18h`.
- `Ouvert toute la journée`: the map is open 24 hours on these days.
- `Fermé toute la journée`: the map is closed on these days.

Each rule shows its summary (for example `Du lundi au vendredi : 8h à 12h et 14h à 18h`) when the page is displayed. A rule added or changed on the page shows its summary computed on the page, next to `Non enregistrée`, until the rules are saved. A rule without a day, or in `Créneaux horaires` mode without a complete slot, shows `Règle de priorité 2` since there is nothing to summarize yet. The summaries of the other rules stay. The times are rewritten in the French format when the field is left (`08:30` becomes `8h30`, `0830` becomes `8h30`, `8:00` becomes `8h`); a value that cannot be read stays as typed and is refused when the rules are saved. A rule that no day can reach, because the rules above it already cover all its days, shows `Cette règle ne s'appliquera jamais`. It is a warning: the rules are saved anyway.

Above the rules, a sentence gives the state of the map when the page is displayed: `Actuellement ouverte` or `fermée`, the rule that decides it (`règle n° 2`, the same number as `Priorité 2`) or the reason there is none, then the next change, searched within one year (`Prochaine ouverture : lundi à 8h.`). A closing is shown with the last open minute (`Prochaine fermeture : aujourd'hui après 18h.`), since the end of a slot is included. The sentence is not updated while the page stays open: like the warnings `Cette règle ne s'appliquera jamais`, it disappears as soon as the rules are changed on the page, until they are saved. It is not shown after a refused save.

While the map is closed by hand (see [Close a map](#close-a-map)), the sentence gives that state instead, with the end of the closure: `Actuellement fermée manuellement, jusqu'à réouverture.`, `Actuellement fermée manuellement, jusqu'à 18h aujourd'hui.`, `Actuellement fermée manuellement, jusqu'au mardi à 8h.` or `Actuellement fermée manuellement, jusqu'au mardi 22/12/2026 à 8h.`

Under the sentence, `Semaine du lundi 14/12` is a read-only grid of the current week, from Monday to Sunday. On Sunday, it already shows the next week, since only today is left in the current one. `‹ Semaine précédente` and `Semaine suivante ›` move one week, `Cette semaine` comes back to the current week, and `Semaine du jour` shows the week of any chosen day, from one year before to one year after the current week. The shown week is part of the address (`?week=2026-12-21`), so it can be bookmarked; a date that does not exist or falls outside that year shows the current week. Each day is a column headed by its date (`lun. 14/12`), on a scale from `0h` to `24h`. A green block is an open period, and the times of the periods are written under the column (`9h à 12h`); a closed day has no block and reads `fermé`, and a day open all day has one block from top to bottom. A day decided by a public holiday or a date of a rule carries a mark, for example `Noël, règle 1`: the holiday or the date, and the rule that decides the day. The grid recalls the time zone, and comes from the same calculation as the sentence above and the public page. On a screen narrower than 1024 pixels, the grid turns: each day is a row, the hours run from left to right, and the times are written under the row; the week buttons show only `‹` and `›`. A screen reader reads one line per day instead of the grid (`lundi 14/12 : 8h à 12h et 14h à 18h`, `samedi 19/12 : fermé`, `dimanche 20/12 : ouvert toute la journée`). While the map is closed by hand, the grid still shows the time rules and says so above it.

Under the grid, `Prochaines exceptions` lists the next days that a public holiday or a date of a rule concerns, today included, over the next 12 months and at most 10 lines. Each line gives the result of the rules for that day and the rule that decides it, for example `ven. 25/12, Noël : fermé (règle 1)`. When `Jours fériés : fermé` is placed under `Du lundi au vendredi : 8h à 18h`, the weekday rule decides first, and the line reads `ven. 25/12, Noël : 8h à 18h (règle 1)`: the frame shows what the visitor gets, which tells that the holiday rule must go first. A fixed month day and a holiday on the same day give one line, named by the holiday. The frame is not shown when no rule cites a holiday or a date.

Like the sentence, the grid and the frame disappear as soon as the rules are changed on the page, until they are saved, and they are not shown after a refused save.

Every value is checked when the form is sent. Nothing is saved while one rule is refused, and the message appears in the rule concerned:

| Value | Rule |
|-------|------|
| Days | At least one day per rule. |
| Slots | At least one slot in `Créneaux horaires` mode, each with a start and an end. |
| Times | From `0h` to `23h59`. `8`, `8h`, `8h30`, `8:00`, `08:30` and `0830` are accepted, shown as `8h` or `8h30`, and stored as `HH:MM` (`08:00`, `08:30`). |
| Slot | The start is before the end. A slot cannot cross midnight: for a night from `22h` to `6h`, enter two slots, `22h` to `23h59` and `0h` to `6h`. A slot that ends at `0h` is refused: enter `23h59` as its end. A slot from `23h59` to `0h` is refused as empty, and a slot that starts at `23h59` and crosses midnight is refused with the advice to start it at `0h`. |
| Slots of a rule | No overlap. The start and the end are included: `8h` to `12h` and `12h` to `18h` overlap. |
| Dates without a year | The date exists. `29/02` is accepted and applies each 29 February; `30/02` is refused. |
| Dates with a year | The date exists in that year: `29/02/2025` is refused. |

The dates are saved in the pivot format of `GEOLOC_OBJECTS`: `MM-JJ` for a fixed month day (`05-01`) and `AAAA-MM-JJ` for a full date (`2025-12-24`). A date entered in that order in the form is refused. The same date twice is saved once, and the dates are saved fixed month days first, then full dates, each in chronological order, whatever the order they were entered in.

Saving replaces all the rules of the map, and the geolocated objects are not touched. The days of a rule are saved in a fixed form and order: weekdays from Monday to Sunday, then `french_holidays` alone when `Tous les jours fériés` is checked or when the 11 holidays are, otherwise the checked holidays, then the dates (fixed month days first, then full dates). A rule imported as `monday` or ` LABOR_DAY` is saved as `Monday` or `labor_day`, with the same meaning.

When two people edit the rules of a map at the same time, the first save wins. The second save is refused with the message "La carte a été modifiée entre-temps": reload the page to see the saved rules, then enter the changes again. The `Règles horaires` and `Réglages` tabs give the same refusal when the whole map was replaced since the page was opened: by an import, by the restore of a backup, or by a deletion followed by a new map of the same name. A new object entered in a page opened before the replacement is added to the new map: it overwrites nothing. Two people who edit the `Réglages` of a map at the same time are not warned: the last save wins.

A rule imported with a slot that crosses midnight (for example `22:00` to `06:00` in the file, shown as `22h` to `6h`) is shown as it is, but saving it is refused until it is split into two slots. Open map pages follow a saved change at their next refresh.

## Manage geolocated objects

The `Objets géolocalisés` tab of a map, `/admin/maps/{mapName}/objects`, lists its geolocated objects, in order. `Ajouter un objet` opens the creation page; `Modifier` next to an object opens its edit page, and `Supprimer` opens a confirmation window (the page `/admin/maps/{mapName}/objects/{objectId}/delete` shows the same content and still answers). Saving or deleting an object comes back to this list. It is the same data as `objects` of `GEOLOC_OBJECTS`. A new object goes last. The order of the list is kept in the export, but it has no effect on the public page, and it cannot be changed in the administration. Under the name of each object, the list shows its source type (`Source HTTP` or `Simulation`) and its source state, described in [Source state](#source-state).

The pages of an object carry its identifier after the name of the map, for example `/admin/maps/fleet/objects/12/edit`, since the name of an object can hold any character. This identifier changes at each import and restore: an address of an object page saved before then shows `Page introuvable`. Open the object again from the list.

Each page reads only the object it works on. An object whose parameters cannot be decrypted (see [Wrong key](operations.md#wrong-key)) stays listed: its edit page redirects to the list of objects with an error, and it can still be deleted.

Fields of an object:

| Field | Rule |
|-------|------|
| Name | 1 to 255 characters. Two objects of the same map cannot have the same name, in any case (`Truck` and `truck` are the same name). The same name is accepted in two different maps. |
| Source type | `Source HTTP` reads the position from an API. `Simulation` generates fake positions around the center of the map (`enable_sandbox` of `GEOLOC_OBJECTS`). |
| URL | `Source HTTP` only. An absolute address in `http` or `https`: a relative address, `//host` and any other scheme are refused. A host without a dot, such as `http://gps-box/position` on a local network, is accepted. It is stored in clear: never put a secret in it. |
| Query parameters | `Source HTTP` only. Rows of key and value, sent in the query string, kept in order. A key cannot be empty or used twice. Stored encrypted. |
| Latitude path and longitude path | `Source HTTP` only, required. See [Coordinate paths](configuration.md#coordinate-paths). |

In `Simulation`, the HTTP fields are hidden and not checked, and they are kept as typed: switching back to `Source HTTP` shows them again. Only the query parameters are tidied: a row without key is dropped, and of two rows with the same key, the value of the last one is kept.

The value of a query parameter whose key contains `key`, `token`, `secret`, `password` or `auth` (in any case: `ApiKey`, `access_token`, and also `author`) is never sent back to the browser, nor is an imported value that holds such a key at any depth (`{"filters": {"api_key": "..."}}`). It is shown as a masked field with the placeholder `valeur enregistrée`, and an empty field keeps the stored value. Typing a value replaces it. A new secret parameter of a `Source HTTP` needs a value. When the form is refused for another field, a typed secret is not shown again either: the row asks to type it again. Keep your own copy of a secret: the administration never shows it again. Renaming a secret key to a key that does not look like a secret requires typing the value again, since it would be shown in clear next time.

A value imported as a number, a boolean or a list is shown as its JSON text. Saving the form without touching it keeps the imported value as it was; editing it stores the new text as a string.

Open map pages follow a saved change at their next refresh. Deleting an object shows a confirmation window, and the deletion needs it: a request without its token is refused and deletes nothing. Its marker disappears from open pages at their next refresh.

### Source state

The administration shows, for each object, the last position its source gave to the public page, or the failure of its source, and for each map a summary of its objects. The state comes from the visits of the public page: nothing is called when the administration is displayed, and an object nobody has displayed yet reads `Aucune position reçue`.

An open page keeps its states up to date. The durations (`il y a 3 min`) advance in the browser, and every 30 seconds, while the tab is visible, the page reads the states again from the position cache and replaces them: the map list, the header of a map, and on its object list the state of each object. Nothing is reloaded and no source is called. This request also keeps the administration session open as long as such a page stays visible. When the session is lost, it gets the login page and the next one asks again, so the states come back after a login from another tab; it is never the page shown after the login. The page itself says it: `L'état des sources vient des visites de la page publique : sans visite, il n'évolue pas.` A state therefore changes only after a visit of the public page, then within 30 seconds on the open pages.

| State of an object | Meaning |
|--------------------|---------|
| `Aucune position reçue` | The public page has not reached this source yet, or its state was cleared. |
| `Position reçue il y a 3 min` | The last call to the source gave a position. A `Simulation` object receives one at each refresh. The date advances at most once a minute, so a source reached at each refresh reads `moins d'une minute` or `1 min`. |
| `Injoignable depuis 12 min` | The calls to the source fail since that long. The cause is one of: `Injoignable`, `Statut HTTP 401` (the status code of the response), `Réponse illisible`, `Coordonnée introuvable dans la réponse`, `Coordonnée invalide` or `Erreur inattendue`. When a position had been received before, `dernière position il y a 2 h` follows. |

On the map list and in the map header, `Sources` reads `1 source en échec` or `N sources en échec` as soon as one source fails, then `Aucune position reçue` when no object received a position, `N objets sans position` when some did not, and `Positions reçues` when all did. It is separate from `Horaires`: a closed map can have working sources.

The states are kept 7 days, in the position cache, so they are not part of the export or of the backups, and they disappear when that cache is emptied. A state belongs to the source of an object, not to its name: changing the URL, the query parameters, a coordinate path or the type (`Simulation` or `Source HTTP`) of an object clears its state, which reads `Aucune position reçue` until the next visit of the public page. Renaming an object or a map, or saving an object without changing its source, keeps its state. Deleting an object then creating one under the same name starts with no state. An import or a backup restore clears every state, even of an object the file leaves unchanged. A visit of the public page that was already calling a source when it was changed does not show its answer. A state is never shown with the URL or the query parameters of the source: `Tester la source` gives the detail of a failure.

### Test a source

In the form of a `Source HTTP` object, `Tester la source`, in the panel next to the fields, calls the source with the values as typed, before anything is saved, and shows the result under the button. The test reads the same way as the public page (same URL, query parameters and coordinate paths), but it answers within 5 seconds at most, follows at most 3 redirects, and never reads or writes the position cache: it always calls the source. A secret parameter left empty uses its stored value; a value typed in the field is used instead. The name, the uniqueness of the name and the rows of the query parameters are not checked by a test, only the URL and the two paths, with the same messages as when the form is saved.

On success, the result shows the HTTP status, the duration, the latitude and the longitude read from the response, a link to see the point on OpenStreetMap, and the URL called. The response itself is never shown, only the names of the keys at the level where a path fails and the two values read. When the source sends back the value of a secret parameter in its response, that value reads `[masqué]` there too.

Otherwise, the result gives the cause:

| Message | Cause and hint |
|---------|----------------|
| `La source est injoignable` | Host not found, connection refused or no answer within 5 seconds; the message gives the time spent before giving up. Check the address, and that it can be reached from the server that hosts geoloc-map, not only from your browser. |
| `Le certificat TLS de la source n'a pas pu être vérifié` | Often a server that does not send its full certificate chain. See `frankenphp/trusted-ca-certificates/README.md`. |
| `La source a répondu avec le statut HTTP 404` | Any HTTP error status. After a `401` or a `403`, the message adds `Vérifiez la clé d'API.` |
| `La réponse de la source est vide` | The source answered without any content, for example with a status `204`. The status and the content type received are shown. |
| `La réponse n'est pas du JSON` | Shows the content type received (`aucun` when the response has none), for example `text/html` for a login page. |
| `La réponse est du JSON, mais ni un objet ni une liste` | The response is a single JSON value (`null`, a text, a number, `true` or `false`): no position can be read in it. |
| `Le segment « lat » du chemin de la latitude … est introuvable` | A segment of the path does not exist. The message lists the keys present at that level, or says that the value before it is neither an object nor a list. |
| `La latitude reçue n'est pas un nombre` | The path leads to a value that is not numeric. The value is shown, cut at 100 characters. The same applies to the longitude. |
| `Coordonnée hors plage` | The path leads to a number that is not a position: a latitude outside -90 to 90, a longitude outside -180 to 180, or an infinite value (shown as `INF`, for example for `1e999`). The value is shown. |

A `Simulation` object has no source: the test is refused. The test is also refused, with the reason shown, when the form has expired (reload the page) or when the stored parameters of the object cannot be decrypted (see [Wrong key](operations.md#wrong-key)). When the test cannot be run at all, for example because the object or its map was deleted in another tab, the result reads `Le test n'a pas pu aboutir (statut 404). Rechargez la page.`

A test is limited to 10 per minute for the administrator account. The eleventh answers `Trop de tests en une minute. Réessayez dans N secondes.` and does not call the source.

Each test writes one JSON line on the error output of the container (`docker compose logs php`), in the channel `admin_source_test`, level `INFO`: `Geolocation source test of object "Truck" on map "my_car": success`, or the cause (`unreachable`, `tls_certificate`, `http_status`, `empty_body`, `not_json`, `json_neither_object_nor_list`, `coordinate_path_not_found`, `non_numeric_value`, `coordinate_out_of_range`), with the URL called, the HTTP status and the duration. The values of secret parameters, and every query string written in the URL of the source, are replaced by `[masqué]` or `[redacted]` in the result and in the logs, whose lines never carry the message of an error either. A user name and a password written in the URL (`https://user:password@host/…`) are sent to the source as basic authentication and read `[redacted]@` in the result and in the logs, including the lines the public page writes when a source fails.

## Edits at the same time

The administration has one administrator account, so edits made at the same time on the settings of a map or on its geolocated objects are not managed: the last save wins, and its values replace the earlier ones without a warning. Reload a page that has been open for a while before you edit it.

These operations keep a protection:

- The [time rules](#manage-time-rules) of a map: the first save wins, and the second is refused.
- The [import](#import): the confirmation is refused when the configuration changed since the upload.
- The [import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects): the confirmation is refused when `GEOLOC_OBJECTS` or the configuration changed since the preview.
- The [restore](operations.md#restore) of a backup: it is refused when the configuration changed since its preview.

## Export and import

The page `/admin/configuration`, `Export et import` in the menu, exports the configuration as a JSON file and imports one. The file has the format of `GEOLOC_OBJECTS`: an export can be used as `GEOLOC_OBJECTS` in `json` mode, to go back to the file mode at any time, or to fill the base of another instance.

### Export

`Exporter` downloads `geoloc-map-configuration-YYYYMMDD-HHMMSS.json`, with every map, its time rules and its objects. A time rule with one slot is written with `startTime` and `endTime`, a rule with several slots with `timeSlots`.

The file holds the query parameters in clear, API keys and tokens included: this is what makes it usable as is. The page recalls it before the download. Treat the file like the key:

- Keep it readable by you only (`chmod 600`), out of shared folders, in a place as safe as the key.
- Delete it once used.

The export is refused when an object cannot be decrypted (see [Wrong key](operations.md#wrong-key)): the page names each map and object concerned, and nothing is downloaded. A file without these objects would delete them at the next import. Fix `GEOLOC_ENCRYPTION_KEY` first.

An export of a base filled by an earlier version can hold values that the import now refuses, such as a slot that ends at `24:00`. Importing that file again shows them: correct them in the file, or in the administration before exporting again.

The export of a base that holds a value stored as the `json` mode served it (a refresh interval of 1500 ms, a map named `my car`, see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)) is refused by the import of this page, like any file. It is restored with `Restaurer depuis un fichier` of the page `Sauvegardes`, which accepts these values with a warning (see [the values a restore keeps](operations.md#values-a-restore-keeps)), or imported once these values are corrected in the administration.

The export is indented and writes every setting, default values included, so it can be larger than the file it came from. An export larger than 1 MB cannot be uploaded in the administration: import it with `app:configuration:import` (see [From the console](#from-the-console)).

### Import

The import replaces the whole configuration with the maps of the file. It never merges: a stored map that is not in the file is deleted, with its objects and time rules. An empty base also proposes the maps of `GEOLOC_OBJECTS`, with an import that does not refuse what the `json` mode served (see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)).

1. Choose a JSON file, 1 MB at most (import a larger file [from the console](#from-the-console)), and click `Voir l'aperçu`. The file is checked with the rules of [Values that refuse the import](configuration.md#values-that-refuse-the-import). A refused file shows every error, with its place in the file (see [Messages of the import](configuration.md#messages-of-the-import)), and nothing is kept.
2. The preview lists the maps by name: the deleted maps first, then the added maps, then the modified maps, and the number of unchanged maps. A map of the file matches a stored map with exactly the same name, in the same case, since the name is the public address: a map renamed in the file reads as one map deleted and one added. The warnings of [Values imported with a warning](configuration.md#values-imported-with-a-warning) follow.
3. `Remplacer la configuration` saves the current configuration in an `Avant import` backup, then replaces the configuration in one transaction. When anything fails, nothing is changed. `Annuler` forgets the file. Like every confirmation of the administration, the page puts `Annuler` before the action, on the right. A file identical to the current configuration offers nothing to replace: the page says so, still lists the warnings of the file, and has a single `Retour` button, which forgets the file.

Under each modified map, the preview says what changes:

| Change | Example |
|--------|---------|
| A setting, with the stored value and the value of the file | `niveau de zoom par défaut : 12 → 14`, `intervalle de rafraîchissement : 10 secondes → 30 secondes`, `dernière position connue affichée pendant : 60 minutes → 5 minutes`; also `latitude du centre par défaut` and `longitude du centre par défaut` |
| The custom message, never its text | `message personnalisé ajouté`, `modifié` or `retiré` |
| The time rules, counted | `1 règle horaire ajoutée`, `2 règles horaires retirées`, `ordre des règles horaires modifié`. A changed rule reads as one rule removed and one added. |
| An object, by name | `objet « Truck » ajouté`, `objet « Truck » retiré`, `ordre des objets modifié` |
| A field of an object | `objet « Truck » : URL modifiée, paramètre « api_key » modifié`; also `chemin de la latitude modifié`, `chemin de la longitude modifié`, `type de source modifié`, `paramètre « … » ajouté` or `retiré`, `ordre des paramètres modifié` |
| Anything else | `autre modification` |

The value of a URL or of a query parameter is never shown, only the key of the parameter: the preview never shows a secret. A stored map with an object that cannot be decrypted cannot be compared: it counts as modified, without these lines, with a remark.

After the import:

- The public address of a map kept in the file does not change. A deleted map answers 404 at once. Open map pages follow the new configuration at their next refresh.
- Every map, time rule and object gets a new identifier, and the creation dates start again. The pages of a map keep their address, which carries its name: reload a page left open on a map of the file before you save it, since its form still shows the values from before the import. A page left open on a deleted map shows `Carte introuvable`, and a page left open on an object shows `Page introuvable`, since the address of an object carries its identifier: go back to the list.
- The message names the backup that holds the configuration before the import: `La configuration importée a remplacé la configuration précédente : 2 cartes. L'état précédent est dans la sauvegarde « Avant import » du …`. When the newest backup already holds it, no file is written and the message names that backup, for example `« Modification »`. To undo the import, restore that backup on the page `Sauvegardes` (see [Restore](operations.md#restore)).
- The warnings of the preview (a key that is ignored, a missing value replaced by its default, for example) are shown again, as `Avertissement : …` messages.
- The import is never refused because of this backup. When an object of the current configuration cannot be decrypted, no backup is written, and the page shows `Aucune sauvegarde de l'état précédent : des objets ne peuvent pas être déchiffrés (…).` When the backup cannot be written, it shows `Aucune sauvegarde de l'état précédent : elle n'a pas pu être écrite.` An import refused or failed after this backup keeps it.
- The manual closure of a map (see [Close a map](#close-a-map)) is kept for the map of the file with the same name: an import neither closes nor reopens a map.
- An `Import` backup of the new configuration is written (see [Backups](operations.md#backups)).

The confirmation is refused, and the file must be uploaded again, when the configuration was changed since the upload (in another tab or from the console), or when the file has waited more than one hour. When another file was uploaded in another tab since this preview, the confirmation is refused too, and the page shows the preview of that other file.

While it waits for the confirmation, the file is stored encrypted with `GEOLOC_ENCRYPTION_KEY` in `GEOLOC_DATA_DIR/pending-imports`. The session holds only its random identifier. The file is deleted at the confirmation, at `Annuler`, and when it is found older than one hour. The values of the file never stay in clear on the disk of the server.

After a lost key, the import is the way back: set a new key, then import the last export (see [Keep the key](operations.md#keep-the-key)), from the console when it is larger than 1 MB. An export that holds a value that the import refuses but a restore keeps is restored from the page `Sauvegardes` instead (see [Values a restore keeps](operations.md#values-a-restore-keeps)).

### Import of `GEOLOC_OBJECTS`

While the base holds no map, the page `Cartes` reads `GEOLOC_OBJECTS` at each display (see [Import of `GEOLOC_OBJECTS`](installation.md#import-of-geoloc_objects)), and shows under `Aucune carte pour l'instant.`:

| `GEOLOC_OBJECTS` | The page `Cartes` |
|------------------|-------------------|
| Holds maps that the `json` mode served | `GEOLOC_OBJECTS contient 2 cartes : importez-les pour retrouver les cartes que le mode json servait. L'aperçu montre, avant l'import, chaque valeur à corriger ensuite.`, with the buttons `Voir l'aperçu de l'import`, `Importer un autre fichier`, which opens `Export et import`, and `Créer la première carte`. |
| Holds maps, none of them served by the `json` mode | `GEOLOC_OBJECTS ne contient aucune carte importable : le mode json n'en servait aucune.`, with a link `Voir le détail` to the preview, which gives the reason of each map. |
| Cannot be read | `GEOLOC_OBJECTS ne peut pas être lu : ses cartes ne peuvent pas être proposées à l'import. Le détail est dans les journaux du conteneur.`, then the likely causes: a missing or unreadable file, or a value cut or emptied by Docker Compose (see [`GEOLOC_OBJECTS` as inline JSON](installation.md#geoloc_objects-as-inline-json)). To get the line and the column of a syntax error, upload the original file in `Export et import`. |
| Empty or missing | The usual page, with `Créer la première carte`. |

Nothing is imported without a confirmation, and the administration never opens the preview by itself: to refuse the proposal, create a map or import another file. The proposal disappears with the first map stored.

`Voir l'aperçu de l'import` opens the page `Aperçu de l'import de GEOLOC_OBJECTS`, at `/admin/configuration/geoloc-objects`. It says `Ces cartes sont celles que le mode json servait à partir de GEOLOC_OBJECTS.`, gives the number of maps, and lists them like the preview of an [import](#import), all of them as added maps. The warnings follow: one per value that the import of a file would refuse, with its place in the file, what is imported, and how to correct it (see [The import of `GEOLOC_OBJECTS` reproduces the `json` mode](configuration.md#the-import-of-geoloc_objects-reproduces-the-json-mode)). For example:

```
2e carte du fichier : la carte doit être un objet JSON. La carte est ignorée : le mode json ne la sert à aucune adresse.
Carte « delivery_fleet » (3e du fichier), mapName : le nom « delivery_fleet » est déjà utilisé par la 1re carte du fichier. La carte est ignorée : le mode json ne sert que la première carte de ce nom. Donnez-lui un autre nom pour l'importer.
```

The section `Corriger GEOLOC_OBJECTS avant l'import` recalls that a mounted file is read again at each page, and a value written in the variable only after the container is recreated. While the preview waits, the session holds two fingerprints only, of `GEOLOC_OBJECTS` and of the empty base: no file is written in `pending-imports/`.

`Importer les cartes` stores the maps in one transaction, and opens `Cartes` with `GEOLOC_OBJECTS a été importé : 2 cartes.`, then each warning again, as `Avertissement : …`. The maps answer at their public address at once. No `Avant import` backup is written, since the base held no map, and an `Initial` backup of the imported maps is written after the import (see [Backups](operations.md#backups)). Each warning is also logged once, in the channel `configuration_backup`, after `GEOLOC_OBJECTS imported with a warning: `. `Annuler` goes back to `Cartes` and imports nothing.

A value imported as the `json` mode served it, such as a refresh interval of 1500 ms or a map named `my car`, is refused by the import of a file. Every backup written while the base holds it, the `Initial` backup included, is accepted by a restore, with a warning for each value (see [the values a restore keeps](operations.md#values-a-restore-keeps)): correct these values in the administration after the import (see [The import of `GEOLOC_OBJECTS` reproduces the `json` mode](configuration.md#the-import-of-geoloc_objects-reproduces-the-json-mode)).

The confirmation is refused, and nothing is imported:

- When `GEOLOC_OBJECTS` changed since the preview: the page shows the new preview with `GEOLOC_OBJECTS a changé depuis l'aperçu : rien n'a été importé. Vérifiez le nouvel aperçu.`
- When a map was stored since the preview, in another tab or from the console: `Cartes` shows `La configuration a changé depuis l'aperçu : rien n'a été importé.`
- When the session holds no preview: `Aucun aperçu de l'import de GEOLOC_OBJECTS : vérifiez cet aperçu avant d'importer.`

Once the base holds a map, the address of the preview leads back to `Cartes` with `La base contient déjà des cartes : l'import de GEOLOC_OBJECTS n'est proposé que pour une base vide.`

### From the console

Both commands run in `database` mode only. In `json` mode, they stop with an error: the configuration is `GEOLOC_OBJECTS` itself.

`app:configuration:export` prints the JSON alone on the standard output, and its other lines on the error output. Run it with `-T`: without it, Docker merges both outputs and the warning ends up in the file. Create the file readable by you only:

```bash
(umask 077 && docker compose exec -T php bin/console app:configuration:export > geoloc-export.json)
```

With a path as argument, the command writes the file inside the container instead, readable by its owner only. It fails, and writes nothing, when an object cannot be decrypted, when the base cannot be read or when the path is a directory.

`app:configuration:import` reads a file inside the container, of any size: the 1 MB limit applies to the administration upload only. Copy the file into the container, check it with `--dry-run`, which shows the errors, the warnings and the preview without writing anything, then import it and delete the copy:

```bash
docker compose cp geoloc-export.json php:/tmp/geoloc-import.json
docker compose exec php bin/console app:configuration:import /tmp/geoloc-import.json --dry-run
docker compose exec php bin/console app:configuration:import /tmp/geoloc-import.json
docker compose exec php rm /tmp/geoloc-import.json
```

Without `--dry-run`, the command does not ask for a confirmation: it shows the preview and replaces the configuration at once. It exits with code 1 when the file is refused, or when the base cannot be read or written: the cause is then in the log lines, on the error output of the command. In both cases, nothing is written. Its preview lists the maps by name only, without the lines of each modified map.

The command writes the `Import` backup after the import, but no `Avant import` backup before it. To keep the configuration it replaces, run `app:backup:create` first (see [Backups from the console](operations.md#backups-from-the-console)): it writes a `Manuel` backup unless the newest backup already holds the configuration.

## The "Sauvegardes" page

The page `/admin/backups`, `Sauvegardes` in the menu, lists the backups of the configuration, creates, downloads, restores and deletes them, and shows the destinations outside the server. It is described with the backups, in [The "Sauvegardes" page](operations.md#the-sauvegardes-page) of the Operations guide.
