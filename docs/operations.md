# Operations

This guide covers a running installation: its logs, the encryption key, the backups of the configuration and of the server files, and the security settings. Every command runs in the folder of `compose.yaml` (see the [Installation guide](installation.md)). The screens under `/admin` are described in the [Administration guide](administration.md).

- [Logs and health](#logs-and-health): the logs of the containers, the certificate and the [errors of the console commands](#errors-of-the-console-commands).
- [Encryption key](#encryption-key): generate it, the [key file](#key-file), keep it, check the encrypted values.
- [Backups](#backups): the backups of the configuration, their [retention](#retention), the optional [scheduled backups](#scheduled-backups), [Restore](#restore), and the [Copies outside the server](#copies-outside-the-server), on SFTP, S3 or [by e-mail](#by-e-mail).
- [Back up the server files](#back-up-the-server-files): `.env`, the `config` folder, the base and the certificates.
- [Security](#security): reverse proxy, restriction of `/admin`, the secrets of `.env`, change of the encryption key.

## Logs and health

The application writes its logs on the output of the containers:

```bash
# Follow the logs
docker compose logs -f php

# The last 100 lines
docker compose logs --tail=100 php

# The scheduled backups, when the scheduler service runs
docker compose logs scheduler
```

In production, six channels write every line from the info level up, as JSON lines: `admin_authentication`, `admin_source_test`, `scheduled_backup`, `backup_destination`, `configuration_backup` (the automatic backups, the imports and the restores) and `map_configuration` (the [warnings](configuration.md#warnings-of-the-json-mode) about the values of a map). The other channels write only when an error happens.

`docker compose ps` shows the state of each service. The image has a health check: the `php` service shows `healthy` once Caddy and the application answer. A public map answers 200 at its address:

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://your-domain.example.com/my_car
```

The certificate of the domain and its dates:

```bash
docker compose exec php sh -c 'find /data/caddy/certificates -name "*.crt" -exec openssl x509 -noout -subject -dates -in {} \;'
```

### Errors of the console commands

Every `app:` command follows the same rules:

- It exits with code 0 when it did its job or had nothing to do, and with code 1 when it refuses or fails.
- A refusal or an error goes to the error output (stderr), with the lines that explain it: the objects that cannot be decrypted, the errors of an imported file, the destinations that failed. The results go to the standard output.
- The refusal of the `json` mode, a wrong setting named by the command and a missing key are one line, not wrapped, so a search in the logs finds it. Most of the other errors are an `[ERROR]` block.
- `-q` keeps the errors, with the lines that explain them, and hides the rest.
- Every command that reads `GEOLOC_CONFIG_STORAGE` refuses a value other than `json` and `database`:

  ```
  Invalid value "databse" for GEOLOC_CONFIG_STORAGE. Accepted values: json, database.
  ```

An earlier image printed most of these errors on the standard output. A script that reads them there must now read the error output. To keep both outputs in one file, end the command with `2>&1`. To keep them apart, pass `-T` to `docker compose exec`: without it, Docker merges them.

## Encryption key

In `database` mode, the base stores the `query_params` of every object encrypted with the encryption key. The key is read from `GEOLOC_ENCRYPTION_KEY`, or, when the variable is empty, from the key file `encryption.key` of the data directory (see [Key file](#key-file)). This guide names the key `GEOLOC_ENCRYPTION_KEY` wherever it is read from. The `json` mode stores nothing, needs no key and never reads the key file.

Without a key, the container starts but serves no map (see [Not configured yet](installation.md#not-configured-yet)), until the setup page writes the key file (see [The setup address](installation.md#the-setup-address)).

What the encryption covers:

- Covered: a copy of the base file or of a backup that leaks without the key. Without the key, the query parameters in the copy cannot be read. A copy of the whole volume is covered when the key is in `.env`, not when it is in the key file: the volume then holds the key next to the base.
- Not covered: someone who controls the running container. The key is in its environment or its data directory, and in its memory.
- Not covered: the other fields. The `url`, the names and the coordinate paths of the objects, and the fields of the maps, are stored in clear. Put the API keys and tokens in `query_params`, never in `url`.

The query parameters and the query strings of the source URLs are never written in the logs. An error about a source logs its URL without the query string. A position that cannot be read logs the object, the map and the problem, such as `the latitude is not a number (type received: null)`, never a key or a value received from the source.

### Generate a key

A key is 43 base64url characters (letters, digits, `-` and `_`), which encode 32 bytes. `app:encryption:generate-key` prints a new key alone on the standard output, and a reminder about keeping the key on the error output.

When the container runs:

```bash
docker compose exec php bin/console app:encryption:generate-key
```

When the container does not run, for example before the first start or because it refuses to start with a malformed key, run the command without the container entrypoint. The entrypoint checks the key before any command, so it would stop the generation command too. `<version>` is the value of `GEOLOC_MAP_VERSION` in `.env`:

```bash
docker run --rm --entrypoint php nicolascodemate/geoloc-map:<version> bin/console app:encryption:generate-key
```

Set the key in `.env`, then recreate the container with `docker compose up -d` (see [Environment variables](installation.md#environment-variables)), or write it to the key file (see [Key file](#key-file)):

```bash
GEOLOC_ENCRYPTION_KEY=the-43-characters-of-the-generated-key
```

In `database` mode, the start stops when the key is malformed, in the variable or in the key file, or when the key file cannot be read. The container logs one of these messages:

```
GEOLOC_ENCRYPTION_KEY is not a valid key: 43 base64url characters encoding 32 bytes are expected. Generate one with "php bin/console app:encryption:generate-key", run without the container entrypoint (see docs/operations.md, section "Encryption key").
The key file "/app/var/data/encryption.key" does not hold a valid key: 43 base64url characters encoding 32 bytes are expected, followed by at most one line break. Generate one with "php bin/console app:encryption:generate-key", run without the container entrypoint (see docs/operations.md, section "Encryption key").
The key file "/app/var/data/encryption.key" cannot be read: check that it is a regular file and that the user running the application can read it.
```

A missing key does not stop the start: the container starts not configured yet (see [Not configured yet](installation.md#not-configured-yet)). The commands that need a key, such as `app:configuration:import` and `app:encryption:verify`, then stop with this message:

```
GEOLOC_ENCRYPTION_KEY is empty. The key file "/app/var/data/encryption.key" does not exist either. Database mode stores the API keys of the sources encrypted with this key. Generate one with "php bin/console app:encryption:generate-key", run without the container entrypoint (see docs/operations.md, section "Encryption key"), and set it in GEOLOC_ENCRYPTION_KEY or write it to "/app/var/data/encryption.key".
```

A key with a `+`, a `/`, a final `=` or a space is refused: generate it with the command above, not with another tool.

### Key file

In `database` mode, when `GEOLOC_ENCRYPTION_KEY` is empty, the application reads the key from the file `encryption.key` at the root of the data directory: `/app/var/data/encryption.key` in the image, on the volume `geoloc_data` (see [Data directory](installation.md#data-directory)). A `GEOLOC_ENCRYPTION_KEY` that is not empty always wins, and the file is then not read.

- The file holds the key alone, the same 43 characters as the variable, followed by at most one line break. `app:encryption:generate-key` writes exactly this when its output goes to the file. Any other content stops the start, with a message that names the file and never quotes it.
- The file is read at each request: a key file written while the container runs is used without a restart. The page `Cartes` of an empty base then proposes the import of `GEOLOC_OBJECTS` without a restart either (see [Import of `GEOLOC_OBJECTS`](installation.md#import-of-geoloc_objects)).
- The setup page writes this file, with the key it generated or the key it was given (see [The setup address](installation.md#the-setup-address)). It never replaces a key file that exists, even one it cannot read or a link to a missing file: the page then saves nothing and asks to fix or remove the file. Keep the copy of the key made on the page outside the server: `docker compose exec php cat /app/var/data/encryption.key` prints it again.
- `app:encryption:verify` names the key in use: `Check the key file "/app/var/data/encryption.key".` when the values cannot be read with the key of the file.

Write a new key to the file with this command. `set -C` refuses to overwrite a key file that already exists, and `chmod 600` closes the file to the other users of the server:

```bash
docker compose run --rm --no-deps --entrypoint sh php -c 'set -C && php bin/console app:encryption:generate-key > /app/var/data/encryption.key && chmod 600 /app/var/data/encryption.key'
docker compose restart
```

The terminal shows only the reminder of `app:encryption:generate-key`: the key goes to the file. Then keep a copy of the key outside the server (see [Keep the key](#keep-the-key)). `docker compose exec php cat /app/var/data/encryption.key` prints it.

To move a key from `.env` to the file, write the value the container received, then remove the `GEOLOC_ENCRYPTION_KEY` line from `.env` and recreate the container:

```bash
docker compose exec -T php sh -c 'set -C && printenv GEOLOC_ENCRYPTION_KEY > /app/var/data/encryption.key && chmod 600 /app/var/data/encryption.key'
docker compose up -d
```

At each start, the container entrypoint gives the web server user access to the files of `/app/var` through an ACL, also for the files created later in the directory. This ACL overrides a `umask`, which is why the commands above run `chmod 600`. After the next start, `ls -l` shows the key file with group permissions and a `+`, such as `-rw-rwx---+`: the group columns show the ACL of the web server user, and the key stays readable by its owner and the web server user only. When the other users of the server can read the file, the start goes on and logs this warning:

```
The key file "/app/var/data/encryption.key" is open to other users of the server: run "chmod 600" on it so that only its owner can read it (see docs/operations.md, section "Encryption key").
```

The file is convenient, since nothing has to be set in `.env`, but a copy of the whole volume then holds the key next to the base and the backups that it opens. Keep a copy of the key outside the server either way, apart from the copies of the volume (see [Back up the server files](#back-up-the-server-files)). The sends to the destinations of the backups never include the key file: they send the files of `backups/` only.

### Keep the key

- Keep a copy of the key outside the server, in a password manager for example. If the key is lost, the stored query parameters are lost too. To recover, set a new key, then import the last export of the configuration (see [Export and import](administration.md#export-and-import)): the import replaces every map, even the maps whose objects cannot be decrypted, and the changes made since that export are lost. An export of a base that holds a value of the import of `GEOLOC_OBJECTS` (a refresh interval of 1500 ms, a map named `my car`) is refused by the import. Two ways out: correct these values in the administration before the export, or restore the export in the section `Restaurer depuis un fichier` of the page `Sauvegardes` (see [Restore from a file](#restore-from-a-file)), with the box `Restaurer sans sauvegarder la configuration actuelle` when objects of the base cannot be decrypted. Without an export, [start again from `GEOLOC_OBJECTS`](installation.md#start-again-from-geoloc_objects): every change made in the base is lost.
- Keep the key apart from the copies of the base. A copy of the base stored with its key is not protected. See [Back up the server files](#back-up-the-server-files).
- Choose where the key lives. In `.env` (readable by you only, `chmod 600`) or in the secrets of your orchestrator, it stays apart from the volume. In the key file, it is simpler to set, but it sits in the volume `geoloc_data` with the base and the backups that it opens: a copy of the whole volume is then not protected (see [Key file](#key-file)). Never put the key on a destination of the backups or in the e-mails that carry them, and keep a copy outside the server in both cases.
- To restore a base that comes from another instance, use the key of that instance.
- The backups of `backups/` are encrypted with the key too (see [Backups](#backups)). A backup can only be read with the key it was written with: after a lost or changed key, the older backups stay listed, but they cannot be downloaded or restored. A downloaded backup or an export does not depend on the key.
- The application cannot change the key of a base that holds maps: with another key, the stored query parameters cannot be read. To change the key, follow [Change the encryption key](#change-the-encryption-key): export the configuration, set the new key and recreate the container, then import the exported file. The import encrypts the query parameters with the new key. An export that holds a value of the import of `GEOLOC_OBJECTS` is refused by the import: see step 5 of [Change the encryption key](#change-the-encryption-key).

### Wrong key

When the key is valid but does not match the base (key changed, base restored from another instance), the container starts. At each read of a map, every object whose query parameters cannot be decrypted is skipped, and an error is logged:

```
Geolocated object "Vehicle 001" (position 0) of map "fleet" cannot be decrypted and is skipped: Symfony\Component\KeyManagement\Exception\DecryptionFailedException. Check GEOLOC_ENCRYPTION_KEY.
```

The page answers normally and shows the other objects. When no object is left, it shows the message of the map for missing data (`custom_message`, or the default message). An open page logs the error again at each refresh, until the key is fixed. An object without `query_params` is never skipped.

### Check the encrypted values

`app:encryption:verify` decrypts the query parameters of every object stored in the base, and every encrypted file given as an argument:

```bash
docker compose exec php bin/console app:encryption:verify
```

The file arguments are paths inside the container, such as the backups of the configuration (see [Backups](#backups)). To check every backup, let a shell inside the container expand the names:

```bash
docker compose exec php sh -c 'bin/console app:encryption:verify /app/var/data/backups/*.json.enc'
```

When every value is readable, it prints a summary and exits with code 0:

```
[OK] Checked 4 stored geolocated object(s) and 0 file(s). Every value is readable.
```

When a value or a file cannot be read, it lists each one and exits with code 1:

```
 * Map "fleet": object "Vehicle 001" (position 0) cannot be decrypted: Symfony\Component\KeyManagement\Exception\DecryptionFailedException.

[ERROR] Checked 4 stored geolocated object(s) and 0 file(s). 1 cannot be read. Check GEOLOC_ENCRYPTION_KEY.
```

These lines go to the error output. With the key file, the last line reads `Check the key file "/app/var/data/encryption.key".` instead. It also exits with code 1 when the key is missing or malformed, with the messages of [Generate a key](#generate-a-key), and when the base cannot be read: it then stops with `Check stopped: the base cannot be read`, followed by the classes of the error, and does not check the files given as arguments. In `json` mode, there is no base to check: without file arguments, the command prints `json mode: no database to check.` and needs no key. With file arguments, it needs the key in both modes.

The encryption uses the Symfony KeyManagement component. This component is experimental in Symfony 8.2, so the format of the encrypted values may change in a later version. Run `app:encryption:verify` before and after every update of the image. If values are readable before the update and not after, go back to the previous image. The JSON export is the way out: before the update, export the configuration (see [Export and import](administration.md#export-and-import)). If the values are not readable after the update, import that file: the import replaces every map and encrypts the query parameters again with the new image.

### Limit

Encryption stops the reading of a copy of the base. It does not stop someone who can write in the base: an encrypted value copied from one object to another object stays readable, and the application then uses it as the query parameters of the second object.

## Backups

In `database` mode, the application keeps encrypted backups of the configuration, so that a wrong change, deletion or import can be undone. A backup holds every map, its time rules and its objects, in the format of an [export](administration.md#export), encrypted with `GEOLOC_ENCRYPTION_KEY`. The `json` mode writes no backup: the configuration is `GEOLOC_OBJECTS` itself.

With `GEOLOC_BACKUP_DESTINATIONS`, the application also copies every backup to SFTP servers or S3-compatible storages, so that the backups survive the loss of the volume or of the server (see [Copies outside the server](#copies-outside-the-server)).

### When a backup is written

A backup is written after each successful save, never after a refused or failed one. A map deletion and an import in the administration, and a restore, also write one just before they replace the configuration, so that they can be undone. Its reason is shown in the `Motif` column of the list and written in the file name:

| Reason | In the file name | Written |
|--------|------------------|---------|
| `Modification` | `modification` | After a save in the administration: a map created, edited or deleted, its time rules saved, an object created, edited or deleted. |
| `Avant suppression` | `before-deletion` | Just before a map is deleted in the administration: it holds the configuration with that map. The deletion of an object writes none. |
| `Avant import` | `before-import` | Just before an import confirmed in the administration replaces the configuration: it holds the configuration that the import replaces. `app:configuration:import` writes none. |
| `Import` | `import` | After an import confirmed in the administration, or run with `app:configuration:import` (never with `--dry-run`). |
| `Avant restauration` | `before-restore` | Just before a restore replaces the configuration: it holds the configuration that the restore replaces. |
| `Restauration` | `restore` | After a successful restore: it holds the restored configuration. |
| `Manuel` | `manual` | When the administrator clicks `Créer une sauvegarde`, or runs `app:backup:create`. |
| `Planifiée` | `scheduled` | At each run of the `scheduler` service, once a day by default (see [Scheduled backups](#scheduled-backups)). |
| `Initial` | `initial` | After the [import of `GEOLOC_OBJECTS`](installation.md#import-of-geoloc_objects) confirmed on the page `Cartes` of an empty base. Earlier versions wrote it at the start that imported `GEOLOC_OBJECTS`, and at a start where the base held maps but `backups/` held no backup. |

No file is written when:

- The configuration is the same as in the newest backup. The contents are compared, so saving a form without changing anything writes nothing. Default coordinates are compared rounded to 7 decimal places: a backup written before they were rounded holds the same configuration as the rounded base. This applies to every reason, `Avant suppression`, `Avant import` and `Avant restauration` included: when the newest backup already holds the configuration that a deletion, an import or a restore replaces, that backup is the one its message names. `Créer une sauvegarde` then shows `La configuration est identique à la sauvegarde du … : aucun fichier créé.`
- The configuration holds no map, for example after the deletion of the last map. The import refuses a file without any map, so such a backup could never be restored. The `Avant suppression` backup written just before the deletion holds the map.

When a backup fails (full disk, permissions, an object that cannot be decrypted), the save itself is kept and the error is logged (`docker compose logs php`). The log line names the reason of the backup and says what becomes of the change, for example `Configuration backup "modification" failed, the configuration itself is saved: …`, or `the configuration is not affected` for a `Manuel` or `Planifiée` backup. The administration shows `Les modifications sont enregistrées, mais la sauvegarde automatique a échoué : l'erreur est journalisée.`, and `app:configuration:import` shows `The configuration is imported, but the backup failed: the error is logged.` The next save tries again. An object that cannot be decrypted (see [Wrong key](#wrong-key)) stops every backup until `GEOLOC_ENCRYPTION_KEY` is fixed or the object is deleted.

A map deletion or an import is never refused because its `Avant suppression` or `Avant import` backup is missing. The administration then shows `Aucune sauvegarde de l'état précédent : elle n'a pas pu être écrite.`, or `Aucune sauvegarde de l'état précédent : des objets ne peuvent pas être déchiffrés (…).` A restore is refused instead (see [Restore](#restore)).

### Where the backups are

- In `GEOLOC_DATA_DIR/backups`, so `/app/var/data/backups` in the Docker image, on the volume `geoloc_data`. The directory is readable by its owner only, and so is each file. The backups survive the recreation of the container, like the base.
- Deleting the volume (`docker volume rm`, `docker compose down -v`) deletes the backups with the base. They protect against a mistake in the administration, not against the loss of the server: send them out of the server with `GEOLOC_BACKUP_DESTINATIONS` or `GEOLOC_BACKUP_EMAIL_RECIPIENTS` (see [Copies outside the server](#copies-outside-the-server)), or copy them by hand (see [Back up the server files](#back-up-the-server-files)).
- One file per backup, named `<date>-<reason>-<number of maps>maps.json.enc`, with the date in UTC, to the microsecond: `20261207T090000.123456Z-modification-2maps.json.enc`. The name without `.json.enc` is the identifier of the backup, used by `app:backup:list` and `app:backup:restore`. A new backup is always named after the newest one, so the order of the names is the order of creation, even when the clock of the server goes back.
- Only the files named exactly this way are listed, downloaded, restored, deleted or counted by the retention. Any other file in the directory is left alone, and a renamed backup disappears from the list.
- A backup is written under a temporary name starting with `.tmp-`, then renamed once complete, so a backup interrupted halfway never shows in the list. Only a regular file named `.tmp-` followed by 32 hexadecimal characters is taken for one: it is deleted by the first backup written more than one hour after its last change. Any other file or directory starting with `.tmp-` is left alone.
- The directory also holds a lock file, `sf.configuration-backup.….lock`. Every container that mounts the volume uses it, so two backups are never written at the same time: a save waits 5 seconds at most for it, then its backup fails with the usual warning (the save itself is kept). Leave it there. With `GEOLOC_BACKUP_DESTINATIONS`, a second lock file, `sf.backup-destination-sync.….lock`, keeps two sends to the destinations from running at the same time.
- The web server never serves this directory: Caddy serves `/app/public` only.

### Retention

`GEOLOC_BACKUP_RETENTION_COUNT` sets how many backups are kept, `30` by default. Set it in `.env`, then recreate the container:

```bash
GEOLOC_BACKUP_RETENTION_COUNT=50
```

- After each recording, the oldest backups beyond this number are deleted, whatever their reason, `Manuel` included, except after the recordings written before a change, `Avant suppression`, `Avant import` and `Avant restauration`: the recording after the change deletes them (`Modification`, `Import`, or `Restauration` at step 4 of a restore), so a refused or failed deletion, import or restore deletes nothing. A recording is a save, `Créer une sauvegarde` or a scheduled run that writes a backup or finds the configuration identical to the newest backup. After a lower value, the extra backups are deleted at the next recording, written or not, not at startup.
- On each destination of `GEOLOC_BACKUP_DESTINATIONS`, the same number applies to the newest backups among those of `backups/` and those already on the destination, so a destination keeps its copies after the loss of the volume (see [Remote rotation](#remote-rotation)).
- The minimum is 2: a restore writes two backups, `Avant restauration` then `Restauration`, and with 1 the second would delete the first at once. Each restore, import in the administration and map deletion uses up to two places of the retention: choose a number that keeps enough versions behind.
- In `database` mode, a value that is not a whole number of 2 or more stops the container at startup, with this message:

  ```
  GEOLOC_BACKUP_RETENTION_COUNT is "1": a whole number of 2 or more is expected (default 30). It is the number of configuration backups kept in GEOLOC_DATA_DIR/backups; a restore writes two of them.
  ```

### Scheduled backups

The optional `scheduler` service of `compose.yaml` writes a `Planifiée` backup once a day, at 03:00 by default. It runs in `database` mode only. It belongs to the Compose profile `scheduler`, so a plain `docker compose up -d` does not start it: without it, no scheduled backup is written.

To enable it:

1. Add this line to `.env`. Compose reads it there, so every `docker compose` command run in the folder (`pull`, `up -d`, `down`) handles both services, with the same image:

   ```bash
   COMPOSE_PROFILES=scheduler
   ```

2. Optional: set `GEOLOC_BACKUP_SCHEDULE` in `.env`.
3. Start it:

   ```bash
   docker compose up -d
   ```

`GEOLOC_BACKUP_SCHEDULE` is a cron expression with five fields (minute, hour, day of the month, month, day of the week), read in Europe/Paris time, the time zone of the application, summer time included. Macros such as `@daily` are accepted too. Write the value between single quotes in `.env`:

```bash
# Every day at 02:30
GEOLOC_BACKUP_SCHEDULE='30 2 * * *'
```

The `scheduler` service starts once the `php` service is healthy. It never runs the migrations: the `php` service does. At startup, it checks its settings and prints the next run:

```
Scheduled backups: "0 3 * * *", next run on 08/12/2026 03:00:00 (Europe/Paris).
```

A value that is not a cron expression stops the `scheduler` service with exit code 1 and this message, on one line of the error output, then Docker starts it again and again until the value is fixed:

```
GEOLOC_BACKUP_SCHEDULE is "61 * * * *": a cron expression is expected, such as "0 3 * * *" (default, every day at 03:00 in the time zone of the server). It sets when the scheduler service writes a configuration backup.
```

A cron expression that matches no date, such as 31 February, stops the service the same way, with this message:

```
GEOLOC_BACKUP_SCHEDULE is "0 0 31 2 *": this cron expression matches no date, such as 31 February, so the scheduler service would never write a configuration backup. Give a date that exists, such as "0 3 * * *" (default, every day at 03:00 in the time zone of the server).
```

In `json` mode, the service stops the same way:

```
GEOLOC_CONFIG_STORAGE is json: scheduled backups need database mode, there is no database to back up. Remove the scheduler service or switch to database mode.
```

The `php` service never reads `GEOLOC_BACKUP_SCHEDULE`: a wrong value never stops the website.

A run does what `Créer une sauvegarde` does: it writes a backup only when the configuration differs from the newest backup, or when there is no backup. It writes nothing when the configuration is the same or holds no map. The [retention](#retention) is applied after a backup written, and when the configuration is the same. A failure is logged, and the next run tries again. Each run writes one line in the logs, with its result (`created`, `identical-to-newest`, `empty-configuration`, `unreadable-configuration` or `failed`):

```bash
docker compose logs scheduler
```

A run missed while the service was stopped is not caught up: the next run is at the next scheduled time. Without a usable key, a run writes no backup, sends nothing, stores no result and logs `Scheduled configuration backup skipped: ` followed by the reason, such as the message of a missing key (see [Generate a key](#generate-a-key) and [Not configured yet](installation.md#not-configured-yet)).

With `GEOLOC_BACKUP_DESTINATIONS` or `GEOLOC_BACKUP_EMAIL_RECIPIENTS`, each run then sends to every destination the backups it lacks, whatever the result of the run, even when it wrote nothing: a destination that missed backups, because it was unreachable or because a send stopped on its time budget, gets them at the next daily run (see [Copies outside the server](#copies-outside-the-server)). The lines of this send are in the logs of the `scheduler` service.

The `Sauvegardes` page shows the state of the scheduled backups, read from `GEOLOC_DATA_DIR/scheduled-backup-run.json` (date and result of the last run, date of the next expected run, the cron expression this date was computed from, nothing of the configuration):

- `Exécution planifiée : non activée. Le service « scheduler » enregistre une sauvegarde « Planifiée » selon le calendrier choisi à l'installation…`: no `scheduler` service has started on this volume. The line goes on to say what the service brings and that the person who installed the application can activate it. A service stopped at startup by a wrong value shows this line too: only its logs say why.
- `Exécution planifiée : configurée, première exécution prévue le …`: the service started and has not run yet.
- `Dernière exécution planifiée : …`: the date and the result of the last run.
- `Exécution planifiée en retard : elle était prévue le …`: the expected run is more than one hour late. The service is stopped, starts again and again, or cannot store its result: read its logs. A restart with the same `GEOLOC_BACKUP_SCHEDULE` does not move the expected date: the warning stays until the next run. A changed value, applied with `docker compose up -d`, moves it to the next run of the new schedule.

The `scheduler` service and its startup check update `scheduled-backup-run.json` while holding a lock file of the same directory, `sf.scheduled-backup-run.….lock`, and wait 5 seconds at most for it. Leave it there. When the lock stays held, the result of the run is not stored, an error is logged, and the page keeps the previous result.

To disable the scheduled backups, remove the line `COMPOSE_PROFILES=scheduler` from `.env`, remove the container, then delete the file of the last run, otherwise the page shows the `en retard` warning. `up -d` alone leaves the container running once the profile is off:

```bash
docker compose rm --stop --force scheduler
docker compose exec php rm /app/var/data/scheduled-backup-run.json
```

Limits:

- Run one `scheduler` service only, without `--scale`. A second one adds nothing: it finds the configuration identical to the backup of the first one.
- Run the `scheduler` and `php` services on the same host, with the volume `geoloc_data` on a local disk. The SQLite base and the lock file of `backups/` do not work on a network volume such as NFS or SMB.

### The "Sauvegardes" page

The page `/admin/backups`, `Sauvegardes` in the menu, lists the backups from the newest to the oldest, with their date (in the time zone of the application), reason, number of maps and size. The list reads the file names only: it never decrypts a backup.

- `Créer une sauvegarde` writes a `Manuel` backup at once, for example before a series of changes.
- `Télécharger` downloads `geoloc-map-backup-<identifier>.json`: the backup decrypted, in the format of an export. It holds the query parameters in clear, like an export: keep it readable by you only and delete it once used (see [Export](administration.md#export)). It can be restored in the section `Restaurer depuis un fichier` at the bottom of the page, on this instance or on another one whatever its key (see [Restore from a file](#restore-from-a-file)), imported on the page `Export et import`, or used as `GEOLOC_OBJECTS`. The download is refused when the backup cannot be decrypted (altered file, another key).
- `Restaurer` opens a page that shows what the restore changes, then restores the backup (see [Restore](#restore)).
- `Supprimer` opens a confirmation window on the list (the page `/admin/backups/<identifier>/delete` shows the same content and still answers), then deletes the file. The deletion cannot be undone. While another container holds the lock of the directory for more than 5 seconds, the deletion fails with an error and the file stays: try again. It deletes the local file only: a copy already sent to a destination stays there until newer backups replace it (see [Remote rotation](#remote-rotation)).

Each action needs the token of its page: a request without it is refused and changes nothing.

The section `Copies hors du serveur` is always shown, and tells whether a copy of the backups leaves the server:

- Without `GEOLOC_BACKUP_DESTINATIONS` and `GEOLOC_BACKUP_EMAIL_RECIPIENTS`, it says `Aucune copie hors du serveur : les sauvegardes restent uniquement sur ce serveur.`, that the person who installed the application can set up a send by SFTP, S3 or e-mail, and how many backups are kept on the server (`GEOLOC_BACKUP_RETENTION_COUNT`).
- With a destination, it says how often the backups are sent (`Envoi après chaque modification`, then `et chaque jour à 3h` when the scheduled run is enabled; while the scheduled run is overdue, it says `Envoi après chaque modification. Exécution planifiée en retard : elle était prévue le …` as a warning instead, like the top of the page), how many backups are kept, then shows one block per destination, with the last send and the button `Tester la destination`, or `Envoyer un e-mail de test` for the e-mail destination (see [The destinations on the "Sauvegardes" page](#the-destinations-on-the-sauvegardes-page)).
- The frequency of the scheduled run comes from the cron expression the `scheduler` service stored in `scheduled-backup-run.json`, never from `GEOLOC_BACKUP_SCHEDULE`, which the `php` service does not read. The page words `0 3 * * *` as `chaque jour à 3h`, `30 3 * * *` as `chaque jour à 3h30`, `0 3 * * 1` as `chaque lundi à 3h`, `@daily` as `chaque jour à 0h` and `@hourly` or `0 * * * *` as `toutes les heures`. Any other expression gives `et à chaque exécution planifiée, prochaine le <date>`. Without a scheduled run, only `Envoi après chaque modification` is said.

### Restore

A restore replaces the whole configuration with the maps of the backup, like an import: the same checks (see [Values that refuse the import](configuration.md#values-that-refuse-the-import)) except for the four values of [the values a restore keeps](#values-a-restore-keeps), one transaction, nothing changed when anything fails, and the same consequences (see [Import](administration.md#import)): every map, time rule and object gets a new identifier, and open map pages follow the restored configuration at their next refresh. The administration addresses of the maps keep their name, and those of the objects change.

A restore keeps the manual closure of every map that has exactly the same name in the backup (see [Close a map](administration.md#close-a-map)): a backup holds no closure, so restoring one neither closes nor reopens a map.

`Restaurer` opens the page `Restaurer la sauvegarde du … ?`. It gives the number of maps of the backup and shows the same preview as an import (see [Import](administration.md#import)): the deleted maps first, then the added maps, then the modified maps with what changes in each, the number of unchanged maps, and the warnings of the check. Its button `Restaurer` restores the backup, and `Annuler` goes back to the list.

A restore runs these steps:

1. The backup is read, decrypted and checked. A backup that cannot be decrypted, or that the current rules refuse, shows its errors on the page, without the `Restaurer` button, and nothing changes. The page tells a backup that cannot be decrypted from a file that the application has no right to read. A backup whose file was deleted since the list was shown leads to the page `Page introuvable`. A refusal by the rules can happen to a backup of a base filled by an earlier version, with values that the import now refuses, such as a slot that ends at `24:00` (see [A `GEOLOC_OBJECTS` that the `json` mode accepts can be refused](configuration.md#a-geoloc_objects-that-the-json-mode-accepts-can-be-refused)): download it, correct the file, and import it. The four values of [the values a restore keeps](#values-a-restore-keeps) do not refuse a backup. The warnings of the check (a key that is ignored, a value kept as it was stored, for example) are listed on the preview, and shown as `Avertissement : …` messages after the restore, as the console prints them.
2. The current configuration is saved in an `Avant restauration` backup, unless the newest backup already holds it: no file is then written. The success message names the backup that holds the previous state, with its reason (`L'état précédent est dans la sauvegarde « Avant restauration » du …`, or `« Modification »` when the newest backup is used): restore that backup to undo the restore.
   - When the current configuration holds no map, there is nothing to lose: the restore goes on without this backup.
   - When this backup cannot be written (full disk, permissions, lock file), the restore is refused and nothing changes.
   - When an object of the current configuration cannot be decrypted, the restore is refused too, with a message that names these objects: it would lose them with no way back. Fix `GEOLOC_ENCRYPTION_KEY` first (see [Wrong key](#wrong-key)). To restore anyway and lose these objects, use the box `Restaurer sans sauvegarder la configuration actuelle`, with `La configuration actuelle sera perdue définitivement.` under it: the preview offers it as soon as an object of the current configuration cannot be decrypted, in a map the restore deletes as well as in one it keeps, and names these objects above it (`La configuration actuelle ne peut pas être sauvegardée d'abord, car des objets ne peuvent pas être déchiffrés (carte « … », objet « … »). Restaurer sans la sauvegarder les perdrait sans retour possible.`). Check it, then click `Restaurer`. In the console, add `--without-prior-backup`.
3. The configuration is replaced. When it was changed since the preview, in another tab or from the console, the restore is refused with `La configuration a changé depuis l'aperçu : rien n'a été remplacé. Recommencez pour voir le nouvel aperçu.`, and nothing is replaced. A preview that is already out of date is refused before step 2, so it writes no backup. In the console, which shows no preview, the configuration is compared with its state at step 1.
4. A `Restauration` backup of the restored configuration is written, unless the newest backup already holds it, so the restored configuration is the newest version in the list. When it fails, the restore is kept, with the same warning as after a save.

A restore refused or failed at step 3 keeps the `Avant restauration` backup of step 2 and deletes no backup: it is a backup like the others, and can be restored. The backup being restored is read at step 1, so the retention may delete it during the restore without harm.

#### Values a restore keeps

The import of a file refuses four values that the import of `GEOLOC_OBJECTS` stores as the `json` mode served them (see [The import of `GEOLOC_OBJECTS` reproduces the `json` mode](configuration.md#the-import-of-geoloc_objects-reproduces-the-json-mode)). A restore accepts them, restores them as they were stored, and gives one warning for each:

- A map name that the form of the administration refuses but that the public address serves: `my car`, `Admin`, `_x`, a name longer than 255 characters.
- A `refresh_interval` in the allowed range that is not a whole number of seconds (`1500`).
- A `last_known_position_max_age` in the allowed range that is not a whole number of minutes (`90`).
- An object URL that is not an absolute address (`/api/van`).

A restore never changes them: `1500` stays `1500`, and a map named `my car` keeps its public address. The preview of the restore lists the warnings under `Ces valeurs seront restaurées avec la valeur par défaut indiquée, ignorées ou gardées telles qu'elles étaient enregistrées, comme l'indique chaque avertissement.`, each of them says `La valeur est restaurée telle qu'elle était enregistrée : corrigez-la ensuite dans l'administration, en enregistrant la carte ou l'objet avec une valeur acceptée.` (for a map name, `Le nom « my car » est restauré tel qu'il était enregistré, avec la même adresse publique : renommer la carte dans l'administration change cette adresse.`), and the same warnings are shown after the restore and printed by the console. So the `Initial` backup written after the import of `GEOLOC_OBJECTS` can be restored, like every backup written while the base holds one of these values.

Any other value that the import refuses still refuses the restore: a map name that the administration cannot open (a `/` or a `%2F`, `.`, `..`), two maps whose names differ only by case, an unknown day, a slot that crosses midnight, a refresh interval out of its range, an object without name.

The same rule applies to a `.json` file restored from a file (see [Restore from a file](#restore-from-a-file)). The import of the page `Export et import` and `app:configuration:import` keep refusing these four values.

### Restore from a file

The section `Restaurer depuis un fichier` of the page restores one file of 1 MB at most:

- A `.json` file downloaded with `Télécharger`, on this instance or on another one, whatever its key. An export of the page `Export et import` is accepted too.
- A `.json.enc` backup copied from the `backups/` directory of this instance or of another one, for example a copy kept outside the server, a file downloaded from a destination of `GEOLOC_BACKUP_DESTINATIONS` with your own SFTP client or S3 tool, or the attachment of a backup e-mail saved from your mailbox (see [Copies outside the server](#copies-outside-the-server)). The file is the same, byte for byte, as in `backups/`. It must be encrypted with the key of this instance: a file encrypted with another key, altered, or that is not a backup of this application is refused, and nothing changes. To use a backup of an instance with another key, download it with `Télécharger` on that instance and restore the `.json` file.

Choose the file, then click `Voir l'aperçu`. The file is checked like a backup of the list: the rules of an import (see [Values that refuse the import](configuration.md#values-that-refuse-the-import)), except for [the values a restore keeps](#values-a-restore-keeps), which a `.json` file follows too. A refused file shows its errors in the section, and nothing is kept. Otherwise the page `Restaurer le fichier de sauvegarde ?` shows the number of maps of the file and the same preview as the restore of a backup of the list. `Restaurer` runs the steps of [Restore](#restore), with the same `Avant restauration` and `Restauration` backups. `Annuler` forgets the file and shows `La restauration a été annulée : la configuration n'a pas changé.`

- While it waits for the confirmation, the file is stored encrypted with `GEOLOC_ENCRYPTION_KEY` in `GEOLOC_DATA_DIR/pending-imports`, like a file waiting for an import: the session holds only its random identifier, and the file is deleted at the confirmation, at `Annuler`, and when it is found older than one hour. A file restore and an import can wait at the same time, each with its own file.
- The confirmation is refused, and the file must be uploaded again, when the configuration was changed since the upload (`La configuration a changé depuis le dépôt du fichier : rien n'a été remplacé. Déposez à nouveau le fichier.`), or when the file has waited more than one hour (`Aucune restauration en attente : déposez à nouveau le fichier.`). When another file was uploaded in another tab since this preview, the confirmation is refused too, and the page shows the preview of that other file.
- A `.json` file holds the query parameters in clear: delete it once restored.
- For a `.json.enc` file larger than 1 MB, copy it into the `backups/` directory without changing its name, then restore it with `app:backup:restore` (see below). For a `.json` file larger than 1 MB, use `app:configuration:import` (see [From the console](administration.md#from-the-console)): the import refuses the four values of [the values a restore keeps](#values-a-restore-keeps), so such a file has no other way. Correct these values in the file before importing it.

### Backups from the console

The commands of this section run in `database` mode only. In `json` mode, they stop with an error (see [Errors of the console commands](#errors-of-the-console-commands)). `app:backup:send-to-destinations`, which sends the backups to the destinations, is described in [Send from the console](#send-from-the-console).

`app:backup:list` lists the backups from the newest to the oldest, with their identifier, date in UTC, reason (as in the file name), number of maps and size in bytes:

```bash
docker compose exec php bin/console app:backup:list
```

`app:backup:create` writes a `Manuel` backup. It prints `Backup <identifier> created.`, or says why no file was written: the configuration is the same as in the newest backup, or it holds no map (exit code 0), or an object cannot be decrypted, or the backup failed (exit code 1).

```bash
docker compose exec php bin/console app:backup:create
```

`app:backup:restore` restores the backup whose identifier it gets, with the steps of [Restore](#restore). Like `app:configuration:import`, it does not ask for a confirmation. It prints the warnings of the check, the values it kept as they were stored included (see [the values a restore keeps](#values-a-restore-keeps)), then the number of maps restored and the identifier of the `Avant restauration` backup. It exits with code 1 when the restore is refused or when the base cannot be read, and nothing is replaced:

```bash
docker compose exec php bin/console app:backup:restore 20261207T090000.123456Z-modification-2maps
docker compose exec php bin/console app:backup:restore 20261207T090000.123456Z-modification-2maps --without-prior-backup
```

Run `app:encryption:verify` to check that every backup can be decrypted with the current key (see [Check the encrypted values](#check-the-encrypted-values)).

### Copies outside the server

`GEOLOC_BACKUP_DESTINATIONS` copies every backup of `backups/` to one or more destinations: SFTP servers, or S3-compatible storages (Amazon S3, or another provider through its endpoint). The files are sent as they are, encrypted with `GEOLOC_ENCRYPTION_KEY`: no query parameter leaves the server in clear. Several destinations can be active at the same time, and each one gets every backup.

The variable is read in `database` mode only. Empty, its default, nothing is sent and nothing changes: no connection, no extra file, no section on the `Sauvegardes` page.

Backups can also be sent by e-mail, with `GEOLOC_BACKUP_EMAIL_RECIPIENTS`: one e-mail per new backup and per recipient, the encrypted file attached. It is a destination of its own, shown with the others on the `Sauvegardes` page, and it works differently on one point: nothing is rotated, since a mailbox is not a directory (see [By e-mail](#by-e-mail)). The sections below say where it differs.

#### Format

Each destination is a URL. Separate several destinations with spaces or line breaks, never with a comma or a semicolon, and write the whole value between single quotes in `.env`:

```bash
GEOLOC_BACKUP_DESTINATIONS='sftp://geoloc:the-password@backup.example.com:22/backups/geoloc-map?host_fingerprint=SHA256:xa9SRlo3HbqwLLtU2iPA2Fu+ibn0hM21gdpvxflxbHM s3://AKIAIOSFODNN7EXAMPLE:the-secret@my-backups/geoloc-map?region=eu-west-3'
```

The single quotes keep every character as typed: without them, Docker Compose reads a `$` in a password as the start of a variable and removes it, with the characters that follow. Inside the single quotes, the destinations can also be written on several lines. After a change, recreate the containers with `docker compose up -d`: `docker compose restart` keeps the old value.

SFTP, with a password or with a private key:

```
sftp://<user>:<password>@<host>[:<port>]/<directory>[?host_fingerprint=…]
sftp://<user>@<host>[:<port>]/<directory>?private_key=<path of the key in the container>[&passphrase=…][&host_fingerprint=…]
```

- The host is a name or an IP address, an IPv6 address between brackets. The port is `22` by default.
- The directory is the path that the SFTP user sees, inside its chroot when it has one. It must exist: the application does not create it. `/` alone is refused, since the backups of the directory are rotated. A final `/` is ignored. Write an `@` of the directory as `%40`: an entry holds one `@` as typed, the one before the host.
- A password and `private_key` cannot be given together.

| Parameter | Value |
|-----------|-------|
| `private_key` | Absolute path, in the container, of the private key file that replaces the password. See [Password or private key](#password-or-private-key). |
| `passphrase` | Passphrase of the key, with `private_key` only. |
| `host_fingerprint` | Fingerprint of the host key of the server, such as `SHA256:xa9SRlo3HbqwLLtU2iPA2Fu+ibn0hM21gdpvxflxbHM`. Recommended: see [Host fingerprint](#host-fingerprint). |

S3, on Amazon S3 or on another provider:

```
s3://<access key id>:<secret access key>@<bucket>[/<prefix>]?region=<region>
s3://<access key id>:<secret access key>@<bucket>[/<prefix>]?endpoint=<URL of the provider>[&region=<region>]
```

- The prefix is the folder of the bucket where the backups go, `geoloc-map` in `s3://…@my-backups/geoloc-map`. Its `/` at both ends are ignored. Without a prefix, the backups go to the root of the bucket. The prefix does not need to exist. Write an `@` of the prefix as `%40`: an entry holds one `@` as typed, the one before the bucket.
- Without `endpoint`, the destination is Amazon S3, at `https://s3.<region>.amazonaws.com`. A region whose address is different, such as the `cn-*` regions, needs `endpoint`.
- The `AWS_*` variables of the container, such as `AWS_ENDPOINT_URL`, `AWS_PROFILE` or `AWS_ROLE_ARN`, are ignored: only the URL counts.

| Parameter | Value |
|-----------|-------|
| `region` | Region of the bucket, such as `eu-west-3`: lowercase letters, digits and `-` only. Required without `endpoint`. With `endpoint`, `us-east-1` by default; give the region of the provider when it asks for one, such as `fr-par` at Scaleway. |
| `endpoint` | `http` or `https` URL of an S3-compatible storage, with its port if needed, without a user name or password: `https://s3.fr-par.scw.cloud`, `http://minio.example.com:9000`. |
| `path_style` | `true` or `false`. `true` addresses the bucket as `<endpoint>/<bucket>`, which most S3-compatible storages expect; `false` as `<bucket>.<host>`. `true` by default with `endpoint`, `false` without. |

No other parameter is accepted. A parameter given twice, or with an empty value, is refused too.

#### Special characters

The user name, the password, the access key, the secret, the directory, the prefix and the parameter values are percent-decoded. A character that has a meaning in a URL must be written as its code:

| Character | Write |
|-----------|-------|
| `/` | `%2F` |
| `@` | `%40` |
| `:` | `%3A` |
| `#` | `%23` |
| `?` | `%3F` |
| `%` | `%25` |
| space | `%20` |
| `&` and `=` in a parameter value, such as a passphrase | `%26` and `%3D` |

A `+` stays a `+`: it is not read as a space, so the `+` of an AWS secret or of a fingerprint needs no change. To encode a value, run for example:

```bash
python3 -c 'import sys, urllib.parse; print(urllib.parse.quote(sys.argv[1], safe=""))' 'the/password@2026'
```

#### Checks at startup

At each start in `database` mode, `app:configuration:prepare-source` reads every entry, without connecting to it (see [Startup in `database` mode](installation.md#startup-in-database-mode)). It stops the container when an entry does not follow the format above, for example when it is not a URL, has another scheme than `sftp` or `s3`, lacks its user name, password, private key, directory, access key, secret, or the region of Amazon S3, gives `/` as directory, a relative path for `private_key`, a port after the bucket name, an unknown parameter, or when two entries point to the same place (same type, host, port and directory, or same endpoint, bucket and prefix):

```
GEOLOC_BACKUP_DESTINATIONS entries 1 and 2 point to the same place (sftp://backup.example.com:22/backups/geoloc-map). Remove one of them. See docs/operations.md, section "Copies outside the server".
```

Two destinations joined by a comma or a semicolon would be read as one URL, with the second one, and its password, inside the directory, a parameter or the endpoint of the first one. The container stops instead. Every entry holds exactly one `@` as typed, between the credentials and the host or bucket: an entry with a second `@`, or without any, is refused. Write an `@` that belongs to a value as `%40` (see [Special characters](#special-characters)):

```
GEOLOC_BACKUP_DESTINATIONS entry 1: it holds no "@", or more than one. An entry holds exactly one, between the credentials and the host. Separate two destinations with a space or a line break, not with a comma or a semicolon. Write an "@" inside a value as %40. See docs/operations.md, section "Copies outside the server".
```

An entry is also refused when its host or bucket name holds another character than letters, digits, `.`, `-` and `_` (an IPv6 address goes between brackets), when its region holds another character than lowercase letters, digits and `-`, or when its endpoint is not an `http` or `https` URL, holds a user name or a password, or has a host with such another character.

The e-mail settings are checked at the same time, with their own rules (see [By e-mail](#by-e-mail)).

The messages name the entry by its position, from 1, and never quote it: they never show a password or a secret. An unknown parameter is not named either, since it can be the end of a passphrase whose `&` was not encoded: the message lists the accepted parameters.

#### Password or private key

A password is the simplest. For a private key:

1. Generate a key for this use only, without passphrase, on the server that runs the application, and add the public key to `~/.ssh/authorized_keys` of the SFTP user on the destination:

   ```bash
   ssh-keygen -t ed25519 -N '' -C geoloc-map-backups -f config/sftp-key
   chmod 600 config/sftp-key
   ```

2. The `config` folder is mounted read-only on `/etc/geoloc-map` in the `php` and `scheduler` services, so the key needs no other mount. The container runs as `root`, so it reads a file that only its owner can read. Never commit the key, and never copy it to a destination of the backups.
3. Give its path in the container: `sftp://geoloc@backup.example.com/backups/geoloc-map?private_key=/etc/geoloc-map/sftp-key`.

The key file is read at each send and at each test, never at startup: a missing or unreadable file never stops the website. The send fails with `private_key_unreadable`, and the `Sauvegardes` page shows `La clé privée ne peut pas être lue : vérifiez le fichier monté et sa phrase de passe.`

Prefer a key without passphrase. The application decrypts a key protected by a passphrase itself, in PHP, at each connection: about 6 seconds of processor with the default settings of `ssh-keygen`, and 17 seconds with a wrong passphrase, measured on a development machine, and longer on a small server. Each send and each test connects to each destination. A passphrase written in `.env`, next to a key file readable by its owner only, does not protect the key much more.

#### Host fingerprint

Without `host_fingerprint`, the application accepts any host key: a server that takes the place of the destination, for example after a DNS change, would receive the backups and the password. With it, a different key stops the send with `host_fingerprint_mismatch`, and the page shows `L'empreinte de la clé d'hôte ne correspond pas à celle configurée : le serveur a changé de clé, ou ce n'est pas le bon serveur.`

The application checks the `ED25519` key of the server when it has one, otherwise its `ECDSA` key, otherwise its `RSA` key. Give the fingerprint of that key, as printed by `ssh-keygen -lf`, second field:

```bash
# On the destination server: the most reliable
ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
# From another machine: compare the result with the fingerprint published by the provider
ssh-keyscan -t ed25519 -p 22 backup.example.com 2>/dev/null | ssh-keygen -lf -
```

```
256 SHA256:xa9SRlo3HbqwLLtU2iPA2Fu+ibn0hM21gdpvxflxbHM backup.example.com (ED25519)
```

The `SHA256:` form needs no encoding in the URL. An `MD5:` fingerprint (`MD5:aa:bb:…`) is accepted too. When the server changes its key, update the value.

#### Permissions on the destination

The application writes, lists and deletes files in the directory or the prefix, nothing else. It never reads a file back.

- SFTP: give the application a user of its own, limited to its directory (chroot), with the right to write, list and delete files in it.
- S3: the key needs `s3:PutObject`, `s3:ListBucket` and `s3:DeleteObject`, and not `s3:GetObject`: a key stolen from the server cannot download the backups. For a bucket used by this instance only:

  ```json
  {
    "Version": "2012-10-17",
    "Statement": [
      { "Effect": "Allow", "Action": "s3:ListBucket", "Resource": "arn:aws:s3:::my-backups" },
      { "Effect": "Allow", "Action": ["s3:PutObject", "s3:DeleteObject"], "Resource": "arn:aws:s3:::my-backups/geoloc-map/*" }
    ]
  }
  ```

  Each upload sends the ACL `bucket-owner-full-control`, the only value that a bucket with ACLs disabled, the default of Amazon S3, accepts. If the uploads are refused with `aws code AccessDenied` in the logs while the listing works, also allow `s3:PutObjectAcl`.

The key can delete the backups of its prefix, since the rotation needs it. To keep the copies even if the server is taken over, enable the versioning of the bucket, with a lifecycle rule that deletes the old versions after some time.

Give each instance its own directory or prefix: two instances that share one count the backups of the other one in their rotation, and delete them.

#### When the backups are sent

A send runs:

- After each save in the administration, a confirmed import, `Créer une sauvegarde` and each restore, once the response is sent: the page never waits for the destinations. Measured with an unreachable destination, a save answered in 0.01 to 0.12 second, and the error was logged about 5 seconds later.
- After each console command that writes a backup: `app:configuration:import`, `app:backup:create` and `app:backup:restore`. A start writes no backup and sends none.
- At each run of the `scheduler` service, whatever its result (see [Scheduled backups](#scheduled-backups)).
- With `app:backup:send-to-destinations` (see [Send from the console](#send-from-the-console)).

A save, `Créer une sauvegarde` or a command starts a send only when it writes a backup or finds the configuration identical to the newest one: a refused or failed save sends nothing.

Each send compares the names and sizes of the backups of `backups/` with those listed on the destination. It sends the backups that the destination lacks, or holds with another size, newest first; then it deletes the backups outside the [rotation](#remote-rotation); then it lists the destination again, and fails with `permission_denied` when a sent file is missing or has another size, or a deleted file is still there. Some SFTP servers refuse a delete without the SFTP client noticing it: this second listing does. Nothing records what was sent: a backup missed while a destination was unreachable is sent by the next send. An e-mail destination cannot list what it received: it records the last backup sent to each recipient instead (see [By e-mail](#by-e-mail)).

A backup that cannot be read in `backups/`, or that the destination refuses, does not stop the send: the other backups are sent and the rotation runs. The send then ends as failed, with the cause of the first failure, and the next send tries that backup again. A failure that concerns the whole destination (`unreachable`, `authentication_refused`, `private_key_unreadable`, `host_fingerprint_mismatch`, `directory_not_found`, `bucket_not_found`, `mail_server_unreachable`, `mail_authentication_refused`) stops the send to that destination at once. A recipient whose address the mail server refuses (`recipient_rejected`) stops only that recipient for the send (see [By e-mail](#by-e-mail)); any other refusal of the mail server (`mail_rejected`) stops the whole destination.

The send after a save or a command has a budget of 10 seconds: no operation (listing, sending or deleting a file, sending an e-mail) starts after 10 seconds. An S3 request and an e-mail last 8 seconds at most. On S3, a connection gives up after 5 seconds. On SFTP, each wait for the server gives up after 5 seconds, but an operation of several exchanges, such as sending a large file, can last longer. When the budget is spent before an operation starts, the destination stops, a warning is logged, its `Dernier envoi réussi` and `Dernière erreur` lines do not change (unless a backup already failed in this send, which then ends as failed), and the next send continues. The destinations run in order of their last attempt, the least recent first, so a slow destination cannot keep the others from getting the backups run after run. The scheduled run and `app:backup:send-to-destinations` have no budget: they send everything.

One send runs at a time, through the lock file `sf.backup-destination-sync.….lock` of `backups/`. A save made during a send does not start another one: the running send makes a new pass for the new backup, up to three passes. The scheduled run and `app:backup:send-to-destinations` wait up to 60 seconds for the running send to end. After that, the scheduled run logs `Backup destinations: a synchronization is already running` and the next run sends the backups, and the command fails with `Another send to the destinations is running: the backups were not sent. Run the command again once it has ended.`. A backup written just as a send ends waits for the next save, scheduled run or command. Each pass compares every destination with the backups that `backups/` held when the pass started. When a send ends, after its third pass or on its budget, while a backup was written during its last pass, the destinations that this pass completed do not hold this backup: a warning is logged for each of them, their `Dernier envoi réussi` line does not change, and the next save, scheduled run or command sends the backup.

#### Remote rotation

On each destination, the application keeps the newest `GEOLOC_BACKUP_RETENTION_COUNT` backups among those of `backups/` and those already on the destination. It sends the backups of this set that the destination lacks, and deletes from the destination the backups outside this set. It never deletes a backup because it is missing from `backups/`.

- Most of the time, a destination holds the same backups as `backups/`.
- After the loss of the volume, the older copies on the destination stay: each new backup, such as the `Initial` backup written after the import of `GEOLOC_OBJECTS` into the new base, replaces the oldest one only. Download one of them and restore it (see [Restore from a file](#restore-from-a-file)).
- A backup deleted with `Supprimer` stays on the destination until newer backups push it out. It is not sent again either.
- After a lower `GEOLOC_BACKUP_RETENTION_COUNT`, the next send deletes the extra backups of the destination.
- Only the files named like a backup, directly in the directory or under the prefix, are counted, sent or deleted. Any other file, and any sub-directory, is left alone, the test file of `Tester la destination` included.
- An e-mail destination has no rotation: the application never deletes a mail.

#### By e-mail

`GEOLOC_BACKUP_EMAIL_RECIPIENTS` sends each new backup by e-mail, as an attachment: the same encrypted `.json.enc` file as in `backups/`. It suits an instance with no SFTP server or S3 storage, and adds a copy that does not depend on the server. It is read in `database` mode only. Empty, its default, no e-mail is sent and nothing changes.

Three variables, in `.env`:

| Variable | Value |
|----------|-------|
| `GEOLOC_BACKUP_EMAIL_RECIPIENTS` | The addresses that receive the backups, bare (`admin@example.com`, no `Name <…>`), separated by spaces, commas or line breaks. The case is ignored; an address given twice is refused. |
| `GEOLOC_BACKUP_EMAIL_SENDER` | Required with the recipients: one bare address, the sender of the e-mails. Most mail servers refuse an unknown sender, so use an address that the server of `MAILER_DSN` accepts. |
| `MAILER_DSN` | The mail server, as a Symfony mailer DSN: `smtp://user:password@smtp.example.com:587`, or `smtps://user:password@smtp.example.com:465` for a server that expects TLS from the first byte. The default, `null://null`, sends nothing and is refused when recipients are set. |

```bash
GEOLOC_BACKUP_EMAIL_RECIPIENTS='admin@example.com backup@example.com'
GEOLOC_BACKUP_EMAIL_SENDER='geoloc-map@example.com'
MAILER_DSN='smtp://geoloc-map%40example.com:the-password@smtp.example.com:587'
```

Keep the single quotes, for the reason given in [Format](#format). The user name and the password of `MAILER_DSN` are percent-decoded: write a character that has a meaning in a URL as its code, such as `%40` for the `@` of a user name that is an address (see [Special characters](#special-characters)). Only SMTP is documented here. After a change, recreate the containers with `docker compose up -d`.

With the `scheduler` service, the e-mails of a scheduled run use the same three variables: it reads `.env` like the `php` service.

##### What an e-mail holds

One e-mail per backup and per recipient, sent from `GEOLOC_BACKUP_EMAIL_SENDER` to that recipient alone: the recipients do not see each other, and an address that the mail server refuses does not keep the others from receiving the backup. Its subject is `Sauvegarde geoloc-map – <instance> – <date>`. Its text, in French, gives the instance, the date and time zone, the reason, the number of maps and how to restore it. The backup is attached under its own file name, for example `20261207T090000.123456Z-modification-2maps.json.enc`. The attachment is encrypted: without `GEOLOC_ENCRYPTION_KEY` of the instance, nobody can read it. To restore it, save the attachment and use `Restaurer depuis un fichier` (see [Restore from a file](#restore-from-a-file)).

The instance is the first address of `SERVER_NAME`, without its scheme, port and path: `https://carte.example.fr` gives `carte.example.fr`. When `SERVER_NAME` is empty or holds no host name (`:80`), it is the host name of the server. The `scheduler` service reads `SERVER_NAME` from the same `.env`, so the e-mails of a scheduled run name the same instance.

##### Which backups are sent

The application keeps in `GEOLOC_DATA_DIR/backup-destination-status.json`, under the single key `email://`, one record per recipient under `recipients`, whatever the list of recipients: the identifier of the last backup sent to it (`lastSentBackupId`), the first backup refused to a recipient that never received one (`firstMissedBackupId`), and the date of its last refusal (`lastRefusedAt`). A send mails each recipient the backups newer than its own identifier, and saves the identifier after each e-mail accepted by the mail server:

```json
"email://": {
  "lastAttemptedAt": "2026-12-07T03:00:00.000000Z",
  "lastSucceededAt": "2026-12-07T02:00:00.000000Z",
  "lastFailedAt": "2026-12-07T03:00:00.000000Z",
  "lastFailure": "recipient_rejected",
  "recipients": {
    "admin@example.com": {"lastSentBackupId": "20261207T020000.123456Z-modification-2maps", "firstMissedBackupId": null, "lastRefusedAt": null},
    "backup@example.com": {"lastSentBackupId": null, "firstMissedBackupId": "20261207T020000.123456Z-modification-2maps", "lastRefusedAt": "2026-12-07T03:00:00.000000Z"}
  }
}
```

- The first send to a recipient, when no identifier is saved yet, mails the newest backup only, not the whole history: it checks the setup without filling the mailboxes with up to `GEOLOC_BACKUP_RETENTION_COUNT` e-mails. It happens at the first start with recipients, for a recipient added to the list for the first time, and after the loss of the status file. A change of order or of case does not count.
- A change of the list of recipients keeps the dates (`Dernier envoi réussi` and `Dernière erreur`) and the record of each recipient. Only a `recipient_rejected` error goes once no recipient of the list is refused: `Dernière erreur` then reads `aucune`. The record of a recipient removed from the list stays in the entry, so a recipient removed then added again, or shared by two containers with different lists, receives no backup twice: back in the list, it receives every kept backup newer than the last one it received, oldest first, in one e-mail each, so up to `GEOLOC_BACKUP_RETENTION_COUNT` e-mails in one send. A new or corrected address has no record: it receives the newest backup only.
- Then, one e-mail per new backup and per recipient. A save that changes nothing writes no backup, so it sends nothing.
- A recipient whose address the mail server refuses for good (`recipient_rejected`: a `5xx` answer to the `RCPT TO` command, for example an address with a typing mistake) receives nothing more during this send, and the other recipients receive their e-mails. The send ends as failed with `recipient_rejected`, the log names the address, and the `Sauvegardes` page names it under `Dernière erreur`. At each following send, the refused recipient is tried again with every backup it missed. To correct an address, change it in `GEOLOC_BACKUP_EMAIL_RECIPIENTS`: the corrected address, being a new address, receives the newest backup only, and the page stops naming the refused one. The same address accepted again by the mail server receives the backups that it missed, oldest first, in one e-mail each.
- Any other answer of the mail server is not about one address and stops the whole destination with `mail_rejected`, without naming a recipient: a refused sender, a busy or rate-limited server (`421`), a temporary error (`4xx`, also at `RCPT TO`, for example greylisting), a message too large. The next send tries again.
- After a failure of the whole destination (mail server unreachable, authentication refused, message refused, time limit), the next send mails every backup newer than the last one sent to each recipient, oldest first, one e-mail each. The recipients are served from the least behind to the most behind: a corrected address that catches up on many backups does not keep the others from the newest one when the time budget runs out. The send stops at that failure, so a saved identifier only moves over a series of backups with no gap, and no e-mail is sent twice to a recipient. A backup deleted from `backups/` before it was sent, with `Supprimer` or by the retention, is skipped.
- A backup recorded while a send runs is sent by the next one. The time budget, the lock and the passes are those of the other destinations (see [When the backups are sent](#when-the-backups-are-sent)).
- A change of `GEOLOC_BACKUP_EMAIL_SENDER` or of `MAILER_DSN` keeps the identifiers: the address of the mail server never reaches the status file, the page or the logs.

"Sent" means accepted by the mail server: the application does not know whether the e-mail reached the mailbox. Check a new setup with `Envoyer un e-mail de test` (see [The destinations on the "Sauvegardes" page](#the-destinations-on-the-sauvegardes-page)), and look in the spam folder.

Every e-mail send stops after 8 seconds in total, from the connection to the end of the dialogue (`QUIT`), whatever started it: the send after a save, the scheduled run, `app:backup:send-to-destinations` and `Envoyer un e-mail de test`. The send after a save also stops an e-mail when its budget of 10 seconds is spent. In both cases the failure is recorded as `mail_server_unreachable` and shows in `Dernière erreur`, and the backup stays unsent until the next send. So a very large backup over a slow link can fail when it needs more than 8 seconds: the next run tries it again. A `timeout` option of `MAILER_DSN` only shortens each wait. The look-up of a host name by the system is not counted in the 8 seconds.

##### Checks of the e-mail settings at startup

At each start in `database` mode, `app:configuration:prepare-source` checks the three variables when `GEOLOC_BACKUP_EMAIL_RECIPIENTS` is not empty, without connecting to the mail server. It stops the container when a recipient is not a bare address, an address is given twice, the sender is empty or not a bare address, `MAILER_DSN` is not a valid DSN, or `MAILER_DSN` sends nothing (`null://null`, which would make every send and every test succeed with no e-mail at all):

```
GEOLOC_BACKUP_EMAIL_RECIPIENTS: recipient 2 is not a valid e-mail address. Give bare addresses such as "admin@example.com", separated by spaces, commas or line breaks, without a display name. See docs/operations.md, section "By e-mail".
GEOLOC_BACKUP_EMAIL_SENDER: it is empty while GEOLOC_BACKUP_EMAIL_RECIPIENTS is set. Give the address the backups are sent from, such as "geoloc-map@example.com": most mail servers refuse an unknown sender. See docs/operations.md, section "By e-mail".
MAILER_DSN: it sends no mail ("null://null" is the default value) while GEOLOC_BACKUP_EMAIL_RECIPIENTS is set. Give the DSN of a mail server, such as "smtp://user:password@smtp.example.com:587". See docs/operations.md, section "By e-mail".
```

The messages name a recipient by its position, from 1, and never quote an address or `MAILER_DSN`. Without recipients, nothing is checked: `GEOLOC_BACKUP_EMAIL_SENDER` and `MAILER_DSN` can stay empty or at their default. An `email://` entry in `GEOLOC_BACKUP_DESTINATIONS` is refused: the recipients have their own variable.

#### The destinations on the "Sauvegardes" page

In the section `Copies hors du serveur`, after the frequency and the number of backups kept, the page shows one block per destination, in the order of `GEOLOC_BACKUP_DESTINATIONS`, then the e-mail destination, with its type, host and path (its recipients for the e-mail one), and never a user name, password, key or secret:

```
SFTP – backup.example.com:22 – /backups/geoloc-map
Dernier envoi réussi : 07/12/2026 03:00:00
Dernière erreur : aucune

Stockage S3 – s3.eu-west-3.amazonaws.com – /my-backups/geoloc-map
Dernier envoi réussi : jamais
Dernière erreur : 07/12/2026 03:00:05. Le bucket est introuvable : vérifiez son nom, la région et le point d'accès.

E-mail – admin@example.com, backup@example.com
Dernier envoi réussi : 07/12/2026 03:00:00
Dernière erreur : aucune
```

- `Dernier envoi réussi` is the date of the last send that left the destination with every backup of the rotation (for an e-mail destination, with no backup left to send), `jamais` before the first one.
- `Dernière erreur` is the date and cause of the last failed send, `aucune` when no send failed. It is highlighted while no send has succeeded since.
- The dates are in the time zone of the application. They are stored in `GEOLOC_DATA_DIR/backup-destination-status.json`, with the cause and nothing else, under the type, host, port and path of the destination (`email://` for the e-mail destination, with the last backup sent to each recipient): after a change of host or path, the destination starts again at `jamais`; a change of the recipients does not.
- The recipients are shown in lowercase and sorted. They are not secrets: they are in the logs too.
- Under `Dernière erreur`, an e-mail destination with refused recipients adds a highlighted line that names them, until each has received a backup again or has been removed from the list: `Destinataire refusé par le serveur d'envoi : bad@example.com. Corrigez l'adresse dans GEOLOC_BACKUP_EMAIL_RECIPIENTS : une adresse de nouveau acceptée reçoit les sauvegardes manquées, une nouvelle adresse reçoit la plus récente.` With several addresses: `Destinataires refusés par le serveur d'envoi : a@example.com, b@example.com. Corrigez les adresses dans GEOLOC_BACKUP_EMAIL_RECIPIENTS : une adresse de nouveau acceptée reçoit les sauvegardes manquées, une nouvelle adresse reçoit la plus récente.`

`Tester la destination` writes a test file named `.geoloc-map-destination-test-<32 hexadecimal characters>` in the directory or prefix, checks that the listing shows it with its size, deletes it, and checks that the listing no longer shows it. These are the operations of a send. The result reads `Test de la destination SFTP – backup.example.com:22 – /backups/geoloc-map.`, followed by `La destination répond : un fichier témoin a été écrit, listé puis supprimé.` or by the cause (see [Causes of failure](#causes-of-failure)).

- A test does not change the `Dernier envoi réussi` and `Dernière erreur` lines, and sends no backup.
- When the destination refuses the delete, the test file stays there: delete it by hand. It never counts as a backup.
- A test is limited to 5 per minute for the administrator account. The sixth answers `Trop de tests en une minute. Réessayez dans N secondes.` and does not connect.
- An expired form answers `Le formulaire a expiré. Rechargez la page et recommencez.`

For an e-mail destination, the button reads `Envoyer un e-mail de test`. It sends one e-mail per recipient, with no attachment, with the subject `Test de l'envoi des sauvegardes geoloc-map – <instance>` and a text that says it is a test. The result reads `Test de la destination E-mail – admin@example.com. L'e-mail de test a été accepté par le serveur d'envoi : vérifiez qu'il est arrivé chez chaque destinataire, indésirables compris.`, or the cause (see [Causes of failure](#causes-of-failure)). It tries every recipient: when the mail server refuses some of them, the result starts with `Destinataire refusé par le serveur d'envoi : bad@example.com.` (`Destinataires refusés par le serveur d'envoi : a@example.com, b@example.com.` for several) and goes on with the cause `recipient_rejected`. Any other failure, `mail_rejected` included, stops the test at the first recipient. The test changes neither the last send, nor the last error, nor the last backup sent, nor the record of a recipient, and shares the limit of 5 per minute.

#### Causes of failure

The cause is shown on the page, in French, and written in the logs and in the output of `app:backup:send-to-destinations` as the value of the first column:

| Value | Message on the page | What to check |
|-------|---------------------|---------------|
| `unreachable` | `La destination est injoignable (hôte introuvable, connexion refusée ou délai dépassé). Vérifiez l'hôte, le port et qu'ils sont accessibles depuis le conteneur.` | Host name, port, firewall of the destination, outgoing traffic of the server. |
| `authentication_refused` | `L'authentification a été refusée : vérifiez l'identifiant et le mot de passe, la clé privée ou la clé d'accès S3.` | User name and password, public key in `authorized_keys`, access key and secret (`InvalidAccessKeyId`, `SignatureDoesNotMatch`), region given to an S3-compatible storage. |
| `private_key_unreadable` | `La clé privée ne peut pas être lue : vérifiez le fichier monté et sa phrase de passe.` | The file mounted at the path of `private_key`, its format, its passphrase. |
| `host_fingerprint_mismatch` | `L'empreinte de la clé d'hôte ne correspond pas à celle configurée : le serveur a changé de clé, ou ce n'est pas le bon serveur.` | `host_fingerprint`, and whether the server changed its key (see [Host fingerprint](#host-fingerprint)). |
| `directory_not_found` | `Le répertoire configuré est introuvable sur la destination : créez-le ou corrigez le chemin.` | The SFTP directory, as the user sees it inside its chroot. |
| `permission_denied` | `Droits insuffisants ou espace plein : l'écriture, la liste ou la suppression d'un fichier a été refusée dans le répertoire ou le préfixe configuré.` | Rights of the SFTP user on the directory, free space, S3 policy (`aws code AccessDenied`). |
| `bucket_not_found` | `Le bucket est introuvable : vérifiez son nom, la région et le point d'accès.` | Bucket name, `region`, `endpoint`. |
| `mail_server_unreachable` | `Le serveur d'envoi est injoignable (hôte introuvable, connexion refusée ou délai dépassé). Vérifiez MAILER_DSN et que le serveur est accessible depuis le conteneur.` | Host and port of `MAILER_DSN`, `smtp` or `smtps` to match the port (587 with `smtp`, 465 with `smtps`), firewall of the server: many hosts block outgoing port 25. |
| `mail_authentication_refused` | `Le serveur d'envoi a refusé l'authentification : vérifiez l'identifiant et le mot de passe de MAILER_DSN.` | User name and password of `MAILER_DSN` (percent-encoded), and whether the provider asks for an application password. The log line gives the SMTP code (530, 534 or 535). |
| `mail_rejected` | `Le serveur d'envoi a refusé le message : vérifiez que l'adresse d'expéditeur est autorisée, les adresses des destinataires et la taille maximale des messages.` | `GEOLOC_BACKUP_EMAIL_SENDER` accepted by the server, sending limits of the provider, maximum message size. A `4xx` code is temporary: the next send tries again. The log line gives the SMTP code. |
| `recipient_rejected` | `Le serveur d'envoi a refusé l'adresse d'au moins un destinataire : corrigez-la dans GEOLOC_BACKUP_EMAIL_RECIPIENTS. Les autres destinataires reçoivent leurs e-mails.` | The address that the page and the log name, in `GEOLOC_BACKUP_EMAIL_RECIPIENTS`; an outside recipient can also be refused by a server that relays for its own domains only. The log line gives the SMTP code. |
| `unexpected` | `L'envoi a échoué pour une cause non reconnue : l'erreur est journalisée.` | The log line, which names the error classes, the AWS error code and the SMTP code. |

#### Logs

Each send writes JSON lines in the channel `backup_destination`, on the error output of the container that runs it: the `php` service after a save in the administration (`docker compose logs php`), the `scheduler` service after a scheduled run, or the terminal of a console command. The lines name the destination by its type, host, port and path:

```
Backup destination "sftp://backup.example.com:22/backups/geoloc-map": 1 backups sent, 1 deleted by remote rotation
Backup destination "sftp://backup.example.com:22/backups/geoloc-map" failed: unreachable (League\Flysystem\UnableToCheckDirectoryExistence < League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost < phpseclib3\Exception\UnableToConnectException)
Backup destination "s3://s3.eu-west-3.amazonaws.com/my-backups/geoloc-map" failed: bucket_not_found (League\Flysystem\UnableToListContents < League\Flysystem\UnableToListContents < AsyncAws\S3\Exception\NoSuchBucketException; aws code NoSuchBucket)
Backup destination "email://admin@example.com,backup@example.com": 2 e-mails sent
Backup destination "email://admin@example.com,backup@example.com": recipient "backup@example.com" refused: recipient_rejected (Symfony\Component\Mailer\Exception\UnexpectedResponseException; smtp code 550)
Backup destination "email://admin@example.com,backup@example.com" failed: mail_authentication_refused (Symfony\Component\Mailer\Exception\TransportException; smtp code 535)
Backup destination "sftp://backup.example.com:22/backups/geoloc-map": time budget of 10 s spent, the next run continues
Backup destination "sftp://backup.example.com:22/backups/geoloc-map": a backup recorded during this run was not sent, the next run sends it
Backup destinations: a synchronization is already running
Backup destination "sftp://backup.example.com:22/backups/geoloc-map" test: success
```

- A success is logged at level `INFO`, a failure at level `ERROR`, a spent budget and a backup recorded during the run and not sent at level `WARNING`. A test is logged at level `INFO`, with its result or its cause.
- `Backup destinations: the synchronization failed (…)` and `Backup destination "…": the send result could not be saved (…)` report a failure on the server itself, such as a `backups/` directory or a data directory that cannot be written.
- The lines never hold a user name, password, passphrase, access key, secret, URL of a request, `MAILER_DSN` or message of the SFTP, S3 or mail library: only the classes of the errors, the AWS error code and the SMTP code (`; smtp code 535`), which identify the cause. The recipients of an e-mail destination do appear.

#### Send from the console

`app:backup:send-to-destinations` runs a send at once, without time budget, after waiting up to 60 seconds for a running one. It suits a manual check, or a cron job on the host when the `scheduler` service is not used:

```bash
docker compose exec php bin/console app:backup:send-to-destinations
```

```
 sftp://backup.example.com:22/backups/geoloc-map: 2 sent, 0 deleted
 email://admin@example.com,backup@example.com: 1 sent, 0 deleted

 * s3://s3.eu-west-3.amazonaws.com/my-backups/geoloc-map: failed (bucket_not_found)

 [ERROR] 1 destination(s) did not receive every backup: the errors are logged.
```

The lines of the destinations that did not receive every backup and the final error go to the error output, the other lines to the standard output.

- Exit code 0: every destination holds the backups of its rotation (`Every destination holds the backups.`), or `GEOLOC_BACKUP_DESTINATIONS` and `GEOLOC_BACKUP_EMAIL_RECIPIENTS` are both empty (`GEOLOC_BACKUP_DESTINATIONS and GEOLOC_BACKUP_EMAIL_RECIPIENTS are empty: there is no destination to send the backups to.`). An e-mail destination always counts `0 deleted`: nothing is rotated.
- Exit code 1: a destination failed, a backup written during the send is missing on a destination (`…: 3 sent, 0 deleted, a backup recorded during the send is missing, the next run sends it`), an entry of `GEOLOC_BACKUP_DESTINATIONS` or an e-mail setting cannot be read (the message of [Checks at startup](#checks-at-startup) or of [By e-mail](#by-e-mail)), the send could not run at all (`The backups were not sent: the error is logged.`), another send still runs after the 60 seconds of waiting (`Another send to the destinations is running: the backups were not sent. Run the command again once it has ended.`), or the mode is `json`.

For example every hour, from the crontab of the host:

```bash
0 * * * * cd /path/of/geoloc-map && docker compose exec -T php bin/console app:backup:send-to-destinations >> /var/log/geoloc-map-backup-send.log 2>&1
```

The log lines of a console command go to its own error output, not to `docker compose logs php`: the line above keeps both in the same file. The exit code 1 lets a monitoring tool that watches the cron jobs report a failed destination. The entrypoint never runs this command.

## Back up the server files

The backups hold the maps only. To rebuild the server, keep a copy of these files too:

| What | Where | Holds |
|------|-------|-------|
| `.env` | The folder of `compose.yaml` | Every setting, and the encryption key and the hash of the password when they are set there. |
| `config/` | The folder of `compose.yaml` | `geoloc.json`, `site.caddy`, the certificates and the SFTP key, when you use them. |
| The base | The volume `geoloc_data` | The SQLite base, with the password hash stored in it, the backups of `backups/`, and the key file `encryption.key` when you use it. |
| The certificates | The volume `caddy_data` | The certificates that Caddy obtained. Without them, Caddy asks for new ones, within the limits of Let's Encrypt (see [HTTPS](installation.md#https)). |

Compose puts the name of the folder in front of the volume names: in a folder named `geoloc-map`, the volumes are `geoloc-map_geoloc_data` and `geoloc-map_caddy_data` (`docker volume ls` shows them). `compose.yaml` itself can be downloaded again.

`docker compose down` keeps the volumes. `docker compose down -v` deletes them: the base, the stored password hash, the backups, the key file and the certificates are lost.

### Back up

The settings, readable by you only:

```bash
(umask 077 && tar czf geoloc-map-settings-$(date +%Y%m%d).tar.gz .env config)
```

The certificates:

```bash
docker compose exec -T php tar czf - -C /data . > caddy-data-$(date +%Y%m%d).tar.gz
```

With `GEOLOC_CONFIG_STORAGE=database`, the base. A plain copy of `geoloc-map.sqlite` while the application runs can miss the changes that are still in `geoloc-map.sqlite-wal`. `VACUUM INTO` writes a complete copy while the application runs:

```bash
# Write a copy of the base in the data directory
docker compose exec php bin/console dbal:run-sql "VACUUM INTO '/app/var/data/geoloc-map-backup.sqlite'"

# Copy it to the host, then delete it from the data directory
docker compose cp php:/app/var/data/geoloc-map-backup.sqlite ./geoloc-map-$(date +%Y%m%d).sqlite
docker compose exec php rm /app/var/data/geoloc-map-backup.sqlite
```

`VACUUM INTO` fails when the target file already exists, so delete the copy after each backup.

The copy of the base holds the password hash stored in it, when there is one: restoring the copy restores that password too.

With the key file, copy the key too, readable by you only, and store it apart from the copies of the base (see [Key file](#key-file)):

```bash
(umask 077 && docker compose exec -T php cat /app/var/data/encryption.key > geoloc-map-encryption-key-$(date +%Y%m%d).txt)
```

Without a destination of the backups, copy the backups too:

```bash
docker compose cp php:/app/var/data/backups ./geoloc-backups-$(date +%Y%m%d)
```

The copy may also hold a lock file and `.tmp-` files, which you can ignore.

The copy of the base and the backups hold the query parameters encrypted with `GEOLOC_ENCRYPTION_KEY`. The settings archive holds `.env`, so it holds the key when the key is set there, and the copy of the key file holds it otherwise. Store them in different places: a copy of the base stored next to its key is not protected (see [Keep the key](#keep-the-key)). A copy of the whole volume holds the key file next to the base.

A JSON export is a readable copy of the configuration: it can be read and edited, and imported again, even with another key or another version of the image (see [Export and import](administration.md#export-and-import)). When it holds a value that the import refuses but a restore keeps (see [the values a restore keeps](#values-a-restore-keeps)), restore it in the section `Restaurer depuis un fichier` of the page `Sauvegardes`. It holds the query parameters in clear, so keep it readable by you only, in a place as safe as the key:

```bash
(umask 077 && docker compose exec -T php bin/console app:configuration:export > geoloc-export-$(date +%Y%m%d).json)
```

The export is refused when an object cannot be decrypted: check the key with `app:encryption:verify` first.

### Restore the server files

Restore the settings in the folder of `compose.yaml`:

```bash
tar xzf geoloc-map-settings-YYYYMMDD.tar.gz
```

Restore the certificates and the base with the application stopped. Replace `geoloc-map` with the name of your folder. Delete the `-wal` and `-shm` files, which belong to the old base:

```bash
docker compose down
docker run --rm -v geoloc-map_caddy_data:/target -v "$PWD":/backup alpine \
  tar xzf /backup/caddy-data-YYYYMMDD.tar.gz -C /target
docker run --rm -v geoloc-map_geoloc_data:/target -v "$PWD":/backup alpine \
  sh -c 'rm -f /target/geoloc-map.sqlite-wal /target/geoloc-map.sqlite-shm && cp /backup/geoloc-map-YYYYMMDD.sqlite /target/geoloc-map.sqlite'
docker compose up -d
```

The restored base needs the key it was encrypted with. A base that comes from another instance needs the key of that instance, in `GEOLOC_ENCRYPTION_KEY` or in the key file. After the loss of the volume, write the key file again before the start (see [Key file](#key-file)). The restored base also brings back the password hash stored in it: with `ADMIN_PASSWORD_HASH` empty, it is the password of `/admin`. After the restore, check that every value is readable:

```bash
docker compose exec php bin/console app:encryption:verify
```

To restore one `.json.enc` backup on another instance, for example after the loss of the server, the instance needs the same `GEOLOC_ENCRYPTION_KEY`. Download the `.json.enc` file from a destination with your own SFTP client or S3 tool, or take it from a copy, then upload it in the section `Restaurer depuis un fichier` of the `Sauvegardes` page (see [Restore from a file](#restore-from-a-file)), or copy it into the `backups/` directory of the instance without changing its name and run `app:backup:restore`:

```bash
docker compose cp ./geoloc-backups-YYYYMMDD/20261207T090000.123456Z-modification-2maps.json.enc php:/app/var/data/backups/
docker compose exec php bin/console app:backup:restore 20261207T090000.123456Z-modification-2maps
```

With another key, the backup cannot be decrypted: download it with `Télécharger` on the instance that wrote it, while that instance still runs, and restore the `.json` file in the section `Restaurer depuis un fichier`, or import it. To restore from a JSON export, import it from the administration or with `app:configuration:import` while the application runs: it replaces every map (see [Export and import](administration.md#export-and-import)). An export that holds a value of the import of `GEOLOC_OBJECTS` is refused by the import: restore it in the section `Restaurer depuis un fichier` instead.

## Security

### Behind a reverse proxy

By default, Caddy in the container receives the requests and handles HTTPS itself. Leave `TRUSTED_PROXIES` empty in that case. `SERVER_NAME` must then be a host name or start with `https://`: with `:80` or `http://...`, `/admin` answers 403.

When a reverse proxy (Traefik, nginx, a load balancer) receives the requests and forwards them to the container, set `TRUSTED_PROXIES` in `.env`, then recreate the container:

```bash
# The IP address of the proxy, as the container sees it
TRUSTED_PROXIES=172.18.0.2

# Or every private address range, when the proxy is on a private network such as a Docker network
TRUSTED_PROXIES=PRIVATE_SUBNETS
```

When `TRUSTED_PROXIES` is not set at all, the application reads `SYMFONY_TRUSTED_PROXIES`, the variable of the Symfony documentation. A `TRUSTED_PROXIES` set to an empty value does not read `SYMFONY_TRUSTED_PROXIES`.

The application then reads the client IP address and the protocol from the `X-Forwarded-*` headers that the proxy sends. Without `TRUSTED_PROXIES`:

- Every client has the IP address of the proxy. 5 failed attempts from anybody refuse the login for everybody for 15 minutes, and the logs show the IP address of the proxy.
- When the proxy handles HTTPS and forwards the requests in HTTP, the application sees HTTP requests and `/admin` answers 403 with `Connexion sécurisée requise`, even though the browser uses HTTPS.

The proxy must also send `X-Forwarded-Proto: https`, and its address must be in `TRUSTED_PROXIES`: the application trusts that header from a trusted proxy only. The log line `Administration: a request over HTTP was refused` tells that a request reached `/admin` without HTTPS.

The same applies to the setup address of an installation not configured yet: without `TRUSTED_PROXIES`, it reaches the application over HTTP, answers 403 with `Adresse de configuration désactivée`, and stops working until the next start. The proxy can also write the whole address, with its token, in its own access log: until the setup is saved, whoever reads that log can open the page (see [The setup address](installation.md#the-setup-address)).

Never set `TRUSTED_PROXIES` without a proxy in front of the container. A client could then send any IP address in `X-Forwarded-For`, change it at each attempt, and escape the limit of attempts.

To allow `/admin` from an internal network only, see [Restrict /admin to an internal network](#restrict-admin-to-an-internal-network).

### Restrict /admin to an internal network

The password and the limit of attempts already protect `/admin`. To keep the pages out of the Internet altogether, accept `/admin` from your own network only. The public maps stay open to everybody.

Apply the rule where the requests arrive first:

- With a reverse proxy in front of the container (see [Behind a reverse proxy](#behind-a-reverse-proxy)), write the rule on that proxy: an `allow` / `deny` pair on the location `/admin` in nginx, an IP allow list middleware on a router for `/admin` in Traefik. Caddy in the container only sees the address of the proxy, which is on your network, so a rule written there would let everybody in. Cover `/index.php/admin` too if the proxy forwards that path: it reaches the same pages.
- Without a proxy in front, Caddy in the container sees the address of the client and can apply the rule, as below.

A matcher such as `path /admin*` is not enough. It stops `/admin/login`, but not `/index.php/admin/login`: the web server hands the rest of that URL, `/admin/login`, to the application, which answers with the same pages. Match both with an expression on the URL as it was received, `{http.request.orig_uri.path}`, as in the steps below.

1. Write the rule in `config/site.caddy`, the file of extra Caddy directives (see [The `config` folder](installation.md#the-config-folder)). When the file already holds a `tls` line, add the rule below it:

   ```
   @adminFromOutside {
       expression {http.request.orig_uri.path}.matches('(?i)^/+(index\\.php/+)?admin(/|$)') && !client_ip('127.0.0.0/8', '::1/128', '10.0.0.0/8', '192.168.0.0/16')
   }
   respond @adminFromOutside "Forbidden" 403
   ```

   The expression matches `/admin` and what follows it, in any case, with repeated slashes, with or without the `/index.php` prefix. Replace the four address ranges with those of your network: loopback (for the commands run inside the container) and the private ranges. A request sent from the server host itself to the published port reaches the container with the address of the Docker network (`172.16.0.0/12`): add that range if you test from the host.

2. Make Caddy read the file, with this line in `.env`:

   ```bash
   CADDY_SERVER_EXTRA_DIRECTIVES=import /etc/geoloc-map/site.caddy
   ```

3. Recreate the container, then check from outside your network, from inside the container and on a public map:

   ```bash
   docker compose up -d
   curl -s -o /dev/null -w '%{http_code}\n' https://your-domain.example.com/admin/login
   curl -s -o /dev/null -w '%{http_code}\n' https://your-domain.example.com/index.php/admin/login
   docker compose exec php curl -s -o /dev/null -w '%{http_code}\n' --resolve your-domain.example.com:443:127.0.0.1 https://your-domain.example.com/admin/login
   curl -s -o /dev/null -w '%{http_code}\n' https://your-domain.example.com/my_car
   ```

   Expect `403`, `403`, `200` and `200`. The third command sends the request from inside the container, with the address `127.0.0.1`, over HTTPS. `/ADMIN/login` also answers 403 from outside, and 404 from inside, because the routes of the application are case-sensitive.

The rule covers `/admin/setup` too: open the setup address from your network, or add the rule once the setup is saved (see [The setup address](installation.md#the-setup-address)).

The value stays in `.env`: every later `docker compose up -d` keeps the restriction. After a change of `site.caddy` alone, `docker compose restart php` makes Caddy read it again.

### Secrets in `.env`

`.env` holds `APP_SECRET`, the encryption key and the hash of the password when they are set there, and the passwords of `GEOLOC_BACKUP_DESTINATIONS` and `MAILER_DSN`:

- Keep `.env` readable by you only (`chmod 600`), and the SFTP key file `config/sftp-key` likewise.
- With the key file, the key is in the volume `geoloc_data`, not in `.env`: anyone who can read the volume, or open a shell in the container, can read it (see [Key file](#key-file)).
- Never store `.env` on a destination of the backups, and never send it by e-mail: it holds the key that opens the backups.
- The application never shows and never logs the credentials of the destinations or `MAILER_DSN`: the `Sauvegardes` page, the messages and the logs show the type, the host and the path only. The recipients of the e-mails are not secrets: they appear on the `Sauvegardes` page, in the logs and in the status file.
- Like any environment variable, the values show in the output of `bin/console debug:container --env-vars`, to anyone with a shell in the container.
- A backup e-mail travels over the channel that `MAILER_DSN` sets: prefer a mail server that uses TLS. Nothing deletes the e-mails of a mailbox.

### Change the encryption key

The application cannot re-encrypt a base with a new key, so the change goes through an export: the import encrypts the query parameters again with the new key. Run the steps in a row: from step 4 to step 5, the objects that have query parameters are skipped on the public maps (see [Wrong key](#wrong-key)).

1. Check that the base is readable with the current key, and export the configuration. The file holds the query parameters in clear: keep it readable by you only.

   ```bash
   docker compose exec php bin/console app:encryption:verify
   (umask 077 && docker compose exec -T php bin/console app:configuration:export > geoloc-export.json)
   ```

2. Generate the new key (see [Generate a key](#generate-a-key)) and keep a copy of both keys.
3. Keep the old key as long as you keep the backups and their copies: a backup opens with the key it was written with only (see [Keep the key](#keep-the-key)).
4. Replace the key where it is set, then recreate the container. In `.env`, replace `GEOLOC_ENCRYPTION_KEY`, then run:

   ```bash
   docker compose up -d
   ```

   With the key file, replace its content with the new key, then restart. The new key is read from the terminal, so it stays out of the shell history:

   ```bash
   docker compose exec php sh -c 'read -r new_key && printf "%s\n" "$new_key" > /app/var/data/encryption.key && chmod 600 /app/var/data/encryption.key'
   docker compose restart
   ```

5. Check the file, import it and delete the copy in the container (see [From the console](administration.md#from-the-console)). The check shows the map with an object it cannot decrypt as modified: that is expected. When the import refuses the file because of a value of the import of `GEOLOC_OBJECTS` (a refresh interval of 1500 ms, a map named `my car`), restore the file in the section `Restaurer depuis un fichier` of the page `Sauvegardes` instead (see [Restore from a file](#restore-from-a-file)), with the box `Restaurer sans sauvegarder la configuration actuelle`: the objects of the base cannot be decrypted with the new key. Before the change, the other way out is to correct these values in the administration and to export again.

6. Check the base again, then delete the export:

   ```bash
   docker compose exec php bin/console app:encryption:verify
   rm geoloc-export.json
   ```

The import logs a warning that the newest older backup cannot be decrypted: the application could not compare it with the new configuration, and writes the `Import` backup anyway. `app:encryption:verify` run on `backups/*.json.enc` lists the backups of the old key as unreadable: that is expected. Remove the old key once the last backup and the last copy that need it are deleted.
