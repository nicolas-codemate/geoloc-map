# Administration and database mode

This guide covers the `database` source: the SQLite base, the encryption key, the administration under `/admin`, the export and import, and the backups. The `json` source and the format of the maps are in the [Configuration Guide](configuration.md).

- [Enable the administration](#enable-the-administration): the first start of a new installation.
- [Migrate a json deployment](#migrate-a-json-deployment) and [Roll back](#roll-back).
- Maps and their settings: [Manage maps](#manage-maps), [Manage time rules](#manage-time-rules) (the order of the rules, several slots in one rule), [Manage geolocated objects](#manage-geolocated-objects) and [Test a source](#test-a-source) before you save it.
- A whole configuration: [Export and import](#export-and-import), from the administration or from the console.
- Safety copies: [Backups](#backups) (when a snapshot is written, [Retention](#retention), [Restore](#restore)), [Copies outside the server](#copies-outside-the-server) and the optional [scheduler](#scheduled-backups) service that writes a snapshot every day.
- [When a change applies](#when-a-change-applies): what an open map page picks up and when.
- [Configuration source](#configuration-source), [Administration](#administration) and the other sections below: the reference.
- [Environment variables](#environment-variables): every variable of the administration, the backups and the reverse proxy, in one table.
- [Security](#security): reverse proxy, restriction of `/admin`, change of the encryption key.
- [Image version](#image-version): pin a version instead of `latest`.

## Enable the administration

This section starts a new installation in `database` mode with the administration enabled. To move a deployment that already serves maps from `GEOLOC_OBJECTS`, follow [Migrate a json deployment](#migrate-a-json-deployment) instead: it keeps the maps.

Without `GEOLOC_OBJECTS`, the base starts empty and the administration offers to create the first map. With `GEOLOC_OBJECTS`, the first start copies its maps into the base (see [Initial import](#initial-import)).

### With Docker Compose

The server is prepared as in the steps 1 to 3 of the [Deployment Guide](deployment.md#initial-deployment): `.env.prod.local` holds `SERVER_NAME` and `APP_SECRET`, and `compose.prod.yaml` runs the image you chose (see [Image version](#image-version)).

1. Generate the encryption key, without the container entrypoint (see [Generate a key](#generate-a-key)):

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml run --rm --no-deps --entrypoint php php bin/console app:encryption-key:generate
   ```

   Keep a copy of the key outside the server (see [Keep the key](#keep-the-key)).

2. Generate the hash of the password, without the container entrypoint too (see [Generate the password hash](#generate-the-password-hash)). The hash is printed on the `Password hash` line:

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml run --rm --no-deps --entrypoint php php bin/console security:hash-password
   ```

3. Add the three variables to `.env.prod.local`. The hash goes between single quotes (see [The "$" in the hash](#the--in-the-hash)):

   ```bash
   GEOLOC_CONFIG_SOURCE=database
   GEOLOC_ENCRYPTION_KEY=the-43-characters-of-the-generated-key
   ADMIN_PASSWORD_HASH='$2y$13$the-rest-of-the-printed-hash'
   ```

4. Start the containers. Compose creates the volume `geoloc_data`, which keeps the base and the snapshots when the container is replaced:

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml up -d
   ```

   Without `GEOLOC_OBJECTS`, the logs show `Initial import skipped: GEOLOC_OBJECTS holds no map to import.` (`docker compose -f compose.yaml -f compose.prod.yaml logs php`).

5. Open `https://your-domain.example.com/admin/login` and enter the password. The page `Cartes` lists the maps, or offers to create the first one.

Then restrict `/admin` to your network if it does not need to be public (see [Restrict /admin to an internal network](#restrict-admin-to-an-internal-network)).

### With docker run

Generate the key and the hash with the `docker run` commands of [Generate a key](#generate-a-key) and [Generate the password hash](#generate-the-password-hash), then start the container with the volume `geoloc_data` and the three variables. The hash goes between single quotes for the shell (see [The "$" in the hash](#the--in-the-hash)):

```bash
docker run -d \
  --name geoloc-map \
  -p 80:80 \
  -p 443:443 \
  -v caddy_data:/data \
  -v caddy_config:/config \
  -v geoloc_data:/app/var/data \
  -e SERVER_NAME="your-domain.example.com" \
  -e APP_SECRET="$(openssl rand -hex 32)" \
  -e GEOLOC_CONFIG_SOURCE=database \
  -e GEOLOC_ENCRYPTION_KEY="the-43-characters-of-the-generated-key" \
  -e ADMIN_PASSWORD_HASH='$2y$13$the-rest-of-the-printed-hash' \
  nicolascodemate/geoloc-map:<version>
```

Without the `-v geoloc_data:/app/var/data` volume, the base is lost when the container is replaced (see [Data directory](#data-directory)). Then open `/admin/login` as in the step 5 above.

## Migrate a json deployment

This section moves a deployment that serves its maps from `GEOLOC_OBJECTS` (`json` mode) to the `database` mode, so that you edit them in `/admin`. `GEOLOC_OBJECTS` is read once, to fill the base. It stays in place until the last step, so that going back stays possible (see [Roll back](#roll-back)).

1. Note what runs now, and keep a copy of the settings. A tag can move (`latest` with each push to the `main` branch, `X.Y` and `X` with each release of their line, see [Image version](#image-version)), a digest does not, so the digest is what lets you pull the same image again:

   ```bash
   docker image inspect --format '{{index .RepoDigests 0}}' "$(docker inspect --format '{{.Image}}' "$(docker compose -f compose.yaml -f compose.prod.yaml ps -q php)")"
   cp -p .env.prod.local .env.prod.local.before-database
   cp -p geoloc.json geoloc.json.before-database
   ```

   With `docker run`, replace the inner command with the container name: `docker inspect --format '{{.Image}}' geoloc-map`. An image built on the server has no digest: note the git commit of the checkout instead. Skip the `geoloc.json` copy when `GEOLOC_OBJECTS` holds the JSON itself.

2. Mount the data volume. The `compose.prod.yaml` of this repository mounts `geoloc_data` on `/app/var/data`: after a `git pull`, check that the file you run holds the line `- geoloc_data:/app/var/data` under `volumes:` of the `php` service and `geoloc_data:` under the top-level `volumes:`. With `docker run`, add `-v geoloc_data:/app/var/data`. The volume stays empty until the new image starts.

3. Choose the new image: a version that has the `database` mode (see [Image version](#image-version)). Change the tag in `compose.prod.yaml` (and in the `scheduler` service, when it runs), then download it. The running container keeps its image until step 6:

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml pull
   ```

4. Add the three variables of [Enable the administration](#enable-the-administration) to `.env.prod.local` (or to the `-e` options): `GEOLOC_CONFIG_SOURCE=database`, `GEOLOC_ENCRYPTION_KEY` and `ADMIN_PASSWORD_HASH`, generated with the same commands. Leave `GEOLOC_OBJECTS` as it is.

5. Check the maps before the switch (optional). A `GEOLOC_OBJECTS` that works in `json` mode can be refused by the import, and the base then stays empty: every map would answer 404 until you correct it (see [A `GEOLOC_OBJECTS` that the `json` mode accepts can be refused](#a-geoloc_objects-that-the-json-mode-accepts-can-be-refused)). This one-off container runs the same import on a throwaway base in `/tmp` with the new image. The running container, the volume and the destinations of the backups are not touched:

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml run --rm --no-deps -e GEOLOC_DATA_DIR=/tmp/geoloc-check -e GEOLOC_BACKUP_DESTINATIONS= -e GEOLOC_BACKUP_EMAIL_RECIPIENTS= --entrypoint sh php -c 'SHELL_VERBOSITY=0 bin/console app:configuration-source:prepare > /dev/null && bin/console doctrine:migrations:migrate --no-interaction > /dev/null && bin/console app:configuration:import-initial'
   ```

   Expect `Initial import done: the maps of GEOLOC_OBJECTS are now stored in the database.`, then `Initial backup written: ...`. An `Initial import aborted` line comes after the errors that explain it: correct `GEOLOC_OBJECTS` first (see [Messages of the import](#messages-of-the-import)). The command exits with code 0 in every case: read its lines.

6. Start the new image. Recreate the container (`restart` keeps the old image and environment), then read the import lines:

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml up -d
   docker compose -f compose.yaml -f compose.prod.yaml logs php | grep "Initial"
   ```

   The first start imports the maps once and writes the first snapshot:

   ```
   Initial import done: the maps of GEOLOC_OBJECTS are now stored in the database.
   Initial backup written: 20261207T143450.335904Z-initial-2maps.
   ```

   Any other line is explained in [Initial import](#initial-import).

7. Check the public maps first, then the administration. Each map must answer 200 at its address, as before the switch:

   ```bash
   curl -s -o /dev/null -w '%{http_code}\n' https://your-domain.example.com/my_car
   ```

   Then open `https://your-domain.example.com/admin/login`: the page `Cartes` lists the same maps.

8. Once the maps are right, remove `GEOLOC_OBJECTS` from `.env.prod.local` and the mount of `geoloc.json` from `compose.prod.yaml`, keep the file as a copy, then recreate the container. The base is now the reference: the next starts log `Initial import skipped: the database already holds maps, GEOLOC_OBJECTS is ignored.` and the maps still answer 200.

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml up -d
   ```

From now on, a change of `geoloc.json` has no effect: edit the maps in the administration, or import a file (see [Export and import](#export-and-import)).

### Roll back

Going back to the `json` mode means serving the maps from a file again. The changes made in the administration are in the base, not in your old `geoloc.json`: export them first.

1. Export the configuration to the file that `GEOLOC_OBJECTS` will name. The file holds the query parameters in clear: keep it readable by you only. The export is refused when an object cannot be decrypted (see [Wrong key](#wrong-key)):

   ```bash
   (umask 077 && docker compose -f compose.yaml -f compose.prod.yaml exec -T php bin/console app:configuration:export > geoloc.json)
   chmod 600 geoloc.json
   ```

   The `umask` applies to a new file only: `chmod` also covers an existing `geoloc.json`, which the export overwrites.

2. Mount the file and name it: uncomment the `geoloc.json` volume line in `compose.prod.yaml`, and set `GEOLOC_OBJECTS=/app/geoloc.json` in `.env.prod.local`.

3. Choose the image, then recreate the container:

   - To keep the new image, set `GEOLOC_CONFIG_SOURCE=json` (or remove the line). `ADMIN_PASSWORD_HASH` is then ignored, and `/admin` answers 404.
   - To go back to the image noted in step 1 of the migration, change its tag or digest in `compose.prod.yaml` (`image: nicolascodemate/geoloc-map@sha256:...`, as printed by the command of that step). The older image does not read the database variables, so it ignores them.

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml up -d
   ```

4. Check that each map answers 200 and that `/admin/login` answers 404.

An image older than the `database` mode ignores `timeSlots`: it reads a rule that has them as open from `00:00` to `23:59` on its days. Before going back to such an image, replace the `timeSlots` of the exported file with one `startTime` and one `endTime`. A rule with a single slot is exported with `startTime` and `endTime`, so only the rules with several slots are concerned.

The volume keeps the base and the snapshots. If you go back to `database` later, the base still holds its maps and `GEOLOC_OBJECTS` is ignored: import the current file to bring the base up to date (see [Export and import](#export-and-import)).

## Configuration source

Two environment variables decide where the application reads the maps:

| Variable | Values | Default | Role |
|----------|--------|---------|------|
| `GEOLOC_CONFIG_SOURCE` | `json`, `database` | `json` | `json` reads `GEOLOC_OBJECTS` at each start. `database` reads the maps from a SQLite base. |
| `GEOLOC_DATA_DIR` | path | `var/data` | Directory of the SQLite base, `geoloc-map.sqlite`. A relative path starts from the project directory, `/app` in the Docker image, so the default is `/app/var/data`. Read in `database` mode only: the `json` mode ignores it, even when it is empty. |
| `GEOLOC_ENCRYPTION_KEY` | key | none | Key that encrypts the query parameters stored in the base. Required in `database` mode, ignored in `json` mode. See [Encryption key](#encryption-key). |

Without `GEOLOC_CONFIG_SOURCE`, the source is `json` and the application works as before: it runs no migration and creates no database file.

Any other value stops the container at startup, with a message that lists the accepted values:

```
Invalid value "sqlite" for GEOLOC_CONFIG_SOURCE. Accepted values: json, database.
```

The application does not read `DATABASE_URL`. A `DATABASE_URL` line left in an older `.env`, `.env.local` or `.env.prod.local` has no effect, and you can remove it.

### Startup in `database` mode

At each start, the container entrypoint runs three steps:

1. `app:configuration-source:prepare` checks `GEOLOC_CONFIG_SOURCE`, then checks `GEOLOC_ENCRYPTION_KEY` (see [Encryption key](#encryption-key)), `ADMIN_PASSWORD_HASH` (see [Administration](#administration)), `GEOLOC_BACKUP_RETENTION_COUNT` (see [Retention](#retention)) and `GEOLOC_BACKUP_DESTINATIONS` (see [Copies outside the server](#copies-outside-the-server)), `GEOLOC_BACKUP_EMAIL_RECIPIENTS`, `GEOLOC_BACKUP_EMAIL_SENDER` and `MAILER_DSN` (see [By e-mail](#by-e-mail)), and creates the data directory when it is missing. A missing or malformed key stops the container. A malformed `ADMIN_PASSWORD_HASH` stops the container too; an empty one does not. A `GEOLOC_BACKUP_RETENTION_COUNT` that is not a whole number of 2 or more stops the container. A `GEOLOC_BACKUP_DESTINATIONS` entry that cannot be read stops the container, and so do invalid e-mail settings when `GEOLOC_BACKUP_EMAIL_RECIPIENTS` is set (see [By e-mail](#by-e-mail)). The message names the entry by its position and never quotes it:

   ```
   GEOLOC_BACKUP_DESTINATIONS entry 1: unknown scheme "ftp", accepted: sftp, s3. Expected formats: "sftp://user:password@host:22/path", "sftp://user@host/path?private_key=/absolute/path/to/key", "s3://access-key-id:secret@bucket/prefix?region=eu-west-3", or "s3://access-key-id:secret@bucket/prefix?endpoint=https://s3.example.com" for an S3-compatible storage. See docs/administration.md, section "Copies outside the server".
   ```

   This step never connects to a destination or to the mail server: a wrong password, a missing directory or an unreachable host shows after the first send, on the `Sauvegardes` page and in the logs.
2. The Doctrine migrations create or update the tables of the base. The first start of a version with encryption also encrypts the query parameters already stored in clear.
3. `app:configuration:import-initial` runs the initial import, which checks `GEOLOC_OBJECTS` with the rules of every import (see [Initial import](#initial-import)), then writes the first snapshot of the configuration (see [Backups](#backups)). With `GEOLOC_BACKUP_DESTINATIONS` or `GEOLOC_BACKUP_EMAIL_RECIPIENTS`, a start that writes this snapshot sends it before the website starts: an unreachable destination makes the start longer, and never stops it.

Every `doctrine:migrations:*` command, at startup or run by hand, turns off the SQLite foreign keys while it runs. A migration that rebuilds a table then cannot delete the time ranges and objects of the maps.

### Initial import

The initial import copies the maps of `GEOLOC_OBJECTS` into the base, once:

- When the base already holds at least one map, the import does nothing and `GEOLOC_OBJECTS` is ignored. The changes made in the base are kept across restarts.
- When the base is empty, the import checks every value of `GEOLOC_OBJECTS` with the same rules as the import from the administration or the console (see the lists below). If one value is refused, no map is written and the base stays empty. Otherwise, all maps are written in one transaction.
- When `GEOLOC_OBJECTS` is empty or holds an empty list, the import does nothing and the base stays empty.
- When `GEOLOC_OBJECTS` cannot be read (variable missing, file missing, invalid JSON), no map is written and the base stays empty.
- The container starts in every case. A map that is not in the base answers 404. While the base is empty, every start runs the import again. To fill the base, correct `GEOLOC_OBJECTS` and recreate the container (`up -d`; a `GEOLOC_OBJECTS` file mounted in the container needs a `restart`), or import a corrected file from the administration or the console (see [Export and import](#export-and-import)).

The import writes one of these lines in the container logs. Before it, each warning and each error is logged on its own line, starting with `Initial import: `.

| Log line | Base after the import |
|----------|-----------------------|
| `Initial import done: the maps of GEOLOC_OBJECTS are now stored in the database.` | Holds the maps of `GEOLOC_OBJECTS` |
| `Initial import skipped: the database already holds maps, GEOLOC_OBJECTS is ignored.` | Unchanged |
| `Initial import skipped: GEOLOC_OBJECTS holds no map to import.` | Empty |
| `Initial import aborted: GEOLOC_OBJECTS holds invalid values, no map was imported. The errors are logged above.` | Empty |
| `Initial import aborted: GEOLOC_OBJECTS cannot be read, no map was imported. The error is logged above.` | Empty |

After an import, and at a start where the base holds maps but `backups/` holds no snapshot (the first start of an installation upgraded from a version without backups), the command writes an `Initial` snapshot (see [Backups](#backups)) and logs one more line:

| Log line | Meaning |
|----------|---------|
| `Initial backup written: <backup id>.` | The snapshot is written. |
| `Initial backup skipped: the configuration is identical to backup <backup id>.` | The newest snapshot already holds this configuration, for example when the base file was deleted but `backups/` kept. |
| `Initial backup skipped: the configuration holds no map.` | Nothing to save. |
| `Initial backup failed: the error is logged.` | No snapshot. The maps are imported anyway and the container starts. |

Once the base holds maps, it is the reference: the application serves the maps of the base, and a change in the base is visible at the next request, without a restart. To load a new `GEOLOC_OBJECTS` file into the base, import it from the administration or the console (see [Export and import](#export-and-import)): the import replaces every map, and the base does not need to be deleted.

#### Messages of the import

Every import (initial import, administration, console) gives its errors and warnings in French, the language of the administration forms. Each message starts with the place of the value in the file, with indexes that start at 0: `cartes[1]` is the second map of the file, `time_ranges[0]` its first time range. A message about the whole file starts with `fichier`:

```
cartes[1].time_ranges[0].days[2] : « Mondy » n'est pas un jour reconnu.
cartes[0].refresh_interval : L'intervalle de rafraîchissement doit être un nombre entier de secondes. (valeur lue : 1500 ms)
fichier : Le fichier ne contient aucune carte.
```

The messages name maps, objects, keys, days and times. They never show a URL or the value of a query parameter.

#### Values that refuse the import

The import refuses the whole file when one value breaks the rules of the [Configuration Parameters](configuration.md#configuration-parameters). It lists every refused value, one message each, and writes no map. Among them:

- The file is not valid JSON, is not a list of maps, or holds no map. A file uploaded in the administration is also refused above 1 MB; the console import has no size limit.
- The file starts with a byte order mark (BOM): saved as "UTF-8 with BOM" or in UTF-16. Save it again in UTF-8 without BOM; `json` mode refuses these files too.
- An entry of the list, a time range, a slot or an object is not a JSON object; `time_ranges`, `objects`, `days` or `timeSlots` is not a list; `query_params` is not an object.
- A value has the wrong type: a `mapName` or a `custom_message` that is not a string, a number written as a string, an `enable_sandbox` that is not `true` or `false`.
- A map without `mapName`, a malformed or reserved `mapName`, or two maps with the same name in any case.
- A latitude, a longitude or a zoom level out of its range, or a `refresh_interval` that is not a whole number of seconds from 1 to 86400 (`1500` is refused).
- A `last_known_position_max_age` that is not a whole number of minutes, in seconds, from 0 to 604800 (`90` is refused).
- A `custom_message` longer than 500 characters.
- A time range without day (missing `days` or empty list), or with an unknown day (`"Mondy"`) or a date that does not exist (`02-30`).
- A time that is not `HH:MM` from `00:00` to `23:59` (`18h00` and `24:00` are refused), a slot whose start is not before its end, a slot that crosses midnight (`22:00` to `06:00`), overlapping slots, `open` or `closed` in a slot, or an empty `timeSlots`.
- An object without name, two objects of the same map with the same name in any case, or an object that is not in sandbox mode and has no `url`, `latitude_json_path` or `longitude_json_path`, or a `url` that is not an absolute `http` or `https` address.
- An empty key in `query_params`, or a number too large to be stored (for example `1e999`) at any depth of a parameter value.

#### Values imported with a warning

The import accepts these values, logs or shows a warning, and stores the map as the `json` mode serves it:

- A missing `default_latitude` or `default_longitude` is stored as `0`, a missing `default_zoom_level` as `12`, a missing `refresh_interval` as `5000` ms, a missing `last_known_position_max_age` as `600` s, and a missing `objects` as no object.
- In a time range without `timeSlots`, a missing `startTime` is stored as `00:00` and a missing `endTime` as `23:59`.
- An unknown key of a map, a time range, a slot or an object is ignored. The warning names the key, never its value.
- The `start` and `end` keys of a time range are ignored, with a dedicated warning: an older version of `geoloc.example.json` used them by mistake. Use `startTime` and `endTime`.
- When a time range has both `timeSlots` and `startTime` / `endTime`, only `timeSlots` is kept.
- With `startTime` set to `open` or `closed`, `endTime` is ignored.

Without a warning: an empty `query_params` (`{}`) is stored as no parameter, and an empty `custom_message` is kept, so the map shows an empty message.

#### A `GEOLOC_OBJECTS` that the `json` mode accepts can be refused

The `json` mode skips or tolerates some of the values above, with a warning in the logs: it accepts a `refresh_interval` that is not a whole number of seconds (`1500`), a `last_known_position_max_age` that is not a whole number of minutes (`90`) and a URL that is not an absolute address, it skips a time range without day, a slot that breaks the rules, an object that breaks a rule, and it opens a slot that ends at `24:00` until midnight. It also serves a map without name, or a second map with the same name, that the import refuses. The import refuses them. A `GEOLOC_OBJECTS` that works in `json` mode, or that an earlier version imported, can then leave the base empty at the first start in `database` mode: every map answers 404 until a corrected file is imported. Read the `Initial import: ` lines of the container logs, correct the values they name (for example `23:59` instead of `24:00`, two slots instead of one that crosses midnight), then start the import again as described in [Initial import](#initial-import), or import the corrected file. A base that already holds maps is not affected.

### Redo the initial import

To load another file into a base that holds maps, import it from the administration or the console instead (see [Export and import](#export-and-import)): the import replaces every map, keeps the base, and shows a preview of the changes before anything is written. Redo the initial import only when the base itself must go.

Deleting the base loses every change made in it. Back it up first, or export the configuration (see the [Deployment Guide](deployment.md#backup-and-restore)). To go back to an earlier configuration, restore one of its snapshots instead (see [Backups](#backups)).

The volume also holds the snapshots of the configuration (`backups/`) and the imports waiting for a confirmation (`pending-imports/`). Deleting the whole volume deletes them too. Delete only the three base files to keep the snapshots.

1. Stop and remove the container.
2. Delete the base: the whole `geoloc_data` volume, or the files `geoloc-map.sqlite`, `geoloc-map.sqlite-wal` and `geoloc-map.sqlite-shm` in the data directory.
3. Start the container. The base is empty, so the import runs again from `GEOLOC_OBJECTS`.

With Docker Compose, Compose adds the project name in front of the volume name (`docker volume ls` shows it):

```bash
docker compose -f compose.yaml -f compose.prod.yaml down
docker volume rm geoloc-map_geoloc_data
docker compose -f compose.yaml -f compose.prod.yaml up -d
```

With `docker run`:

```bash
docker rm -f geoloc-map
docker volume rm geoloc_data
# then run the same `docker run` command again
```

### Data directory

- SQLite writes two files next to the base, `geoloc-map.sqlite-wal` and `geoloc-map.sqlite-shm`. The directory also holds `backups/`, the encrypted snapshots of the configuration (see [Backups](#backups)), and `pending-imports/`, the imports waiting for a confirmation (see [Import](#import)). The whole directory must persist and stay writable, not only the `.sqlite` file. Deleting the volume deletes the snapshots with the base.
- Mount a named volume on the data directory. `compose.prod.yaml` mounts the volume `geoloc_data` on `/app/var/data`. With `docker run`, add `-v geoloc_data:/app/var/data`. Without this volume, the base is stored in the anonymous volume of `/app/var`: it is lost when the container is replaced, and the initial import runs again from `GEOLOC_OBJECTS`.
- Keep `GEOLOC_DATA_DIR` under `/app/var`. At startup, the entrypoint gives the web server write access to `/app/var` only (`setfacl`). Do not use `/data`: it is the Caddy volume that stores the certificates.
- If you change `GEOLOC_DATA_DIR`, mount the volume on the new path.
- In development (`compose.yaml`), `/app/var` is an anonymous volume: the base survives `docker compose restart`, but not `docker compose down` followed by `up`.

### Encryption key

In `database` mode, the base stores the `query_params` of every object encrypted with the key of `GEOLOC_ENCRYPTION_KEY`. The `json` mode stores nothing and needs no key.

What the encryption covers:

- Covered: a copy of the volume, of the base file or of a backup that leaks without the configuration of the container. Without the key, the query parameters in the copy cannot be read.
- Not covered: someone who controls the running container. The key is in its environment and in its memory.
- Not covered: the other fields. The `url`, the names and the coordinate paths of the objects, and the fields of the maps, are stored in clear. Put the API keys and tokens in `query_params`, never in `url`.

The query parameters and the query strings of the source URLs are never written in the logs. An error about a source logs its URL without the query string.

#### Generate a key

A key is 43 base64url characters (letters, digits, `-` and `_`), which encode 32 bytes. `app:encryption-key:generate` prints a new key alone on the standard output, and a reminder about keeping the key on the error output.

When the container runs:

```bash
docker compose exec php bin/console app:encryption-key:generate
```

When the container does not run, for example because it refuses to start without a key, run the command without the container entrypoint. The entrypoint checks the key before any command, so it would stop the generation command too:

```bash
# Development
docker compose run --rm --no-deps --entrypoint php php bin/console app:encryption-key:generate

# Production with Docker Compose (reads .env.prod.local, so create this file first)
docker compose -f compose.yaml -f compose.prod.yaml run --rm --no-deps --entrypoint php php bin/console app:encryption-key:generate

# Production with docker run
docker run --rm --entrypoint php nicolascodemate/geoloc-map:<version> bin/console app:encryption-key:generate
```

Set the key in `.env.prod.local`, then recreate the container (see [Environment variables](#environment-variables)):

```bash
GEOLOC_ENCRYPTION_KEY=the-43-characters-of-the-generated-key
```

In `database` mode, the start stops when the key is missing or malformed. The container logs one of these messages:

```
GEOLOC_ENCRYPTION_KEY is empty. Database mode stores the API keys of the sources encrypted with this key. Generate one with "php bin/console app:encryption-key:generate", run without the container entrypoint (see docs/administration.md, section "Encryption key"), and set it in GEOLOC_ENCRYPTION_KEY.
GEOLOC_ENCRYPTION_KEY is not a valid key: 43 base64url characters encoding 32 bytes are expected. Generate one with "php bin/console app:encryption-key:generate", run without the container entrypoint (see docs/administration.md, section "Encryption key").
```

A key with a `+`, a `/`, a final `=` or a space is refused: generate it with the command above, not with another tool.

#### Keep the key

- Keep a copy of the key outside the server, in a password manager for example. If the key is lost, the stored query parameters are lost too. To recover, set a new key, then import the last export of the configuration (see [Export and import](#export-and-import)): the import replaces every map, even the maps whose objects cannot be decrypted, and the changes made since that export are lost. Without an export, [redo the initial import](#redo-the-initial-import) from `GEOLOC_OBJECTS`: every change made in the base is lost.
- Keep the key apart from the copies of the base. A copy of the base stored with its key is not protected. See the [Deployment Guide](deployment.md#backup-and-restore).
- Never store the key in the volume `geoloc_data` or in a file of the data directory, which hold the base and the snapshots that the key opens, nor on a destination of the backups or in the e-mails that carry them. Keep it in `.env.prod.local` (readable by you only, `chmod 600`) or in the secrets of your orchestrator.
- To restore a base that comes from another instance, use the key of that instance.
- The snapshots of `backups/` are encrypted with the key too (see [Backups](#backups)). A snapshot can only be read with the key it was written with: after a lost or changed key, the older snapshots stay listed, but they cannot be downloaded or restored. A downloaded snapshot or an export does not depend on the key.
- The application cannot change the key of a base that holds maps: with another key, the stored query parameters cannot be read. To change the key, follow [Change the encryption key](#change-the-encryption-key): export the configuration, set the new key and recreate the container, then import the exported file. The import encrypts the query parameters with the new key.

#### Wrong key

When the key is valid but does not match the base (key changed, base restored from another instance), the container starts. At each read of a map, every object whose query parameters cannot be decrypted is skipped, and an error is logged:

```
Geolocated object "Vehicle 001" (position 0) of map "fleet" cannot be decrypted and is skipped: Decryption failed. Check GEOLOC_ENCRYPTION_KEY.
```

The page answers normally and shows the other objects. When no object is left, it shows the message of the map for missing data (`custom_message`, or the default message). An open page logs the error again at each refresh, until the key is fixed. An object without `query_params` is never skipped.

#### Check the encrypted values

`app:encryption:verify` decrypts the query parameters of every object stored in the base, and every encrypted file given as an argument:

```bash
docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console app:encryption:verify
```

The file arguments are paths inside the container, such as the snapshots of the configuration (see [Backups](#backups)). To check every snapshot, let a shell inside the container expand the names:

```bash
docker compose -f compose.yaml -f compose.prod.yaml exec php sh -c 'bin/console app:encryption:verify /app/var/data/backups/*.json.enc'
```

When every value is readable, it prints a summary and exits with code 0:

```
[OK] Checked 4 stored geolocated object(s) and 0 file(s). Every value is readable.
```

When a value or a file cannot be read, it lists each one and exits with code 1:

```
 * Map "fleet": object "Vehicle 001" (position 0) cannot be decrypted: Decryption failed.

[ERROR] Checked 4 stored geolocated object(s) and 0 file(s). 1 cannot be read. Check GEOLOC_ENCRYPTION_KEY.
```

It also exits with code 1 when the key is missing or malformed, with the startup message above. In `json` mode, there is no base to check: without file arguments, the command prints `json mode: no database to check.` and needs no key. With file arguments, it needs the key in both modes.

The encryption uses the Symfony KeyManagement component. This component is experimental in Symfony 8.2, so the format of the encrypted values may change in a later version. Run `app:encryption:verify` before and after every update of the image. If values are readable before the update and not after, go back to the previous image. The JSON export is the way out: before the update, export the configuration (see [Export and import](#export-and-import)). If the values are not readable after the update, import that file: the import replaces every map and encrypts the query parameters again with the new image.

#### Upgrade from a version without encryption

1. Generate a key and set it in `.env.prod.local` before you pull the new image. In `database` mode, the new image does not start without a key.
2. Take a copy of the base (see [Backup](deployment.md#backup)).
3. Pull the new image and start it. At the first start, a migration encrypts the query parameters already stored. SQLite overwrites the space freed by the values in clear, so the base file does not keep them.
4. Run `app:encryption:verify`.

The copies of the base taken before the upgrade still hold the query parameters in clear: delete them, or keep them in a place as safe as the key.

The previous image cannot read the encrypted values, and the migration cannot be reverted: decrypting would write the secrets back in clear. To go back to the previous image, stop the container, then either restore the copy taken in step 2 (see [Restore](deployment.md#restore)) and start the previous image, or delete the base and start the previous image, which runs the initial import from `GEOLOC_OBJECTS` again (the changes made in the base are lost).

#### Limit

Encryption stops the reading of a copy of the base. It does not stop someone who can write in the base: an encrypted value copied from one object to another object stays readable, and the application then uses it as the query parameters of the second object.

## Administration

The administration pages are under `/admin`. They are protected by one password, the password of the administrator.

The administration is enabled when both conditions are true:

- `GEOLOC_CONFIG_SOURCE` is `database`.
- `ADMIN_PASSWORD_HASH` holds a bcrypt or argon2 hash.

Otherwise, every path under `/admin` answers 404. In `json` mode, `ADMIN_PASSWORD_HASH` is ignored.

`/admin` and every path under it never show a map, in both modes. A map named `admin` cannot be reached: rename it. Maps named `administrator` or `admin-fleet` are not affected.

In `database` mode, a value of `ADMIN_PASSWORD_HASH` that is not a complete hash stops the container at startup (see [The "$" in the hash](#the--in-the-hash)). An empty value does not stop the container: the administration is disabled.

`ADMIN_PASSWORD_HASH` is read when the container starts: after a change in `.env.prod.local`, recreate the container (see [Environment variables](#environment-variables)). When the hash is removed, `/admin` answers 404 again, also for an administrator who was logged in.

### Generate the password hash

When the container runs:

```bash
docker compose exec php bin/console security:hash-password
```

The command asks for the password without showing it, and prints the hash on the `Password hash` line. Do not give the password as an argument of the command: it would stay in the shell history.

Generate the hash with this command, not with another tool (`htpasswd`, PHP `password_hash()`...): for a password longer than 72 bytes, the bcrypt hash of another tool is accepted at startup, then every login is refused.

When the container does not run, for example because it refuses to start with a malformed hash, run the command without the container entrypoint. The entrypoint checks the hash before any command, so it would stop the hash command too:

```bash
# Development
docker compose run --rm --no-deps --entrypoint php php bin/console security:hash-password

# Production with Docker Compose (reads .env.prod.local, so create this file first)
docker compose -f compose.yaml -f compose.prod.yaml run --rm --no-deps --entrypoint php php bin/console security:hash-password

# Production with docker run
docker run --rm -it --entrypoint php nicolascodemate/geoloc-map:<version> bin/console security:hash-password
```

Set the hash in `.env.prod.local`, between single quotes, then recreate the container:

```bash
ADMIN_PASSWORD_HASH='$2y$13$the-rest-of-the-printed-hash'
```

### The "$" in the hash

A hash holds several `$` characters. Docker Compose and the Symfony `.env` files read `$name` as a variable: they replace it with the value of that variable, empty in most cases, and the hash is cut.

Write the hash as follows, according to the place where you set the variable:

| Where the variable is set | How to write the hash |
|---------------------------|-----------------------|
| `.env.prod.local` and the other `.env` files (`env_file` of Compose) | Between single quotes: `ADMIN_PASSWORD_HASH='$2y$13$the-rest-of-the-printed-hash'`. Double quotes do not protect the `$`. |
| `environment:` of a Compose file (`compose.prod.yaml`, `compose.override.yaml`) | Each `$` written `$$`: `ADMIN_PASSWORD_HASH: '$$2y$$13$$the-rest-of-the-printed-hash'`. Quotes do not protect the `$` there. |
| `docker run -e` | Between single quotes for the shell: `-e ADMIN_PASSWORD_HASH='$2y$13$the-rest-of-the-printed-hash'`. |
| `docker run --env-file` | The raw value, with no quotes and no `$$`: `ADMIN_PASSWORD_HASH=$2y$13$the-rest-of-the-printed-hash`. Docker does not read quotes in this file: they become part of the value and the hash is refused. |
| A form that sets the variable directly, such as `Add container` in Portainer or `Run` in Docker Desktop | The raw value as it is printed, like in `--env-file`: no quotes, no `$$`. |
| A Portainer stack | A Compose file: write `$$` as in `environment:`. |

The same rows apply to any other value that holds a `$`. To read the value the container received, run `docker compose -f compose.yaml -f compose.prod.yaml exec php printenv ADMIN_PASSWORD_HASH` (or `docker exec geoloc-map printenv ADMIN_PASSWORD_HASH` with `docker run`): it must be the whole hash, starting with `$2y$`.

When a `$` is read as a variable, Docker Compose shows a warning like this one in the terminal where you run `docker compose`. The warning is not in the container logs:

```
The "eIp2Cc2gicFNvHkXzCFl8" variable is not set. Defaulting to a blank string.
```

In `database` mode, the container then refuses to start, and logs this message:

```
ADMIN_PASSWORD_HASH is not a password hash: PHP does not recognize its format. A "$" in the value was probably read as a variable: in .env.prod.local and other .env files, wrap the value in single quotes; in a Compose file, write each "$" as "$$". Generate a hash with "php bin/console security:hash-password" (see docs/administration.md, section "The "$" in the hash"). Leave ADMIN_PASSWORD_HASH empty to disable the administration.
```

### Login

The login page is `/admin/login`. It asks for the password only. Every other path under `/admin` redirects to the login page until the administrator is logged in. The `Déconnexion` button of the administration pages logs the administrator out.

- After 5 failed attempts from the same client IP address, the login page refuses that address until 15 minutes have passed since its first attempt. The page then shows `Trop de tentatives de connexion. Réessayez dans quelques minutes.` The limit applies per IP address, not to the account: attempts from another address cannot lock the administrator out. IPv6 addresses of the same /64 network count as one address.
- A request that does not come from the login page (no valid CSRF token) is refused and does not count as an attempt: another website cannot use up the attempts of the administrator through their browser.
- Behind a reverse proxy, every client has the IP address of the proxy unless `TRUSTED_PROXIES` is set (see [Behind a reverse proxy](#behind-a-reverse-proxy)).
- The session is stored in the container. Recreating the container (`up -d` after a change, a new image) logs the administrator out. A login page left open during the recreation shows `Votre session a expiré. Rechargez la page et réessayez.`: reload the page and log in again.
- The session cookie is `HttpOnly`, `SameSite=Lax` and always `Secure`. HTTPS is mandatory for `/admin`: a request that reaches the application over HTTP answers 403 with the page `Connexion sécurisée requise`, before any session starts, and the log (channel `admin_authentication`) gets a warning. The public maps do not use a session and are not concerned.
- The attempts and the locks of the login limiter are cleaned by the application: a lock file is removed when the lock is released, and the web server deletes the expired entries of the limiter and of the position cache every 15 minutes. There is nothing to schedule, and the `scheduler` service is not needed.

Each login and each refused login writes one JSON line on the error output of the container (`docker compose logs php`), in the channel `admin_authentication`:

- `Administrator logged in.`, level `INFO`, with `client_ip`.
- `Administrator login refused.`, level `WARNING`, with `client_ip` and `reason` (for example `Invalid credentials.`, `Invalid CSRF token.` or `Too many failed login attempts, please try again in %minutes% minutes.`).

The password is never written in the logs.

### Manage maps

The home page of the administration, `/admin`, lists the maps in `database` mode, by name. Each row shows the current state of the map (`Ouverte` or `Fermée`, computed from its time rules when the page is displayed), the public address, the number of geolocated objects and of time rules, and the iframe code to embed the map in a website, with a button to copy it. Without any map, the page offers to create the first one.

The create and edit pages change the settings of a map: name, default latitude and longitude, default zoom level, refresh interval, duration of the last known position and custom message. Geolocated objects have their own pages, described in [Manage geolocated objects](#manage-geolocated-objects), and so do time rules, described in [Manage time rules](#manage-time-rules). Every value is checked when the form is sent:

| Field | Rule |
|-------|------|
| Name | 1 to 255 characters among letters, digits, `_` and `-`. It is part of the public address. `admin` (in any case) and any name starting with `_` are refused. Two names that differ only by case (`fleet` and `Fleet`) are the same name. |
| Latitude | A number from -90 to 90. |
| Longitude | A number from -180 to 180. |
| Zoom level | A whole number from 0 to 19. |
| Refresh interval | A whole number of seconds from 1 to 86400. It is stored in milliseconds, as `refresh_interval` of `GEOLOC_OBJECTS`. |
| Show the last known position for | A whole number of minutes from 0 to 10080 (7 days). It is stored in seconds, as `last_known_position_max_age` of `GEOLOC_OBJECTS`. `0` removes the marker of an object at the first failure of its source. |
| Custom message | 500 characters at most. Left empty, the map shows `Aucune donnée de géolocalisation`. |

A map imported with a refresh interval that is not a whole number of seconds (for example 1500 ms) is shown rounded up (2 s) in the edit form, with the stored value named under the field. Nothing changes until the form is saved, and rounding up never polls the source faster than configured.

Open map pages follow a saved change at their next refresh, except the default center, zoom level and refresh interval, which apply when the page is reloaded.

Renaming a map changes its public address: `/old_name` answers 404 and the iframes that use it show an error. The edit form refuses a new name until the box confirming the rename is checked.

Deleting a map shows a confirmation page with the number of objects and time rules deleted with it. The deletion needs that page: a request without its token is refused and deletes nothing. Its public address answers 404 at once. To get the map back, restore the snapshot written before the deletion (see [Backups](#backups)).

### Manage time rules

The time rules of a map decide when it shows its objects. The page `/admin/maps/{id}/time-rules` edits them: the list of maps and the edit page of a map link to it. It is the same data as `time_ranges` of `GEOLOC_OBJECTS`.

A map without rule is always open. Rules are evaluated from the first to the last, by priority: the first rule that has the current day among its days decides alone, even when the time is outside its slots. When no rule has the current day, the map is closed. Put the exceptions first. For example, place `Jours fériés : fermé` before `Du lundi au vendredi`: otherwise a public holiday that falls on a Wednesday follows the Wednesday hours. The buttons `Monter` and `Descendre` change the priority of a rule, `Ajouter une règle` and `Supprimer la règle` add and remove one.

The hours are read in the time zone of the application, shown at the top of the page. A rule has days and a mode.

Days of a rule (at least one, of any kind, in any combination):

| Kind | Entry | Example |
|------|-------|---------|
| Weekdays | Checkboxes `Lundi` to `Dimanche` | `Lundi`, `Mardi` |
| All public holidays | Checkbox `Tous les jours fériés` | `french_holidays` |
| Specific public holidays | Checkboxes, one per French holiday (including Easter Monday, Ascension and Whit Monday, whose date changes each year) | `easter_monday` |
| Annual dates | Text, `MM-JJ` separated by commas | `05-01, 12-24` |
| Precise dates | Text, `AAAA-MM-JJ` separated by commas | `2025-12-24` |

Modes of a rule:

- `Créneaux horaires`: the map is open during the slots of the rule, each with a start and an end, and closed the rest of the day. A rule has several slots to leave a break, for example `08:00` to `12:00` and `14:00` to `18:00`.
- `Ouvert toute la journée`: the map is open 24 hours on these days.
- `Fermé toute la journée`: the map is closed on these days.

Each rule shows its summary (for example `Du lundi au vendredi : 08:00 à 12:00 et 14:00 à 18:00`) when the page is displayed. A rule that no day can reach, because the rules above it already cover all its days, shows `Cette règle ne s'appliquera jamais`. It is a warning: the rules are saved anyway.

Above the rules, a sentence gives the state of the map when the page is displayed: `Actuellement ouverte` or `fermée`, the rule that decides it (`règle n° 2`, the same number as `Priorité 2`) or the reason there is none, then the next change, searched within one year (`Prochaine ouverture : lundi à 08:00.`). A closing is shown with the last open minute (`Prochaine fermeture : aujourd'hui après 18:00.`), since the end of a slot is included. The sentence is not updated while the page stays open: like the rule summaries, it disappears as soon as the rules are changed on the page, until they are saved. It is not shown after a refused save.

Every value is checked when the form is sent. Nothing is saved while one rule is refused, and the message appears in the rule concerned:

| Value | Rule |
|-------|------|
| Days | At least one day per rule. |
| Slots | At least one slot in `Créneaux horaires` mode, each with a start and an end. |
| Times | `HH:MM`, from `00:00` to `23:59`. |
| Slot | The start is before the end. A slot cannot cross midnight: for a night from `22:00` to `06:00`, enter two slots, `22:00` to `23:59` and `00:00` to `06:00`. |
| Slots of a rule | No overlap. The start and the end are included: `08:00` to `12:00` and `12:00` to `18:00` overlap. |
| Annual dates | The date exists. `02-29` is accepted and applies each 29 February; `02-30` is refused. |
| Precise dates | The date exists in that year: `2025-02-29` is refused. |

Saving replaces all the rules of the map, and the geolocated objects are not touched. The days of a rule are saved in a fixed form and order: weekdays from Monday to Sunday, then `french_holidays`, then the holidays, then the annual and the precise dates. A rule imported as `monday` or ` LABOR_DAY` is saved as `Monday` or `labor_day`, with the same meaning.

A rule imported with a slot that crosses midnight (for example `22:00` to `06:00`) is shown as it is, but saving it is refused until it is split into two slots. Open map pages follow a saved change at their next refresh.

### Manage geolocated objects

The edit page of a map lists its geolocated objects, in order, under the settings. `Ajouter un objet` opens the creation page; `Modifier` and `Supprimer` next to an object open its edit page and its deletion page. It is the same data as `objects` of `GEOLOC_OBJECTS`. A new object goes last, and the order of the list is the order of the markers on the public page. The order cannot be changed in the administration.

Each page reads only the object it works on. An object whose parameters cannot be decrypted (see [Wrong key](#wrong-key)) stays listed: its edit page redirects to the map with an error, and it can still be deleted.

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

Open map pages follow a saved change at their next refresh. Deleting an object shows a confirmation page, and the deletion needs it: a request without its token is refused and deletes nothing. Its marker disappears from open pages at their next refresh.

#### Test a source

In the form of a `Source HTTP` object, `Tester la source` calls the source with the values as typed, before anything is saved, and shows the result under the button. The test reads the same way as the public page (same URL, query parameters and coordinate paths), but it answers within 5 seconds at most, follows at most 3 redirects, and never reads or writes the position cache: it always calls the source. A secret parameter left empty uses its stored value; a value typed in the field is used instead. The name, the uniqueness of the name and the rows of the query parameters are not checked by a test, only the URL and the two paths, with the same messages as when the form is saved.

On success, the result shows the HTTP status, the duration, the latitude and the longitude read from the response, a link to see the point on OpenStreetMap, and the URL called. The response itself is never shown, only the names of the keys at the level where a path fails and the two values read. When the source sends back the value of a secret parameter in its response, that value reads `[masqué]` there too.

Otherwise, the result gives the cause:

| Message | Cause and hint |
|---------|----------------|
| `La source est injoignable` | Host not found, connection refused or no answer within 5 seconds. Check the address, and that it can be reached from the container, not only from your browser. |
| `Le certificat TLS de la source n'a pas pu être vérifié` | Often a server that does not send its full certificate chain. See `frankenphp/trusted-ca-certificates/README.md`. |
| `La source a répondu avec le statut HTTP 404` | Any HTTP error status. After a `401` or a `403`, the message adds `Vérifiez la clé d'API.` |
| `La réponse de la source est vide` | The source answered without any content, for example with a status `204`. The status and the content type received are shown. |
| `La réponse n'est pas du JSON` | Shows the content type received (`aucun` when the response has none), for example `text/html` for a login page. |
| `La réponse est du JSON, mais ni un objet ni une liste` | The response is a single JSON value (`null`, a text, a number, `true` or `false`): no position can be read in it. |
| `Le segment « lat » du chemin de la latitude … est introuvable` | A segment of the path does not exist. The message lists the keys present at that level, or says that the value before it is neither an object nor a list. |
| `La latitude reçue n'est pas un nombre` | The path leads to a value that is not numeric. The value is shown, cut at 100 characters. The same applies to the longitude. |
| `Coordonnée hors plage` | The path leads to a number that is not a position: a latitude outside -90 to 90, a longitude outside -180 to 180, or an infinite value (shown as `INF`, for example for `1e999`). The value is shown. |

A `Simulation` object has no source: the test is refused. The test is also refused, with the reason shown, when the form has expired (reload the page) or when the stored parameters of the object cannot be decrypted (see [Wrong key](#wrong-key)). When the test cannot be run at all, for example because the object or its map was deleted in another tab, the result reads `Le test n'a pas pu aboutir (statut 404). Rechargez la page.`

A test is limited to 10 per minute for the administrator account. The eleventh answers `Trop de tests en une minute. Réessayez dans N secondes.` and does not call the source.

Each test writes one JSON line on the error output of the container (`docker compose logs php`), in the channel `admin_source_test`, level `INFO`: `Geolocation source test of object "Truck" on map "my_car": success`, or the cause (`unreachable`, `tls_certificate`, `http_status`, `empty_body`, `not_json`, `json_neither_object_nor_list`, `coordinate_path_not_found`, `non_numeric_value`, `coordinate_out_of_range`), with the URL called, the HTTP status and the duration. The values of secret parameters, and every query string written in the URL of the source, are replaced by `[masqué]` or `[redacted]` in the result and in the logs, whose lines never carry the message of an error either. A user name and a password written in the URL (`https://user:password@host/…`) are sent to the source as basic authentication and read `[redacted]@` in the result and in the logs, including the lines the public page writes when a source fails.

### Export and import

The page `/admin/configuration`, `Export et import` in the menu, exports the configuration as a JSON file and imports one. The file has the format of `GEOLOC_OBJECTS`: an export can be used as `GEOLOC_OBJECTS` in `json` mode, to go back to the file mode at any time, or to fill the base of another instance.

#### Export

`Exporter` downloads `geoloc-map-configuration-YYYYMMDD-HHMMSS.json`, with every map, its time rules and its objects. A time rule with one slot is written with `startTime` and `endTime`, a rule with several slots with `timeSlots`.

The file holds the query parameters in clear, API keys and tokens included: this is what makes it usable as is. The page recalls it before the download. Treat the file like the key:

- Keep it readable by you only (`chmod 600`), out of shared folders, in a place as safe as the key.
- Delete it once used.

The export is refused when an object cannot be decrypted (see [Wrong key](#wrong-key)): the page names each map and object concerned, and nothing is downloaded. A file without these objects would delete them at the next import. Fix `GEOLOC_ENCRYPTION_KEY` first.

An export of a base filled by an earlier version can hold values that the import now refuses, such as a slot that ends at `24:00`. Importing that file again shows them: correct them in the file, or in the administration before exporting again.

The export is indented and writes every setting, default values included, so it can be larger than the file it came from. An export larger than 1 MB cannot be uploaded in the administration: import it with `app:configuration:import` (see [From the console](#from-the-console)).

#### Import

The import replaces the whole configuration with the maps of the file. It never merges: a stored map that is not in the file is deleted, with its objects and time rules.

1. Choose a JSON file, 1 MB at most (import a larger file [from the console](#from-the-console)), and click `Voir l'aperçu`. The file is checked with the rules of [Values that refuse the import](#values-that-refuse-the-import). A refused file shows every error, with its place in the file (see [Messages of the import](#messages-of-the-import)), and nothing is kept.
2. The preview lists the maps by name: added, modified, deleted, and the number of unchanged maps. A map of the file matches a stored map with exactly the same name, in the same case, since the name is the public address. The warnings of [Values imported with a warning](#values-imported-with-a-warning) follow. A stored map with an object that cannot be decrypted cannot be compared: it counts as modified, with a remark.
3. `Remplacer la configuration` replaces the configuration in one transaction. When anything fails, nothing is changed. `Annuler` forgets the file.

After the import:

- The public address of a map kept in the file does not change. A deleted map answers 404 at once. Open map pages follow the new configuration at their next refresh.
- Every map, time rule and object gets a new identifier, and the creation dates start again. An administration page left open on a map, its time rules or one of its objects answers 404: go back to the list of maps.
- An `Import` snapshot of the new configuration is written (see [Backups](#backups)). The configuration before the import is in the snapshot written before it: restore it to undo the import.

The confirmation is refused, and the file must be uploaded again, when the configuration was changed since the upload (in another tab or from the console), or when the file has waited more than one hour. When another file was uploaded in another tab since this preview, the confirmation is refused too, and the page shows the preview of that other file.

While it waits for the confirmation, the file is stored encrypted with `GEOLOC_ENCRYPTION_KEY` in `GEOLOC_DATA_DIR/pending-imports`. The session holds only its random identifier. The file is deleted at the confirmation, at `Annuler`, and when it is found older than one hour. The values of the file never stay in clear on the disk of the server.

After a lost key, the import is the way back: set a new key, then import the last export (see [Keep the key](#keep-the-key)), from the console when it is larger than 1 MB.

#### From the console

Both commands run in `database` mode only. In `json` mode, they stop with an error: the configuration is `GEOLOC_OBJECTS` itself.

`app:configuration:export` prints the JSON alone on the standard output, and its other lines on the error output. Run it with `-T`: without it, Docker merges both outputs and the warning ends up in the file. Create the file readable by you only:

```bash
(umask 077 && docker compose -f compose.yaml -f compose.prod.yaml exec -T php bin/console app:configuration:export > geoloc-export.json)
```

With a path as argument, the command writes the file inside the container instead, readable by its owner only. It fails, and writes nothing, when an object cannot be decrypted or when the path is a directory.

`app:configuration:import` reads a file inside the container, of any size: the 1 MB limit applies to the administration upload only. Copy the file into the container, check it with `--dry-run`, which shows the errors, the warnings and the preview without writing anything, then import it and delete the copy:

```bash
docker compose -f compose.yaml -f compose.prod.yaml cp geoloc-export.json php:/tmp/geoloc-import.json
docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console app:configuration:import /tmp/geoloc-import.json --dry-run
docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console app:configuration:import /tmp/geoloc-import.json
docker compose -f compose.yaml -f compose.prod.yaml exec php rm /tmp/geoloc-import.json
```

Without `--dry-run`, the command does not ask for a confirmation: it shows the preview and replaces the configuration at once. It exits with code 1 when the file is refused, and nothing is written.

### Backups

In `database` mode, the application keeps encrypted snapshots of the configuration, so that a wrong change, deletion or import can be undone. A snapshot holds every map, its time rules and its objects, in the format of an [export](#export), encrypted with `GEOLOC_ENCRYPTION_KEY`. The `json` mode writes no snapshot: the configuration is `GEOLOC_OBJECTS` itself.

With `GEOLOC_BACKUP_DESTINATIONS`, the application also copies every snapshot to SFTP servers or S3-compatible storages, so that the snapshots survive the loss of the volume or of the server (see [Copies outside the server](#copies-outside-the-server)).

#### When a snapshot is written

A snapshot is written after each successful save, never before it and never after a refused or failed one. Its reason is shown in the `Motif` column of the list and written in the file name:

| Reason | In the file name | Written |
|--------|------------------|---------|
| `Modification` | `modification` | After a save in the administration: a map created, edited or deleted, its time rules saved, an object created, edited or deleted. |
| `Import` | `import` | After an import confirmed in the administration, or run with `app:configuration:import` (never with `--dry-run`). |
| `Avant restauration` | `before-restore` | Just before a restore replaces the configuration: it holds the configuration that the restore replaces. |
| `Restauration` | `restore` | After a successful restore: it holds the restored configuration. |
| `Manuel` | `manual` | When the administrator clicks `Créer une sauvegarde`, or runs `app:backup:create`. |
| `Planifiée` | `scheduled` | At each run of the `scheduler` service, once a day by default (see [Scheduled backups](#scheduled-backups)). |
| `Initial` | `initial` | After the [initial import](#initial-import), and at a start where the base holds maps but `backups/` holds no snapshot, such as the first start of an installation upgraded from a version without backups. |

No file is written when:

- The configuration is the same as in the newest snapshot. The contents are compared, so saving a form without changing anything writes nothing. This applies to every reason except `Avant restauration`, which is always written: each restore keeps its own copy of the configuration it replaces. `Créer une sauvegarde` then shows `La configuration est identique à la sauvegarde du … : aucun fichier créé.`
- The configuration holds no map, for example after the deletion of the last map. The import refuses a file without any map, so such a snapshot could never be restored. The snapshot written before the deletion holds the map.

When a snapshot fails (full disk, permissions, an object that cannot be decrypted), the save itself is kept and the error is logged (`docker compose logs php`). The administration shows `Les modifications sont enregistrées, mais la sauvegarde automatique a échoué : l'erreur est journalisée.`, and `app:configuration:import` shows `The configuration is imported, but the backup failed: the error is logged.` The next save tries again. An object that cannot be decrypted (see [Wrong key](#wrong-key)) stops every snapshot until `GEOLOC_ENCRYPTION_KEY` is fixed or the object is deleted.

#### Where the snapshots are

- In `GEOLOC_DATA_DIR/backups`, so `/app/var/data/backups` in the Docker image, on the volume `geoloc_data`. The directory is readable by its owner only, and so is each file. The snapshots survive the recreation of the container, like the base.
- Deleting the volume (`docker volume rm`, `docker compose down -v`) deletes the snapshots with the base. They protect against a mistake in the administration, not against the loss of the server: send them out of the server with `GEOLOC_BACKUP_DESTINATIONS` or `GEOLOC_BACKUP_EMAIL_RECIPIENTS` (see [Copies outside the server](#copies-outside-the-server)), or copy them by hand (see the [Deployment Guide](deployment.md#automatic-snapshots)).
- One file per snapshot, named `<date>-<reason>-<number of maps>maps.json.enc`, with the date in UTC, to the microsecond: `20261207T090000.123456Z-modification-2maps.json.enc`. The name without `.json.enc` is the identifier of the snapshot, used by `app:backup:list` and `app:backup:restore`. A new snapshot is always named after the newest one, so the order of the names is the order of creation, even when the clock of the server goes back.
- Only the files named exactly this way are listed, downloaded, restored, deleted or counted by the retention. Any other file in the directory is left alone, and a renamed snapshot disappears from the list.
- A snapshot is written under a temporary name starting with `.tmp-`, then renamed once complete, so a snapshot interrupted halfway never shows in the list. A `.tmp-` file left by an interruption is deleted by the first snapshot written more than one hour later.
- The directory also holds a lock file, `sf.configuration-backup.….lock`. Every container that mounts the volume uses it, so two snapshots are never written at the same time. Leave it there. With `GEOLOC_BACKUP_DESTINATIONS`, a second lock file, `sf.backup-destination-sync.….lock`, keeps two sends to the destinations from running at the same time.
- The web server never serves this directory: Caddy serves `/app/public` only.

#### Retention

`GEOLOC_BACKUP_RETENTION_COUNT` sets how many snapshots are kept, `30` by default. Set it in `.env.prod.local`, then recreate the container:

```bash
GEOLOC_BACKUP_RETENTION_COUNT=50
```

- After each recording, the oldest snapshots beyond this number are deleted, whatever their reason, `Manuel` included. A recording is a save, `Créer une sauvegarde` or a scheduled run that writes a snapshot or finds the configuration identical to the newest snapshot. After a lower value, the extra snapshots are deleted at the next recording, written or not, not at startup.
- On each destination of `GEOLOC_BACKUP_DESTINATIONS`, the same number applies to the newest snapshots among those of `backups/` and those already on the destination, so a destination keeps its copies after the loss of the volume (see [Remote rotation](#remote-rotation)).
- The minimum is 2: a restore writes two snapshots, `Avant restauration` then `Restauration`, and with 1 the second would delete the first at once. Each restore uses up to two places of the retention: choose a number that keeps enough versions behind.
- In `database` mode, a value that is not a whole number of 2 or more stops the container at startup, with this message:

  ```
  GEOLOC_BACKUP_RETENTION_COUNT is "1": a whole number of 2 or more is expected (default 30). It is the number of configuration backups kept in GEOLOC_DATA_DIR/backups; a restore writes two of them.
  ```

#### Scheduled backups

The optional `scheduler` service of `compose.prod.yaml` writes a `Planifiée` snapshot once a day, at 03:00 by default. It runs in `database` mode only. The service is commented out: without it, no scheduled snapshot is written.

To enable it:

1. In `compose.prod.yaml`, uncomment the `scheduler` block. Keep the same image choice as the `php` service: `image: geoloc-map:latest` with the `build` block when `php` builds the image on the server, or `image: nicolascodemate/geoloc-map:<version>` without `build`, with the same tag as `php`, when `php` pulls it (see [Image version](#image-version)).
2. Optional: set `GEOLOC_BACKUP_SCHEDULE` in `.env.prod.local`.
3. Start it:

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml up -d
   ```

Once the block is uncommented, every command of the [Deployment Guide](deployment.md) (`pull`, `up -d`, `down`) handles both services. After a change in `.env.prod.local`, run `up -d`: `docker compose restart` keeps the environment of the old containers.

`GEOLOC_BACKUP_SCHEDULE` is a cron expression with five fields (minute, hour, day of the month, month, day of the week), read in Europe/Paris time, the time zone of the application, summer time included. Macros such as `@daily` are accepted too. Write the value between double quotes in `.env.prod.local`:

```bash
# Every day at 02:30
GEOLOC_BACKUP_SCHEDULE="30 2 * * *"
```

The `scheduler` service starts once the `php` service is healthy. It never runs the migrations or the initial import: the `php` service does. At startup, it checks its settings and prints the next run:

```
Scheduled backups: "0 3 * * *", next run on 08/12/2026 03:00:00 (Europe/Paris).
```

A value that is not a cron expression stops the `scheduler` service with exit code 1 and this message, then Docker starts it again and again until the value is fixed:

```
GEOLOC_BACKUP_SCHEDULE is "61 * * * *": a cron expression is expected, such as "0 3 * * *" (default, every day at 03:00 in the time zone of the server). It sets when the scheduler service writes a configuration backup.
```

In `json` mode, the service stops the same way:

```
GEOLOC_CONFIG_SOURCE is json: scheduled backups need database mode, there is no database to back up. Remove the scheduler service or switch to database mode.
```

The `php` service never reads `GEOLOC_BACKUP_SCHEDULE`: a wrong value never stops the website.

A run does what `Créer une sauvegarde` does: it writes a snapshot only when the configuration differs from the newest snapshot, or when there is no snapshot. It writes nothing when the configuration is the same or holds no map. The [retention](#retention) is applied after a snapshot written, and when the configuration is the same. A failure is logged, and the next run tries again. Each run writes one line in the logs, with its result (`created`, `identical-to-newest`, `empty-configuration`, `unreadable-configuration` or `failed`):

```bash
docker compose -f compose.yaml -f compose.prod.yaml logs scheduler
```

A run missed while the service was stopped is not caught up: the next run is at the next scheduled time.

With `GEOLOC_BACKUP_DESTINATIONS` or `GEOLOC_BACKUP_EMAIL_RECIPIENTS`, each run then sends to every destination the snapshots it lacks, whatever the result of the run, even when it wrote nothing: a destination that missed snapshots, because it was unreachable or because a send stopped on its time budget, gets them at the next daily run (see [Copies outside the server](#copies-outside-the-server)). The lines of this send are in the logs of the `scheduler` service.

The `Sauvegardes` page shows the state of the scheduled backups, read from `GEOLOC_DATA_DIR/scheduled-backup-run.json` (date and result of the last run, date of the next expected run, nothing of the configuration):

- `Exécution planifiée : non configurée.`: no `scheduler` service has started on this volume. A service stopped at startup by a wrong value shows this line too: only its logs say why.
- `Exécution planifiée : configurée, première exécution prévue le …`: the service started and has not run yet.
- `Dernière exécution planifiée : …`: the date and the result of the last run.
- `Exécution planifiée en retard : elle était prévue le …`: the expected run is more than one hour late. The service is stopped, starts again and again, or cannot store its result: read its logs. A restart does not move the expected date: the warning stays until the next run.

To disable the scheduled backups, comment the block again, remove the container, then delete the file of the last run, otherwise the page shows the `en retard` warning:

```bash
docker compose -f compose.yaml -f compose.prod.yaml up -d --remove-orphans
docker compose -f compose.yaml -f compose.prod.yaml exec php rm /app/var/data/scheduled-backup-run.json
```

Limits:

- Run one `scheduler` service only, without `--scale`. A second one adds nothing: it finds the configuration identical to the snapshot of the first one.
- Run the `scheduler` and `php` services on the same host, with the volume `geoloc_data` on a local disk. The SQLite base and the lock file of `backups/` do not work on a network volume such as NFS or SMB.

#### The "Sauvegardes" page

The page `/admin/backups`, `Sauvegardes` in the menu, lists the snapshots from the newest to the oldest, with their date (in the time zone of the application), reason, number of maps and size. The list reads the file names only: it never decrypts a snapshot.

- `Créer une sauvegarde` writes a `Manuel` snapshot at once, for example before a series of changes.
- `Télécharger` downloads `geoloc-map-backup-<identifier>.json`: the snapshot decrypted, in the format of an export. It holds the query parameters in clear, like an export: keep it readable by you only and delete it once used (see [Export](#export)). It can be imported on the page `Export et import`, or used as `GEOLOC_OBJECTS`. The download is refused when the snapshot cannot be decrypted (altered file, another key).
- `Restaurer` opens a confirmation page, then restores the snapshot (see [Restore](#restore)).
- `Supprimer` opens a confirmation page, then deletes the file. The deletion cannot be undone. It deletes the local file only: a copy already sent to a destination stays there until newer snapshots replace it (see [Remote rotation](#remote-rotation)).

Each action needs the token of its page: a request without it is refused and changes nothing.

With `GEOLOC_BACKUP_DESTINATIONS` or `GEOLOC_BACKUP_EMAIL_RECIPIENTS`, the section `Destinations externes` shows one block per destination, with the last send and the button `Tester la destination`, or `Envoyer un e-mail de test` for the e-mail destination (see [The destinations on the "Sauvegardes" page](#the-destinations-on-the-sauvegardes-page)).

#### Restore

A restore replaces the whole configuration with the maps of the snapshot, like an import: the same checks (see [Values that refuse the import](#values-that-refuse-the-import)), one transaction, nothing changed when anything fails, and the same consequences (see [Import](#import)): every map, time rule and object gets a new identifier, and open map pages follow the restored configuration at their next refresh. The confirmation page shows the date and the number of maps of the snapshot; there is no preview of the changes.

A restore runs these steps:

1. The snapshot is read, decrypted and checked. A snapshot that the current rules refuse shows every error on the confirmation page, and nothing changes. This can happen to a snapshot of a base filled by an earlier version, with values that the import now refuses (see [A `GEOLOC_OBJECTS` that the `json` mode accepts can be refused](#a-geoloc_objects-that-the-json-mode-accepts-can-be-refused)): download it, correct the file, and import it.
2. The current configuration is saved in an `Avant restauration` snapshot, even when it is the same as the newest snapshot. The success message names it (`L'état précédent est dans la sauvegarde « Avant restauration » du …`): restore that snapshot to undo the restore.
   - When the current configuration holds no map, there is nothing to lose: the restore goes on without this snapshot.
   - When this snapshot cannot be written (full disk, permissions, lock file), the restore is refused and nothing changes.
   - When an object of the current configuration cannot be decrypted, the restore is refused too: it would lose that object with no way back. Fix `GEOLOC_ENCRYPTION_KEY` first (see [Wrong key](#wrong-key)). To restore anyway and lose these objects, check `Restaurer même si la configuration actuelle ne peut pas être sauvegardée` on the confirmation page or in the section `Restaurer depuis un fichier`, or add `--without-prior-backup` in the console.
3. The configuration is replaced. When it was changed since step 1, in another tab or from the console, the restore is refused with `La configuration a changé pendant la restauration : rien n'a été remplacé. Recommencez.`, and nothing is replaced.
4. A `Restauration` snapshot of the restored configuration is written, unless the newest snapshot already holds it, so the restored configuration is the newest version in the list. When it fails, the restore is kept, with the same warning as after a save.

A restore refused or failed at step 3 keeps the `Avant restauration` snapshot of step 2: it is a snapshot like the others, and can be restored. The snapshot being restored is read at step 1, so the retention may delete it during the restore without harm.

#### Restore from a file

The section `Restaurer depuis un fichier` of the page restores a `.json.enc` snapshot copied from the `backups/` directory of this instance or of another one, for example a copy kept outside the server, a file downloaded from a destination of `GEOLOC_BACKUP_DESTINATIONS` with your own SFTP client or S3 tool, or the attachment of a backup e-mail saved from your mailbox (see [Copies outside the server](#copies-outside-the-server)). The file is the same, byte for byte, as in `backups/`. Choose the file, 1 MB at most, check `Je confirme le remplacement de toute la configuration actuelle.`, then click `Restaurer depuis le fichier`. The restore runs the same steps, with the same `Avant restauration` and `Restauration` snapshots.

- The file must be encrypted with the key of this instance. A file encrypted with another key, altered, or that is not a snapshot of this application is refused, and nothing changes. To use a snapshot of an instance with another key, download it on that instance and import the JSON file instead.
- The file is decrypted in memory and never stored on the server.
- To load a JSON file, an export or a downloaded snapshot, use the import of the page `Export et import` instead (see [Import](#import)).
- For a file larger than 1 MB, copy it into the `backups/` directory without changing its name, then restore it with `app:backup:restore` (see below).

#### Backups from the console

The commands of this section run in `database` mode only. In `json` mode, they stop with an error. `app:backup:send-to-destinations`, which sends the snapshots to the destinations, is described in [Send from the console](#send-from-the-console).

`app:backup:list` lists the snapshots from the newest to the oldest, with their identifier, date in UTC, reason (as in the file name), number of maps and size in bytes:

```bash
docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console app:backup:list
```

`app:backup:create` writes a `Manuel` snapshot. It prints `Backup <identifier> created.`, or says why no file was written: the configuration is the same as in the newest snapshot, or it holds no map (exit code 0), or an object cannot be decrypted, or the snapshot failed (exit code 1).

```bash
docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console app:backup:create
```

`app:backup:restore` restores the snapshot whose identifier it gets, with the steps of [Restore](#restore). Like `app:configuration:import`, it does not ask for a confirmation. It prints the warnings of the check, then the number of maps restored and the identifier of the `Avant restauration` snapshot. It exits with code 1 when the restore is refused, and nothing is replaced:

```bash
docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console app:backup:restore 20261207T090000.123456Z-modification-2maps
docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console app:backup:restore 20261207T090000.123456Z-modification-2maps --without-prior-backup
```

Run `app:encryption:verify` to check that every snapshot can be decrypted with the current key (see [Check the encrypted values](#check-the-encrypted-values)).

#### Copies outside the server

`GEOLOC_BACKUP_DESTINATIONS` copies every snapshot of `backups/` to one or more destinations: SFTP servers, or S3-compatible storages (Amazon S3, or another provider through its endpoint). The files are sent as they are, encrypted with `GEOLOC_ENCRYPTION_KEY`: no query parameter leaves the server in clear. Several destinations can be active at the same time, and each one gets every snapshot.

The variable is read in `database` mode only. Empty, its default, nothing is sent and nothing changes: no connection, no extra file, no section on the `Sauvegardes` page.

Snapshots can also be sent by e-mail, with `GEOLOC_BACKUP_EMAIL_RECIPIENTS`: one e-mail per new snapshot, the encrypted file attached. It is a destination of its own, shown with the others on the `Sauvegardes` page, and it works differently on one point: nothing is rotated, since a mailbox is not a directory (see [By e-mail](#by-e-mail)). The sections below say where it differs.

##### Format

Each destination is a URL. Separate several destinations with spaces or line breaks, never with a comma or a semicolon, and write the whole value between single quotes in `.env.prod.local`:

```bash
GEOLOC_BACKUP_DESTINATIONS='sftp://geoloc:the-password@backup.example.com:22/backups/geoloc-map?host_fingerprint=SHA256:xa9SRlo3HbqwLLtU2iPA2Fu+ibn0hM21gdpvxflxbHM s3://AKIAIOSFODNN7EXAMPLE:the-secret@my-backups/geoloc-map?region=eu-west-3'
```

The single quotes keep every character as typed: without them, Docker Compose reads a `$` in a password as the start of a variable and removes it, with the characters that follow. Inside the single quotes, the destinations can also be written on several lines. With `docker run`, use the same single quotes: `-e GEOLOC_BACKUP_DESTINATIONS='sftp://…'`. After a change, recreate the containers with `up -d` (see [Scheduled backups](#scheduled-backups)): `docker compose restart` keeps the old value.

SFTP, with a password or with a private key:

```
sftp://<user>:<password>@<host>[:<port>]/<directory>[?host_fingerprint=…]
sftp://<user>@<host>[:<port>]/<directory>?private_key=<path of the key in the container>[&passphrase=…][&host_fingerprint=…]
```

- The host is a name or an IP address, an IPv6 address between brackets. The port is `22` by default.
- The directory is the path that the SFTP user sees, inside its chroot when it has one. It must exist: the application does not create it. `/` alone is refused, since the snapshots of the directory are rotated. A final `/` is ignored. Write an `@` of the directory as `%40`: an entry holds one `@` as typed, the one before the host.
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

- The prefix is the folder of the bucket where the snapshots go, `geoloc-map` in `s3://…@my-backups/geoloc-map`. Its `/` at both ends are ignored. Without a prefix, the snapshots go to the root of the bucket. The prefix does not need to exist. Write an `@` of the prefix as `%40`: an entry holds one `@` as typed, the one before the bucket.
- Without `endpoint`, the destination is Amazon S3, at `https://s3.<region>.amazonaws.com`. A region whose address is different, such as the `cn-*` regions, needs `endpoint`.
- The `AWS_*` variables of the container, such as `AWS_ENDPOINT_URL`, `AWS_PROFILE` or `AWS_ROLE_ARN`, are ignored: only the URL counts.

| Parameter | Value |
|-----------|-------|
| `region` | Region of the bucket, such as `eu-west-3`: lowercase letters, digits and `-` only. Required without `endpoint`. With `endpoint`, `us-east-1` by default; give the region of the provider when it asks for one, such as `fr-par` at Scaleway. |
| `endpoint` | `http` or `https` URL of an S3-compatible storage, with its port if needed, without a user name or password: `https://s3.fr-par.scw.cloud`, `http://minio.example.com:9000`. |
| `path_style` | `true` or `false`. `true` addresses the bucket as `<endpoint>/<bucket>`, which most S3-compatible storages expect; `false` as `<bucket>.<host>`. `true` by default with `endpoint`, `false` without. |

No other parameter is accepted. A parameter given twice, or with an empty value, is refused too.

##### Special characters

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

##### Checks at startup

At each start in `database` mode, `app:configuration-source:prepare` reads every entry, without connecting to it (see [Startup in `database` mode](#startup-in-database-mode)). It stops the container when an entry does not follow the format above, for example when it is not a URL, has another scheme than `sftp` or `s3`, lacks its user name, password, private key, directory, access key, secret, or the region of Amazon S3, gives `/` as directory, a relative path for `private_key`, a port after the bucket name, an unknown parameter, or when two entries point to the same place (same type, host, port and directory, or same endpoint, bucket and prefix):

```
GEOLOC_BACKUP_DESTINATIONS entries 1 and 2 point to the same place (sftp://backup.example.com:22/backups/geoloc-map). Remove one of them. See docs/administration.md, section "Copies outside the server".
```

Two destinations joined by a comma or a semicolon would be read as one URL, with the second one, and its password, inside the directory, a parameter or the endpoint of the first one. The container stops instead. Every entry holds exactly one `@` as typed, between the credentials and the host or bucket: an entry with a second `@`, or without any, is refused. Write an `@` that belongs to a value as `%40` (see [Special characters](#special-characters)):

```
GEOLOC_BACKUP_DESTINATIONS entry 1: it holds no "@", or more than one. An entry holds exactly one, between the credentials and the host. Separate two destinations with a space or a line break, not with a comma or a semicolon. Write an "@" inside a value as %40. See docs/administration.md, section "Copies outside the server".
```

An entry is also refused when its host or bucket name holds another character than letters, digits, `.`, `-` and `_` (an IPv6 address goes between brackets), when its region holds another character than lowercase letters, digits and `-`, or when its endpoint is not an `http` or `https` URL, holds a user name or a password, or has a host with such another character.

The e-mail settings are checked at the same time, with their own rules (see [By e-mail](#by-e-mail)).

The messages name the entry by its position, from 1, and never quote it: they never show a password or a secret. An unknown parameter is not named either, since it can be the end of a passphrase whose `&` was not encoded: the message lists the accepted parameters.

##### Password or private key

A password is the simplest. For a private key:

1. Generate a key for this use only, without passphrase, on the server that runs the application, and add the public key to `~/.ssh/authorized_keys` of the SFTP user on the destination:

   ```bash
   mkdir -p secrets
   ssh-keygen -t ed25519 -N '' -C geoloc-map-backups -f secrets/geoloc-sftp-key
   chmod 600 secrets/geoloc-sftp-key
   ```

2. Mount the file read-only in the `php` service and, when it runs, in the `scheduler` service: `compose.prod.yaml` holds the commented line `./secrets/geoloc-sftp-key:/run/secrets/geoloc-sftp-key:ro`. The container runs as `root`, so it reads a file that only its owner can read. Never commit the key.
3. Give its path in the container: `sftp://geoloc@backup.example.com/backups/geoloc-map?private_key=/run/secrets/geoloc-sftp-key`.

The key file is read at each send and at each test, never at startup: a missing or unreadable file never stops the website. The send fails with `private_key_unreadable`, and the `Sauvegardes` page shows `La clé privée ne peut pas être lue : vérifiez le fichier monté et sa phrase de passe.`

Prefer a key without passphrase. The application decrypts a key protected by a passphrase itself, in PHP, at each connection: about 6 seconds of processor with the default settings of `ssh-keygen`, and 17 seconds with a wrong passphrase, measured on a development machine, and longer on a small server. Each send and each test connects to each destination. A passphrase written in `.env.prod.local`, next to a key file readable by its owner only, does not protect the key much more.

##### Host fingerprint

Without `host_fingerprint`, the application accepts any host key: a server that takes the place of the destination, for example after a DNS change, would receive the snapshots and the password. With it, a different key stops the send with `host_fingerprint_mismatch`, and the page shows `L'empreinte de la clé d'hôte ne correspond pas à celle configurée : le serveur a changé de clé, ou ce n'est pas le bon serveur.`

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

##### Permissions on the destination

The application writes, lists and deletes files in the directory or the prefix, nothing else. It never reads a file back.

- SFTP: give the application a user of its own, limited to its directory (chroot), with the right to write, list and delete files in it.
- S3: the key needs `s3:PutObject`, `s3:ListBucket` and `s3:DeleteObject`, and not `s3:GetObject`: a key stolen from the server cannot download the snapshots. For a bucket used by this instance only:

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

The key can delete the snapshots of its prefix, since the rotation needs it. To keep the copies even if the server is taken over, enable the versioning of the bucket, with a lifecycle rule that deletes the old versions after some time.

Give each instance its own directory or prefix: two instances that share one count the snapshots of the other one in their rotation, and delete them.

##### When the snapshots are sent

A send runs:

- After each save in the administration, a confirmed import, `Créer une sauvegarde` and each restore, once the response is sent: the page never waits for the destinations. Measured with an unreachable destination, a save answered in 0.01 to 0.12 second, and the error was logged about 5 seconds later.
- After each console command that writes a snapshot: `app:configuration:import`, `app:backup:create`, `app:backup:restore`, and the initial import at startup.
- At each run of the `scheduler` service, whatever its result (see [Scheduled backups](#scheduled-backups)).
- With `app:backup:send-to-destinations` (see [Send from the console](#send-from-the-console)).

A save, `Créer une sauvegarde` or a command starts a send only when it writes a snapshot or finds the configuration identical to the newest one: a refused or failed save sends nothing.

Each send compares the names and sizes of the snapshots of `backups/` with those listed on the destination. It sends the snapshots that the destination lacks, or holds with another size, newest first; then it deletes the snapshots outside the [rotation](#remote-rotation); then it lists the destination again, and fails with `permission_denied` when a sent file is missing or has another size, or a deleted file is still there. Some SFTP servers refuse a delete without the SFTP client noticing it: this second listing does. Nothing records what was sent: a snapshot missed while a destination was unreachable is sent by the next send. An e-mail destination cannot list what it received: it records the last snapshot sent instead (see [By e-mail](#by-e-mail)).

A snapshot that cannot be read in `backups/`, or that the destination refuses, does not stop the send: the other snapshots are sent and the rotation runs. The send then ends as failed, with the cause of the first failure, and the next send tries that snapshot again. A failure that concerns the whole destination (`unreachable`, `authentication_refused`, `private_key_unreadable`, `host_fingerprint_mismatch`, `directory_not_found`, `bucket_not_found`, `mail_server_unreachable`, `mail_authentication_refused`, `mail_rejected`) stops the send to that destination at once.

The send after a save or a command has a budget of 10 seconds: no operation (listing, sending or deleting a file, sending an e-mail) starts after 10 seconds. One operation lasts 8 seconds at most, and a connection gives up after 5 seconds. When the budget is spent, the destination stops, a warning is logged, its `Dernier envoi réussi` and `Dernière erreur` lines do not change (unless a snapshot already failed in this send, which then ends as failed), and the next send continues. The destinations run in order of their last attempt, the least recent first, so a slow destination cannot keep the others from getting the snapshots run after run. The scheduled run and `app:backup:send-to-destinations` have no budget: they send everything.

One send runs at a time, through the lock file `sf.backup-destination-sync.….lock` of `backups/`. A save made during a send does not start another one: the running send makes a new pass for the new snapshot, up to three passes. The scheduled run and `app:backup:send-to-destinations` wait for the running send to end. A snapshot written just as a send ends waits for the next save, scheduled run or command. Each pass compares every destination with the snapshots that `backups/` held when the pass started. When a send ends, after its third pass or on its budget, while a snapshot was written during its last pass, the destinations that this pass completed do not hold this snapshot: a warning is logged for each of them, their `Dernier envoi réussi` line does not change, and the next save, scheduled run or command sends the snapshot.

##### Remote rotation

On each destination, the application keeps the newest `GEOLOC_BACKUP_RETENTION_COUNT` snapshots among those of `backups/` and those already on the destination. It sends the snapshots of this set that the destination lacks, and deletes from the destination the snapshots outside this set. It never deletes a snapshot because it is missing from `backups/`.

- Most of the time, a destination holds the same snapshots as `backups/`.
- After the loss of the volume, the new start writes one `Initial` snapshot. The older copies on the destination stay: each new snapshot replaces the oldest one only. Download one of them and restore it (see [Restore from a file](#restore-from-a-file)).
- A snapshot deleted with `Supprimer` stays on the destination until newer snapshots push it out. It is not sent again either.
- After a lower `GEOLOC_BACKUP_RETENTION_COUNT`, the next send deletes the extra snapshots of the destination.
- Only the files named like a snapshot, directly in the directory or under the prefix, are counted, sent or deleted. Any other file, and any sub-directory, is left alone, the test file of `Tester la destination` included.
- An e-mail destination has no rotation: the application never deletes a mail.

##### By e-mail

`GEOLOC_BACKUP_EMAIL_RECIPIENTS` sends each new snapshot by e-mail, as an attachment: the same encrypted `.json.enc` file as in `backups/`. It suits an instance with no SFTP server or S3 storage, and adds a copy that does not depend on the server. It is read in `database` mode only. Empty, its default, no e-mail is sent and nothing changes.

Three variables, in `.env.prod.local`:

| Variable | Value |
|----------|-------|
| `GEOLOC_BACKUP_EMAIL_RECIPIENTS` | The addresses that receive the snapshots, bare (`admin@example.com`, no `Name <…>`), separated by spaces, commas or line breaks. The case is ignored; an address given twice is refused. |
| `GEOLOC_BACKUP_EMAIL_SENDER` | Required with the recipients: one bare address, the sender of the e-mails. Most mail servers refuse an unknown sender, so use an address that the server of `MAILER_DSN` accepts. |
| `MAILER_DSN` | The mail server, as a Symfony mailer DSN: `smtp://user:password@smtp.example.com:587`, or `smtps://user:password@smtp.example.com:465` for a server that expects TLS from the first byte. The default, `null://null`, sends nothing and is refused when recipients are set. |

```bash
GEOLOC_BACKUP_EMAIL_RECIPIENTS='admin@example.com backup@example.com'
GEOLOC_BACKUP_EMAIL_SENDER='geoloc-map@example.com'
MAILER_DSN='smtp://geoloc-map%40example.com:the-password@smtp.example.com:587'
```

Keep the single quotes, for the reason given in [Format](#format). The user name and the password of `MAILER_DSN` are percent-decoded: write a character that has a meaning in a URL as its code, such as `%40` for the `@` of a user name that is an address (see [Special characters](#special-characters)). Only SMTP is documented here. After a change, recreate the containers (see [Environment variables](#environment-variables)).

With the `scheduler` service, the e-mails of a scheduled run use the same three variables: it reads `.env.prod.local` like the `php` service.

###### What an e-mail holds

One e-mail per snapshot, sent from `GEOLOC_BACKUP_EMAIL_SENDER` to all the recipients at once, who see each other. Its subject is `Sauvegarde geoloc-map – <instance> – <date>`. Its text, in French, gives the instance, the date and time zone, the reason, the number of maps and how to restore it. The snapshot is attached under its own file name, for example `20261207T090000.123456Z-modification-2maps.json.enc`. The attachment is encrypted: without `GEOLOC_ENCRYPTION_KEY` of the instance, nobody can read it. To restore it, save the attachment and use `Restaurer depuis un fichier` (see [Restore from a file](#restore-from-a-file)).

The instance is the first address of `SERVER_NAME`, without its scheme, port and path: `https://carte.example.fr` gives `carte.example.fr`. When `SERVER_NAME` is empty or holds no host name (`:80`), it is the host name of the server. The `scheduler` service of `compose.prod.yaml` gets `SERVER_NAME` too, so the e-mails of a scheduled run name the same instance.

###### Which snapshots are sent

The application keeps in `GEOLOC_DATA_DIR/backup-destination-status.json`, under the destination `email://` followed by the recipients in lowercase, sorted, the identifier of the last snapshot sent (`lastSentBackupId`). A send mails the snapshots newer than it, and saves the identifier after each e-mail accepted by the mail server.

- The first send, when no identifier is saved yet, mails the newest snapshot only, not the whole history: it checks the setup without filling the mailboxes with up to `GEOLOC_BACKUP_RETENTION_COUNT` e-mails. It happens at the first start with recipients, after a change of the list of recipients (a new list is a new destination, and the old one is forgotten at the next send), and after the loss of the status file. A change of order or of case does not count.
- Then, one e-mail per new snapshot. A save that changes nothing writes no snapshot, so it sends nothing.
- After a failure, the next send mails every snapshot newer than the last one sent, oldest first, one e-mail each. The send stops at the first failure, so the saved identifier only moves over a series of snapshots with no gap, and no e-mail is sent twice. A snapshot deleted from `backups/` before it was sent, with `Supprimer` or by the retention, is skipped.
- A snapshot recorded while a send runs is sent by the next one. The time budget, the lock and the passes are those of the other destinations (see [When the snapshots are sent](#when-the-snapshots-are-sent)).
- A change of `GEOLOC_BACKUP_EMAIL_SENDER` or of `MAILER_DSN` keeps the identifier: the destination is named by its recipients only, so the address of the mail server never reaches the status file, the page or the logs.

"Sent" means accepted by the mail server: the application does not know whether the e-mail reached the mailbox. Check a new setup with `Envoyer un e-mail de test` (see [The destinations on the "Sauvegardes" page](#the-destinations-on-the-sauvegardes-page)), and look in the spam folder.

Each connection and each read of the SMTP dialogue gives up after 8 seconds. That is not a limit on the whole dialogue: a server that answers just under 8 seconds at each step can take longer than the send after a save may run, which PHP stops after 60 seconds. The identifiers saved so far stay; an e-mail accepted at the very moment of the stop is sent again by the next send. The scheduled run and `app:backup:send-to-destinations` have no such limit.

###### Checks of the e-mail settings at startup

At each start in `database` mode, `app:configuration-source:prepare` checks the three variables when `GEOLOC_BACKUP_EMAIL_RECIPIENTS` is not empty, without connecting to the mail server. It stops the container when a recipient is not a bare address, an address is given twice, the sender is empty or not a bare address, `MAILER_DSN` is not a valid DSN, or `MAILER_DSN` sends nothing (`null://null`, which would make every send and every test succeed with no e-mail at all):

```
GEOLOC_BACKUP_EMAIL_RECIPIENTS: recipient 2 is not a valid e-mail address. Give bare addresses such as "admin@example.com", separated by spaces, commas or line breaks, without a display name. See docs/administration.md, section "By e-mail".
GEOLOC_BACKUP_EMAIL_SENDER: it is empty while GEOLOC_BACKUP_EMAIL_RECIPIENTS is set. Give the address the backups are sent from, such as "geoloc-map@example.com": most mail servers refuse an unknown sender. See docs/administration.md, section "By e-mail".
MAILER_DSN: it sends no mail ("null://null" is the default value) while GEOLOC_BACKUP_EMAIL_RECIPIENTS is set. Give the DSN of a mail server, such as "smtp://user:password@smtp.example.com:587". See docs/administration.md, section "By e-mail".
```

The messages name a recipient by its position, from 1, and never quote an address or `MAILER_DSN`. Without recipients, nothing is checked: `GEOLOC_BACKUP_EMAIL_SENDER` and `MAILER_DSN` can stay empty or at their default. An `email://` entry in `GEOLOC_BACKUP_DESTINATIONS` is refused: the recipients have their own variable.

###### In development

`compose.override.yaml` starts a Mailpit service, `mailer`, that catches the e-mails instead of sending them. In `.env.local`, set `MAILER_DSN=smtp://mailer:1025`, `GEOLOC_BACKUP_EMAIL_RECIPIENTS` and `GEOLOC_BACKUP_EMAIL_SENDER`, then read the e-mails in the web interface of Mailpit (`docker compose port mailer 8025` gives its address).

##### The destinations on the "Sauvegardes" page

The section `Destinations externes` shows one block per destination, in the order of `GEOLOC_BACKUP_DESTINATIONS`, then the e-mail destination, with its type, host and path (its recipients for the e-mail one), and never a user name, password, key or secret:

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

- `Dernier envoi réussi` is the date of the last send that left the destination with every snapshot of the rotation (for an e-mail destination, with no snapshot left to send), `jamais` before the first one.
- `Dernière erreur` is the date and cause of the last failed send, `aucune` when no send failed. It is highlighted while no send has succeeded since.
- The dates are in the time zone of the application. They are stored in `GEOLOC_DATA_DIR/backup-destination-status.json`, with the cause and nothing else, under the type, host, port and path of the destination (its recipients, for an e-mail destination, with the last snapshot sent): after a change of host, path or recipients, the destination starts again at `jamais`.
- The recipients are shown in lowercase and sorted. They are not secrets: they are in the logs too.

`Tester la destination` writes a test file named `.geoloc-map-destination-test-<32 hexadecimal characters>` in the directory or prefix, checks that the listing shows it with its size, deletes it, and checks that the listing no longer shows it. These are the operations of a send. The result reads `Test de la destination SFTP – backup.example.com:22 – /backups/geoloc-map.`, followed by `La destination répond : un fichier témoin a été écrit, listé puis supprimé.` or by the cause (see [Causes of failure](#causes-of-failure)).

- A test does not change the `Dernier envoi réussi` and `Dernière erreur` lines, and sends no snapshot.
- When the destination refuses the delete, the test file stays there: delete it by hand. It never counts as a snapshot.
- A test is limited to 5 per minute for the administrator account. The sixth answers `Trop de tests en une minute. Réessayez dans N secondes.` and does not connect.
- An expired form answers `Le test a été refusé : le formulaire a expiré. Recommencez.`

For an e-mail destination, the button reads `Envoyer un e-mail de test`. It sends one e-mail, with no attachment, to all the recipients, with the subject `Test de l'envoi des sauvegardes geoloc-map – <instance>` and a text that says it is a test. The result reads `Test de la destination E-mail – admin@example.com. L'e-mail de test a été accepté par le serveur d'envoi : vérifiez qu'il est arrivé chez chaque destinataire, indésirables compris.`, or the cause (see [Causes of failure](#causes-of-failure)). The test changes neither the last send, nor the last error, nor the last snapshot sent, and shares the limit of 5 per minute.

##### Causes of failure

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
| `mail_rejected` | `Le serveur d'envoi a refusé le message : vérifiez que l'adresse d'expéditeur est autorisée, les adresses des destinataires et la taille maximale des messages.` | `GEOLOC_BACKUP_EMAIL_SENDER` accepted by the server, recipients accepted (an outside recipient can be refused), maximum message size. The log line gives the SMTP code. |
| `unexpected` | `L'envoi a échoué pour une cause non reconnue : l'erreur est journalisée.` | The log line, which names the error classes, the AWS error code and the SMTP code. |

##### Logs

Each send writes JSON lines in the channel `backup_destination`, on the error output of the container that runs it: the `php` service after a save in the administration (`docker compose logs php`), the `scheduler` service after a scheduled run, or the terminal of a console command. The lines name the destination by its type, host, port and path:

```
Backup destination "sftp://backup.example.com:22/backups/geoloc-map": 1 snapshots sent, 1 deleted by remote rotation
Backup destination "sftp://backup.example.com:22/backups/geoloc-map" failed: unreachable (League\Flysystem\UnableToCheckDirectoryExistence < League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost < phpseclib3\Exception\UnableToConnectException)
Backup destination "s3://s3.eu-west-3.amazonaws.com/my-backups/geoloc-map" failed: bucket_not_found (League\Flysystem\UnableToListContents < League\Flysystem\UnableToListContents < AsyncAws\S3\Exception\NoSuchBucketException; aws code NoSuchBucket)
Backup destination "email://admin@example.com,backup@example.com": 1 snapshots sent by e-mail
Backup destination "email://admin@example.com,backup@example.com" failed: mail_authentication_refused (Symfony\Component\Mailer\Exception\TransportException; smtp code 535)
Backup destination "sftp://backup.example.com:22/backups/geoloc-map": time budget of 10 s spent, the next run continues
Backup destination "sftp://backup.example.com:22/backups/geoloc-map": a snapshot recorded during this run was not sent, the next run sends it
Backup destinations: a synchronization is already running
Backup destination "sftp://backup.example.com:22/backups/geoloc-map" test: success
```

- A success is logged at level `INFO`, a failure at level `ERROR`, a spent budget and a snapshot recorded during the run and not sent at level `WARNING`. A test is logged at level `INFO`, with its result or its cause.
- `Backup destinations: the synchronization failed (…)` and `Backup destination "…": the send result could not be saved (…)` report a failure on the server itself, such as a `backups/` directory or a data directory that cannot be written.
- The lines never hold a user name, password, passphrase, access key, secret, URL of a request, `MAILER_DSN` or message of the SFTP, S3 or mail library: only the classes of the errors, the AWS error code and the SMTP code (`; smtp code 535`), which identify the cause. The recipients of an e-mail destination do appear.

##### Send from the console

`app:backup:send-to-destinations` runs a send at once, without time budget, after waiting for a running one. It suits a manual check, or a cron job on the host when the `scheduler` service is not used:

```bash
docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console app:backup:send-to-destinations
```

```
 sftp://backup.example.com:22/backups/geoloc-map: 2 sent, 0 deleted
 s3://s3.eu-west-3.amazonaws.com/my-backups/geoloc-map: failed (bucket_not_found)
 email://admin@example.com,backup@example.com: 1 sent, 0 deleted

 [ERROR] 1 destination(s) did not receive every backup: the errors are logged.
```

- Exit code 0: every destination holds the snapshots of its rotation (`Every destination holds the backups.`), or `GEOLOC_BACKUP_DESTINATIONS` and `GEOLOC_BACKUP_EMAIL_RECIPIENTS` are both empty (`GEOLOC_BACKUP_DESTINATIONS and GEOLOC_BACKUP_EMAIL_RECIPIENTS are empty: there is no destination to send the backups to.`). An e-mail destination always counts `0 deleted`: nothing is rotated.
- Exit code 1: a destination failed, a snapshot written during the send is missing on a destination (`…: 3 sent, 0 deleted, a backup recorded during the send is missing, the next run sends it`), an entry of `GEOLOC_BACKUP_DESTINATIONS` or an e-mail setting cannot be read (the message of [Checks at startup](#checks-at-startup) or of [By e-mail](#by-e-mail)), the send could not run at all (`The backups were not sent: the error is logged.`), or the mode is `json`.

For example every hour, from the crontab of the host:

```bash
0 * * * * cd /opt/geoloc-map && docker compose -f compose.yaml -f compose.prod.yaml exec -T php bin/console app:backup:send-to-destinations >> /var/log/geoloc-map-backup-send.log 2>&1
```

The log lines of a console command go to its own error output, not to `docker compose logs php`: the line above keeps both in the same file. The exit code 1 lets a monitoring tool that watches the cron jobs report a failed destination. The entrypoint never runs this command.

## Environment variables

Every variable below is read when the container starts: after a change in `.env.prod.local`, recreate the container with `docker compose -f compose.yaml -f compose.prod.yaml up -d`. `restart` keeps the old environment. The exception is `CADDY_SERVER_EXTRA_DIRECTIVES`, which is not read from `.env.prod.local` (see [Restrict /admin to an internal network](#restrict-admin-to-an-internal-network)). Put a value that holds `$` between single quotes (see [The "$" in the hash](#the--in-the-hash)).

| Variable | Default | Read by | Effect |
|----------|---------|---------|--------|
| `GEOLOC_CONFIG_SOURCE` | `json` | Both modes | `json` or `database`. Any other value stops the container. See [Configuration source](#configuration-source). |
| `GEOLOC_OBJECTS` | empty | `json`: every start. `database`: the first start only | The maps, as inline JSON or the path of a `.json` file. In `database` mode, it fills an empty base once and is ignored after. See [Initial import](#initial-import) and the [Configuration Guide](configuration.md). |
| `GEOLOC_DATA_DIR` | `var/data` (`/app/var/data` in the image) | `database` only | Directory of the SQLite base and of `backups/`. Keep it unset with `compose.prod.yaml`, which mounts the volume there. See [Data directory](#data-directory). |
| `GEOLOC_ENCRYPTION_KEY` | empty | `database` only | Key that encrypts the query parameters stored in the base. Required: a missing or malformed key stops the container. See [Encryption key](#encryption-key). |
| `ADMIN_PASSWORD_HASH` | empty | `database` only | Hash of the administrator password. Empty: every path under `/admin` answers 404. A malformed hash stops the container. See [Administration](#administration). |
| `GEOLOC_BACKUP_RETENTION_COUNT` | `30` | `database` only | Number of snapshots kept in `backups/`, 2 at least. Another value stops the container. See [Retention](#retention). |
| `GEOLOC_BACKUP_SCHEDULE` | `0 3 * * *` | The `scheduler` service only | Cron expression, in Europe/Paris time, of the daily snapshot. A wrong value stops that service, never the website. See [Scheduled backups](#scheduled-backups). |
| `GEOLOC_BACKUP_DESTINATIONS` | empty | `database` only | SFTP or S3-compatible storages that receive each snapshot, as URLs separated by spaces. An entry that cannot be read stops the container. Wrap the value in single quotes. See [Copies outside the server](#copies-outside-the-server). |
| `GEOLOC_BACKUP_EMAIL_RECIPIENTS` | empty | `database` only | Addresses that receive each new snapshot by e-mail. Needs the next two variables. See [By e-mail](#by-e-mail). |
| `GEOLOC_BACKUP_EMAIL_SENDER` | empty | `database` only | Address the backup e-mails are sent from. Required when recipients are set. |
| `MAILER_DSN` | `null://null` | `database` only | Mail server of the backup e-mails. Required when recipients are set: the default sends nothing and is refused. Wrap the value in single quotes. |
| `TRUSTED_PROXIES` | empty, then `SYMFONY_TRUSTED_PROXIES` | Both modes | Address of the reverse proxy in front of the container, or `PRIVATE_SUBNETS`. See [Behind a reverse proxy](#behind-a-reverse-proxy). |
| `CADDY_SERVER_EXTRA_DIRECTIVES` | empty | Both modes, by Caddy | Extra Caddyfile directives, such as the restriction of `/admin`. Read by Compose from the shell or from the `.env` file next to `compose.yaml`, not from `.env.prod.local`. See [Restrict /admin to an internal network](#restrict-admin-to-an-internal-network). |

The `scheduler` service reads the same variables from the same `.env.prod.local`. The framework variables (`APP_SECRET`, `SERVER_NAME`, `DEFAULT_URI`, `LOCK_DSN`) are set as for any deployment (see the [Deployment Guide](deployment.md)).

## When a change applies

In `database` mode, a change saved in the administration applies without a restart. In `json` mode, a change of `geoloc.json` needs a restart (see [Modifying Configuration at Runtime](configuration.md#modifying-configuration-at-runtime)).

An open map page asks the server for fresh data at each refresh interval. On that refresh it applies the current configuration:

- objects that were added, removed or moved to another URL,
- time ranges,
- the custom message.

If the map was deleted or renamed, the page shows the "no data" state with the default message.

The map follows the objects: at each refresh it fits all of them in the view, and it never zooms in closer than the default zoom level. The follow stops as soon as the visitor drags, zooms or otherwise moves the map. A `Recentrer` button then appears in the bottom right corner, and a click on it brings the follow back. A reload of the page restarts the follow.

When an object is outside the visible part of the map, a round blue arrow on the edge of the map points toward it. A click on the arrow centers the map on that object, keeps the zoom, and stops the follow like any other move.

The default center, the default zoom level and how often the page asks the server apply only after the page is reloaded.

The refresh interval also sets how long a fetched position stays in the server cache, and a new interval applies at once: a cached position older than the new interval is fetched again at the next refresh.

When the source of an object fails, the map keeps the marker at the last known position for the duration set by `last_known_position_max_age` (600 s by default), then removes it. A page opened during the outage shows that position too. A source whose `url`, `query_params`, coordinate paths or sandbox mode changed never shows the position fetched with the old values.

## Security

### Behind a reverse proxy

By default, Caddy in the container receives the requests and handles HTTPS itself. Leave `TRUSTED_PROXIES` empty in that case. `SERVER_NAME` must then be a host name or start with `https://`: with `:80` or `http://...`, `/admin` answers 403.

When a reverse proxy (Traefik, nginx, a load balancer) receives the requests and forwards them to the container, set `TRUSTED_PROXIES` in `.env.prod.local`, then recreate the container:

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

The development stack (`compose.yaml`) also serves `http://php` next to `https://localhost`: `/admin` answers 403 on `http://php`, use `https://localhost`.

Never set `TRUSTED_PROXIES` without a proxy in front of the container. A client could then send any IP address in `X-Forwarded-For`, change it at each attempt, and escape the limit of attempts.

To allow `/admin` from an internal network only, see [Restrict /admin to an internal network](#restrict-admin-to-an-internal-network).

### Restrict /admin to an internal network

The password and the limit of attempts already protect `/admin`. To keep the pages out of the Internet altogether, accept `/admin` from your own network only. The public maps stay open to everybody.

Apply the rule where the requests arrive first:

- With a reverse proxy in front of the container (see [Behind a reverse proxy](#behind-a-reverse-proxy)), write the rule on that proxy: an `allow` / `deny` pair on the location `/admin` in nginx, an IP allow list middleware on a router for `/admin` in Traefik. Caddy in the container only sees the address of the proxy, which is on your network, so a rule written there would let everybody in. Cover `/index.php/admin` too if the proxy forwards that path: it reaches the same pages.
- Without a proxy in front, Caddy in the container sees the address of the client and can apply the rule, as below.

A matcher such as `path /admin*` is not enough. It stops `/admin/login`, but not `/index.php/admin/login`: the web server hands the rest of that URL, `/admin/login`, to the application, which answers with the same pages. Match both with an expression on the URL as it was received, `{http.request.orig_uri.path}`, as in this file, `restrict-admin.caddy`, to create next to `compose.yaml`:

```
@adminFromOutside {
    expression {http.request.orig_uri.path}.matches('(?i)^/+(index\\.php/+)?admin(/|$)') && !client_ip('127.0.0.0/8', '::1/128', '10.0.0.0/8', '192.168.0.0/16')
}
respond @adminFromOutside "Forbidden" 403
```

The expression matches `/admin` and what follows it, in any case, with repeated slashes, with or without the `/index.php` prefix. Replace the four address ranges with those of your network: loopback (for the commands run inside the container) and the private ranges. A request sent from the server host itself to the published port reaches the container with the address of the Docker network (`172.16.0.0/12`): add that range if you test from the host.

1. Mount the file. In `compose.prod.yaml`, uncomment the line `- ./restrict-admin.caddy:/etc/caddy/restrict-admin.caddy:ro` of the `php` service. With `docker run`, add `-v $(pwd)/restrict-admin.caddy:/etc/caddy/restrict-admin.caddy:ro`.
2. Set the variable. With `docker run`, add `-e CADDY_SERVER_EXTRA_DIRECTIVES='import /etc/caddy/restrict-admin.caddy'`. With Compose, put this line in the `.env` file next to `compose.yaml` (create it when you downloaded the files one by one), or export it in the shell that runs `docker compose`:

   ```bash
   CADDY_SERVER_EXTRA_DIRECTIVES=import /etc/caddy/restrict-admin.caddy
   ```

   Do not put it in `.env.prod.local`: `compose.prod.yaml` sets the variable with `${CADDY_SERVER_EXTRA_DIRECTIVES:-}`, which Compose reads from the shell or from `.env`, and a value set in `environment:` wins over `env_file`. The container then starts with an empty value and no restriction, without any message. A `docker compose` command run later without the value (another shell, an update) recreates the container without the restriction: run the checks below after every `up -d`.
3. Recreate the container, then check from outside your network, from inside the container and on a public map:

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml up -d
   curl -s -o /dev/null -w '%{http_code}\n' https://your-domain.example.com/admin/login
   curl -s -o /dev/null -w '%{http_code}\n' https://your-domain.example.com/index.php/admin/login
   docker compose -f compose.yaml -f compose.prod.yaml exec php curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/admin/login
   curl -s -o /dev/null -w '%{http_code}\n' https://your-domain.example.com/my_car
   ```

   Expect `403`, `403`, `200` and `200`. `/ADMIN/login` also answers 403 from outside, and 404 from inside, because the routes of the application are case-sensitive.

### Keep the encryption key outside the data volume

The volume `geoloc_data` holds the base and the snapshots, which the key opens: store the key outside it, in `.env.prod.local` or in the secrets of your orchestrator, and keep a copy outside the server. See [Keep the key](#keep-the-key).

### Change the encryption key

The application cannot re-encrypt a base with a new key, so the change goes through an export: the import encrypts the query parameters again with the new key. Run the steps in a row: from step 4 to step 5, the objects that have query parameters are skipped on the public maps (see [Wrong key](#wrong-key)).

1. Check that the base is readable with the current key, and export the configuration. The file holds the query parameters in clear: keep it readable by you only.

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console app:encryption:verify
   (umask 077 && docker compose -f compose.yaml -f compose.prod.yaml exec -T php bin/console app:configuration:export > geoloc-export.json)
   ```

2. Generate the new key (see [Generate a key](#generate-a-key)) and keep a copy of both keys.
3. Keep the old key as long as you keep the snapshots and their copies: a snapshot opens with the key it was written with only (see [Keep the key](#keep-the-key)).
4. Replace `GEOLOC_ENCRYPTION_KEY` in `.env.prod.local`, then recreate the container:

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml up -d
   ```

5. Check the file, import it and delete the copy in the container (see [From the console](#from-the-console)). The check shows the map with an object it cannot decrypt as modified: that is expected.

6. Check the base again, then delete the export:

   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console app:encryption:verify
   rm geoloc-export.json
   ```

The import logs a warning that the newest older snapshot cannot be decrypted: the application could not compare it with the new configuration, and writes the `Import` snapshot anyway. `app:encryption:verify` run on `backups/*.json.enc` lists the snapshots of the old key as unreadable: that is expected. Remove the old key once the last snapshot and the last copy that need it are deleted.

## Image version

`latest` and `main` move with each push to the `main` branch, so two servers started a month apart can run different code. For a deployment you keep, pin a version: `nicolascodemate/geoloc-map:<version>`. The CI publishes `X.Y.Z`, `X.Y` and `X` for each `v*` git tag. Read the available tags on [DockerHub](https://hub.docker.com/r/nicolascodemate/geoloc-map/tags). `X.Y.Z` never changes. `X.Y` and `X` follow the latest tag of their line.

- **Docker Compose.** The `compose.prod.yaml` of this repository builds the image from source: with that file, `docker compose pull` fails with `pull access denied for geoloc-map`. To run the DockerHub image, uncomment the line `image: nicolascodemate/geoloc-map:<version>` of the `php` service, replace `<version>` and remove the `build:` block of the service. Do the same in the `scheduler` service when it runs, with the same tag: both services must run the same version.
- **`docker run`, Portainer and Docker Desktop.** Write the tag after the image name.

To see which image a Compose service runs:

```bash
docker compose -f compose.yaml -f compose.prod.yaml ps --format '{{.Service}} {{.Image}}'
```

To update, change the tag, then pull and recreate the container (see the [Deployment Guide](deployment.md#updating-to-latest-version)). Run `app:encryption:verify` before and after (see [Check the encrypted values](#check-the-encrypted-values)).

An image older than the `database` mode does not know `GEOLOC_CONFIG_SOURCE` and ignores it. Check that an image has the mode before you pin it: the command lists `app:configuration:export`, `app:configuration:import` and `app:configuration:import-initial` for a version that has it, and answers `There are no commands defined` for an older one:

```bash
docker run --rm --entrypoint php nicolascodemate/geoloc-map:<version> bin/console list app:configuration
```
