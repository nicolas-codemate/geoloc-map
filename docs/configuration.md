# Configuration Guide

This guide explains how to configure geolocation objects for your maps using either environment variables or external JSON files.

## Configuration Methods

 **Environment Variable** (GEOLOC_OBJECTS) - Simple, inline JSON or path to json file

By default, the application reads `GEOLOC_OBJECTS` at each start. With `GEOLOC_CONFIG_SOURCE=database`, it imports `GEOLOC_OBJECTS` once into a SQLite base and then reads the maps from that base. See [Configuration source](#configuration-source).

## Option 1: Environment Variable (Inline JSON)

### Usage

Set the `GEOLOC_OBJECTS` environment variable with inline JSON:

```bash
# In .env.prod.local
GEOLOC_OBJECTS='[{"mapName":"my_car","default_latitude":48.8575,"default_longitude":2.3514,"default_zoom_level":12,"refresh_interval":5000,"objects":[{"name":"My Car","enable_sandbox":true}]}]'
```

### Pros & Cons

✅ **Pros:**
- Simple for small configurations
- No additional files needed
- Works well for environment-based deployments

❌ **Cons:**
- Hard to read and maintain for complex configurations
- Difficult to validate JSON syntax
- No IDE syntax highlighting
- Multiline formatting is tricky

## Option 2: External JSON File ⭐ Recommended

### Setup

1. **Copy the example file:**
   ```bash
   cp geoloc.example.json geoloc.json
   ```

2. **Edit your configuration:**
   ```bash
   nano geoloc.json
   # Or use your preferred editor
   ```

3. **Enable the volume mount** in `compose.prod.yaml` (uncomment the geoloc.json line)

### File Structure

```json
[
  {
    "mapName": "my_car",
    "default_latitude": 48.8575,
    "default_longitude": 2.3514,
    "default_zoom_level": 12,
    "refresh_interval": 10000,
    "time_ranges": [
      {
        "days": ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"],
        "startTime": "08:00",
        "endTime": "18:00"
      }
    ],
    "objects": [
      {
        "name": "My Vehicle",
        "url": "https://your-gps-api.example.com/location",
        "query_params": {
          "device_id": "your_device_id",
          "api_key": "your_api_key"
        },
        "latitude_json_path": "data.latitude",
        "longitude_json_path": "data.longitude"
      }
    ]
  }
]
```

### Pros & Cons

✅ **Pros:**
- **Easy to read and edit** - Proper JSON formatting with indentation
- **IDE support** - Syntax highlighting and validation
- **Better for complex configs** - Multiple maps, time ranges, objects
- **Easier debugging** - Clear structure and comments possible
- **Runtime modification** - Edit without rebuilding image

❌ **Cons:**
- Requires file on the host system
- Needs cache clear to see changes

## Configuration Parameters

### Map Configuration

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `mapName` | string | ✅ | Unique identifier for the map (used in URL) |
| `default_latitude` | float | ✅ | Default map center latitude |
| `default_longitude` | float | ✅ | Default map center longitude |
| `default_zoom_level` | integer | ✅ | Default zoom level (0-19) |
| `refresh_interval` | integer | ✅ | Refresh interval in milliseconds |
| `custom_message` | string | ❌ | Message displayed when no data is available (default: "Aucune donnée de géolocalisation") |
| `time_ranges` | array | ❌ | Visibility time windows (see below) |
| `objects` | array | ✅ | Array of geolocatable objects |

### Object Configuration

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `name` | string | ✅ | Display name for the object |
| `url` | string | ⚠️ | API endpoint URL (not needed for sandbox). Never put a secret in it: in `database` mode, the URL is stored in clear. |
| `query_params` | object | ❌ | Query parameters for the API request. Put the API keys and tokens here: in `database` mode, they are stored encrypted (see [Encryption key](#encryption-key)). |
| `latitude_json_path` | string | ⚠️ | Path to latitude in API response (see [Coordinate paths](#coordinate-paths)) |
| `longitude_json_path` | string | ⚠️ | Path to longitude in API response (see [Coordinate paths](#coordinate-paths)) |
| `enable_sandbox` | boolean | ❌ | Use fake random coordinates for testing |

⚠️ Required unless `enable_sandbox` is `true`

#### Coordinate paths

A coordinate path is a top-level key of the response, or keys separated by dots. A number selects an item of a list. Filters and wildcards are not supported.

| Response | Path |
|----------|------|
| `{"lat": 48.85, "lng": 2.35}` | `lat` |
| `{"data": {"latitude": 48.85}}` | `data.latitude` |
| `{"positions": [{"lat": 48.85}]}` | `positions.0.lat` |

When the response has a top-level key equal to the whole path (for example `"data.latitude"` or `"779"`), that key is used first.

### Time Range Configuration

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `days` | array | ❌ | Days when object is visible (Monday-Sunday). If omitted, applies to all days. |
| `startTime` | string | ❌ | Start time (HH:MM format, 24h), or `open` / `closed`. Use it with `endTime` for a single time slot. |
| `endTime` | string | ❌ | End time (HH:MM format, 24h) |
| `timeSlots` | array | ❌ | Several time slots for the same days. Each item has a `startTime` and an `endTime`. |

**Note:** Outside time ranges, the map shows default coordinates instead of object positions.

#### Several time slots in one rule

Use `timeSlots` when the same days have more than one opening period, for example a lunch break:

```json
{
    "days": ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"],
    "timeSlots": [
        { "startTime": "08:00", "endTime": "12:00" },
        { "startTime": "14:00", "endTime": "18:00" }
    ]
}
```

The rule is open when the current time is in one of its slots. The rules for slots are:

- Each slot is written as `HH:MM` (24h). The start must be before the end, and both bounds are included.
- A slot cannot cross midnight. To cover an evening and the morning after, write one rule for each day.
- Two slots of the same rule cannot overlap. Slots that share a bound, such as `08:00-12:00` and `12:00-14:00`, overlap.
- An invalid slot, or a slot that overlaps an earlier one, is skipped and a warning is logged. The other slots of the rule still apply.
- A rule whose `timeSlots` is not an array, or has no valid slot left, is skipped and a warning is logged. The next rules then decide.
- When a rule has both `timeSlots` and `startTime` / `endTime`, only `timeSlots` is used and a warning is logged.
- `open` and `closed` are not valid in a slot. Use them as the `startTime` of the rule, without `timeSlots`.
- A rule with `startTime` and `endTime` and no `timeSlots` works as before.

## Modifying Configuration at Runtime

This section applies to the `json` source, which is the default. With the `database` source, a change to `geoloc.json` or `GEOLOC_OBJECTS` has no effect once the base holds maps: see [Configuration source](#configuration-source).

### For External JSON File Users

After editing `geoloc.json`, you have **two options** to apply changes:

#### Option 1: Clear Cache (Faster)

```bash
docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console cache:clear
```

The application continues running, changes are visible immediately after cache clear.

#### Option 2: Restart Container

```bash
docker compose -f compose.yaml -f compose.prod.yaml restart
```

More disruptive but ensures a clean state.

### For Environment Variable Users

If using `GEOLOC_OBJECTS` environment variable:

1. Edit `.env.prod.local`
2. Restart the container (environment variables are read at startup):
   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml restart
   ```

### Open pages

An open map page asks the server for fresh data at each refresh interval. On that refresh it applies the current configuration:

- objects that were added, removed or moved to another URL,
- time ranges,
- the custom message.

If the map was deleted or renamed, the page shows the "no data" state with the default message.

The default center, the default zoom level and how often the page asks the server apply only after the page is reloaded.

The refresh interval also sets how long a fetched position stays in the server cache. A new interval changes that lifetime from the next fetch on; a position already cached keeps the lifetime it was stored with.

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

1. `app:configuration-source:prepare` checks `GEOLOC_CONFIG_SOURCE`, then checks `GEOLOC_ENCRYPTION_KEY` (see [Encryption key](#encryption-key)) and `ADMIN_PASSWORD_HASH` (see [Administration](#administration)), and creates the data directory when it is missing. A missing or malformed key stops the container. A malformed `ADMIN_PASSWORD_HASH` stops the container too; an empty one does not.
2. The Doctrine migrations create or update the tables of the base. The first start of a version with encryption also encrypts the query parameters already stored in clear.
3. `app:configuration:import-initial` runs the initial import.

Every `doctrine:migrations:*` command, at startup or run by hand, turns off the SQLite foreign keys while it runs. A migration that rebuilds a table then cannot delete the time ranges and objects of the maps.

### Initial import

The initial import copies the maps of `GEOLOC_OBJECTS` into the base, once:

- When the base already holds at least one map, the import does nothing and `GEOLOC_OBJECTS` is ignored. The changes made in the base are kept across restarts.
- When the base is empty, the import checks every map first. If one value is refused (see the list below), no map is written and the base stays empty. Otherwise, all maps are written in one transaction.
- When `GEOLOC_OBJECTS` cannot be read (variable missing, file missing, invalid JSON), no map is written and the base stays empty.
- The container starts in every case. A map that is not in the base answers 404. While the base is empty, every start runs the import again.

The import writes one of these lines in the container logs. The warnings and errors about single values are logged just before it.

| Log line | Base after the import |
|----------|-----------------------|
| `Initial import done: the maps of GEOLOC_OBJECTS are now stored in the database.` | Holds the maps of `GEOLOC_OBJECTS` |
| `Initial import skipped: the database already holds maps, GEOLOC_OBJECTS is ignored.` | Unchanged |
| `Initial import skipped: GEOLOC_OBJECTS holds no map to import.` | Empty |
| `Initial import aborted: GEOLOC_OBJECTS holds invalid values, no map was imported. The errors are logged above.` | Empty |
| `Initial import aborted: GEOLOC_OBJECTS cannot be read, no map was imported. The error is logged above.` | Empty |

Once the base holds maps, it is the reference: the application serves the maps of the base, and a change in the base is visible at the next request, without a restart. An import on demand is planned in [#29](https://github.com/nicolas-codemate/geoloc-map/issues/29). Until then, to load a new `GEOLOC_OBJECTS` into the base, redo the initial import (see below).

#### Values that refuse the whole import

The `json` mode crashes on these values, or rejects them. The import logs one error line for each value, and writes no map:

- `default_latitude` or `default_longitude` is not a number, or is too large to be stored (for example `1e999`).
- `default_zoom_level` or `refresh_interval` is not an integer (`12.5` is refused).
- `objects` is not an array.
- In an object, `name`, `url`, `latitude_json_path` or `longitude_json_path` is not a string, or `query_params` is not an object, or holds a number too large to be stored (for example `1e999`), at any depth.
- In a time range, `days` is not a list, a day is not a string, or a day has an unknown format (for example `"Mondy"`). The `json` mode skips such a day with a warning; the import refuses it.
- In a time range with `timeSlots`: `timeSlots` is not a list, a slot has no string `startTime` or `endTime`, or a slot breaks the [rules for slots](#several-time-slots-in-one-rule) (format, start not before the end, overlap, `open` or `closed` in a slot, no slot at all). The `json` mode skips such a slot or rule with a warning; the import refuses it.
- In a time range without `timeSlots`, `startTime` or `endTime` is not a string.

A value set to `null` counts as a missing value.

#### Values that are skipped or changed with a warning

The `json` mode skips or ignores these values. The import treats them the same way, logs a warning, and the map is served as in `json` mode:

- An entry of `GEOLOC_OBJECTS` that is not an object is skipped (without a warning).
- A map without a `mapName` string is skipped.
- When two maps have the same `mapName`, the first one is imported and the next ones are skipped.
- A `custom_message` that is not a string is ignored: the map shows the default message.
- A `time_ranges` that is not an array is ignored: the map has no time range, so it is always open.
- A time range that is not an object, or that has no day, is skipped.
- The `start` and `end` keys of a time range are ignored. Use `startTime` and `endTime`.
- When a time range has both `timeSlots` and `startTime` / `endTime`, only `timeSlots` is kept.
- An `enable_sandbox` that is not a boolean is stored as `true` or `false`, the way the `json` mode reads it.
- An object entry that is not an object is stored as an object with default values.

A missing map field is stored with the default of the `json` mode: `default_latitude` and `default_longitude` `0`, `default_zoom_level` `12`, `refresh_interval` `5000`.

### Redo the initial import

Deleting the base loses every change made in it. Back it up first (see the [Deployment Guide](deployment.md#backup-and-restore)).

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

- SQLite writes two files next to the base, `geoloc-map.sqlite-wal` and `geoloc-map.sqlite-shm`. The whole directory must persist and stay writable, not only the `.sqlite` file.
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
docker run --rm --entrypoint php nicolascodemate/geoloc-map:latest bin/console app:encryption-key:generate
```

Set the key in `.env.prod.local`, then restart the container:

```bash
GEOLOC_ENCRYPTION_KEY=the-43-characters-of-the-generated-key
```

In `database` mode, the start stops when the key is missing or malformed. The container logs one of these messages:

```
GEOLOC_ENCRYPTION_KEY is empty. Database mode stores the API keys of the sources encrypted with this key. Generate one with "php bin/console app:encryption-key:generate", run without the container entrypoint (see docs/configuration.md, section "Encryption key"), and set it in GEOLOC_ENCRYPTION_KEY.
GEOLOC_ENCRYPTION_KEY is not a valid key: 43 base64url characters encoding 32 bytes are expected. Generate one with "php bin/console app:encryption-key:generate", run without the container entrypoint (see docs/configuration.md, section "Encryption key").
```

A key with a `+`, a `/`, a final `=` or a space is refused: generate it with the command above, not with another tool.

#### Keep the key

- Keep a copy of the key outside the server, in a password manager for example. If the key is lost, the stored query parameters are lost too. To recover, set a new key and [redo the initial import](#redo-the-initial-import) from `GEOLOC_OBJECTS`: the changes made in the base are lost.
- Keep the key apart from the copies of the base. A copy of the base stored with its key is not protected. See the [Deployment Guide](deployment.md#backup-and-restore).
- To restore a base that comes from another instance, use the key of that instance.
- The application cannot change the key of a base that holds maps: with another key, the stored query parameters cannot be read. A procedure to change the key is planned in [#34](https://github.com/nicolas-codemate/geoloc-map/issues/34).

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

The file arguments are paths inside the container, for the encrypted backups planned in [#30](https://github.com/nicolas-codemate/geoloc-map/issues/30):

```bash
docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console app:encryption:verify /app/var/data/first-backup.enc /app/var/data/second-backup.enc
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

The encryption uses the Symfony KeyManagement component. This component is experimental in Symfony 8.2, so the format of the encrypted values may change in a later version. Run `app:encryption:verify` before and after every update of the image. If values are readable before the update and not after, go back to the previous image. Once the JSON export of [#29](https://github.com/nicolas-codemate/geoloc-map/issues/29) exists, it is the way out: export the maps in clear with the previous image, update, then import them again.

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

| Variable | Values | Default | Role |
|----------|--------|---------|------|
| `ADMIN_PASSWORD_HASH` | bcrypt or argon2 password hash | empty | Hash of the administrator password. Read in `database` mode only. Empty: the administration is disabled. See [Generate the password hash](#generate-the-password-hash). |
| `TRUSTED_PROXIES` | IP addresses and ranges separated by commas, or `PRIVATE_SUBNETS` | empty | Reverse proxies whose `X-Forwarded-*` headers the application trusts. Read in both modes. See [Behind a reverse proxy](#behind-a-reverse-proxy). |

When `TRUSTED_PROXIES` is not set at all, the application reads `SYMFONY_TRUSTED_PROXIES`, the variable of the Symfony documentation. A `TRUSTED_PROXIES` set to an empty value does not read `SYMFONY_TRUSTED_PROXIES`.

The administration is enabled when both conditions are true:

- `GEOLOC_CONFIG_SOURCE` is `database`.
- `ADMIN_PASSWORD_HASH` holds a bcrypt or argon2 hash.

Otherwise, every path under `/admin` answers 404. In `json` mode, `ADMIN_PASSWORD_HASH` is ignored.

`/admin` and every path under it never show a map, in both modes. A map named `admin` cannot be reached: rename it. Maps named `administrator` or `admin-fleet` are not affected.

In `database` mode, a value of `ADMIN_PASSWORD_HASH` that is not a complete hash stops the container at startup (see [The "$" in the hash](#the--in-the-hash)). An empty value does not stop the container: the administration is disabled.

`ADMIN_PASSWORD_HASH` is read when the container starts. After a change in `.env.prod.local`, recreate the container:

```bash
docker compose -f compose.yaml -f compose.prod.yaml up -d
```

`docker compose restart` keeps the environment of the old container, so it does not apply the change. When the hash is removed, `/admin` answers 404 again, also for an administrator who was logged in.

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
docker run --rm -it --entrypoint php nicolascodemate/geoloc-map:latest bin/console security:hash-password
```

Set the hash in `.env.prod.local`, between single quotes, then recreate the container:

```bash
ADMIN_PASSWORD_HASH='$2y$13$the-rest-of-the-printed-hash'
```

### The "$" in the hash

A hash holds several `$` characters. Docker Compose and the Symfony `.env` files read `$name` as a variable: they replace it with the value of that variable, empty in most cases, and the hash is cut.

- In `.env.prod.local` and in the other `.env` files (`.env.local`, `.env.dev.local`...), wrap the value in single quotes. Double quotes do not protect the `$`.
- In a Compose file (`environment:` in `compose.prod.yaml` or `compose.override.yaml`), write each `$` as `$$`. Quotes do not protect the `$` there:

  ```yaml
  environment:
      ADMIN_PASSWORD_HASH: '$$2y$$13$$the-rest-of-the-printed-hash'
  ```

- With `docker run -e`, wrap the value in single quotes for the shell.

When a `$` is read as a variable, Docker Compose shows a warning like this one in the terminal where you run `docker compose`. The warning is not in the container logs:

```
The "eIp2Cc2gicFNvHkXzCFl8" variable is not set. Defaulting to a blank string.
```

In `database` mode, the container then refuses to start, and logs this message:

```
ADMIN_PASSWORD_HASH is not a password hash: PHP does not recognize its format. A "$" in the value was probably read as a variable: in .env.prod.local and other .env files, wrap the value in single quotes; in a Compose file, write each "$" as "$$". Generate a hash with "php bin/console security:hash-password" (see docs/configuration.md, section "Administration"). Leave ADMIN_PASSWORD_HASH empty to disable the administration.
```

### Login

The login page is `/admin/login`. It asks for the password only. Every other path under `/admin` redirects to the login page until the administrator is logged in. The `Déconnexion` button of the administration pages logs the administrator out.

- After 5 failed attempts from the same client IP address, the login page refuses that address until 15 minutes have passed since its first attempt. The page then shows `Trop de tentatives de connexion. Réessayez dans quelques minutes.` The limit applies per IP address, not to the account: attempts from another address cannot lock the administrator out. IPv6 addresses of the same /64 network count as one address.
- A request that does not come from the login page (no valid CSRF token) is refused and does not count as an attempt: another website cannot use up the attempts of the administrator through their browser.
- Behind a reverse proxy, every client has the IP address of the proxy unless `TRUSTED_PROXIES` is set (see [Behind a reverse proxy](#behind-a-reverse-proxy)).
- The session is stored in the container. Recreating the container (`up -d` after a change, a new image) logs the administrator out. A login page left open during the recreation shows `Votre session a expiré. Rechargez la page et réessayez.`: reload the page and log in again.
- The session cookie is `HttpOnly` and `SameSite=Lax`. It is `Secure` when the request reaches the application over HTTPS.

Each login and each refused login writes one JSON line on the error output of the container (`docker compose logs php`), in the channel `admin_authentication`:

- `Administrator logged in.`, level `INFO`, with `client_ip`.
- `Administrator login refused.`, level `WARNING`, with `client_ip` and `reason` (for example `Invalid credentials.`, `Invalid CSRF token.` or `Too many failed login attempts, please try again in %minutes% minutes.`).

The password is never written in the logs.

### Manage maps

The home page of the administration, `/admin`, lists the maps in `database` mode, by name. Each row shows the current state of the map (`Ouverte` or `Fermée`, computed from its time rules when the page is displayed), the public address, the number of geolocated objects and of time rules, and the iframe code to embed the map in a website, with a button to copy it. Without any map, the page offers to create the first one.

The create and edit pages change the settings of a map: name, default latitude and longitude, default zoom level, refresh interval and custom message. Geolocated objects have their own pages, described in [Manage geolocated objects](#manage-geolocated-objects), and so do time rules, described in [Manage time rules](#manage-time-rules). Every value is checked when the form is sent:

| Field | Rule |
|-------|------|
| Name | 1 to 255 characters among letters, digits, `_` and `-`. It is part of the public address. `admin` (in any case) and any name starting with `_` are refused. Two names that differ only by case (`fleet` and `Fleet`) are the same name. |
| Latitude | A number from -90 to 90. |
| Longitude | A number from -180 to 180. |
| Zoom level | A whole number from 0 to 19. |
| Refresh interval | A whole number of seconds from 1 to 86400. It is stored in milliseconds, as `refresh_interval` of `GEOLOC_OBJECTS`. |
| Custom message | 500 characters at most. Left empty, the map shows `Aucune donnée de géolocalisation`. |

A map imported with a refresh interval that is not a whole number of seconds (for example 1500 ms) is shown rounded up (2 s) in the edit form, with the stored value named under the field. Nothing changes until the form is saved, and rounding up never polls the source faster than configured.

Open map pages follow a saved change at their next refresh, except the default center, zoom level and refresh interval, which apply when the page is reloaded.

Renaming a map changes its public address: `/old_name` answers 404 and the iframes that use it show an error. The edit form refuses a new name until the box confirming the rename is checked.

Deleting a map shows a confirmation page with the number of objects and time rules deleted with it. The deletion needs that page: a request without its token is refused and deletes nothing. It cannot be undone, and its public address answers 404 at once.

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
| Latitude path and longitude path | `Source HTTP` only, required. See [Coordinate paths](#coordinate-paths). |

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

A `Simulation` object has no source: the test is refused. The test is also refused, with the reason shown, when the form has expired (reload the page) or when the stored parameters of the object cannot be decrypted (see [Wrong key](#wrong-key)). When the test cannot be run at all, for example because the object or its map was deleted in another tab, the result reads `Le test n'a pas pu aboutir (statut 404). Rechargez la page.`

A test is limited to 10 per minute for the administrator account. The eleventh answers `Trop de tests en une minute. Réessayez dans N secondes.` and does not call the source.

Each test writes one JSON line on the error output of the container (`docker compose logs php`), in the channel `admin_source_test`, level `INFO`: `Geolocation source test of object "Truck" on map "my_car": success`, or the cause (`unreachable`, `tls_certificate`, `http_status`, `empty_body`, `not_json`, `json_neither_object_nor_list`, `coordinate_path_not_found`, `non_numeric_value`), with the URL called, the HTTP status and the duration. The values of secret parameters, and every query string written in the URL of the source, are replaced by `[masqué]` or `[redacted]` in the result and in the logs, whose lines never carry the message of an error either. A user name and a password written in the URL (`https://user:password@host/…`) are sent to the source as basic authentication and read `[redacted]@` in the result and in the logs, including the lines the public page writes when a source fails.

### Behind a reverse proxy

By default, Caddy in the container receives the requests and handles HTTPS itself. Leave `TRUSTED_PROXIES` empty in that case.

When a reverse proxy (Traefik, nginx, a load balancer) receives the requests and forwards them to the container, set `TRUSTED_PROXIES` in `.env.prod.local`, then recreate the container:

```bash
# The IP address of the proxy, as the container sees it
TRUSTED_PROXIES=172.18.0.2

# Or every private address range, when the proxy is on a private network such as a Docker network
TRUSTED_PROXIES=PRIVATE_SUBNETS
```

The application then reads the client IP address and the protocol from the `X-Forwarded-*` headers that the proxy sends. Without `TRUSTED_PROXIES`:

- Every client has the IP address of the proxy. 5 failed attempts from anybody refuse the login for everybody for 15 minutes, and the logs show the IP address of the proxy.
- When the proxy handles HTTPS and forwards the requests in HTTP, the session cookie is not `Secure`.

Never set `TRUSTED_PROXIES` without a proxy in front of the container. A client could then send any IP address in `X-Forwarded-For`, change it at each attempt, and escape the limit of attempts.

To allow `/admin` from an internal network only, configure the restriction in the proxy. This is planned in [#34](https://github.com/nicolas-codemate/geoloc-map/issues/34).

## Development vs Production

### Development (compose.yaml)

```yaml
environment:
  GEOLOC_OBJECTS: ${GEOLOC_OBJECTS:-[]}
```

No bind mount by default. You can:
- Use `GEOLOC_OBJECTS` env var with inline JSON
- Or set `GEOLOC_OBJECTS=/app/geoloc.json` and add a bind mount in `compose.override.yaml`

### Production (compose.prod.yaml)

To use an external JSON file, uncomment the volume mount in `compose.prod.yaml`:

```yaml
volumes:
  - ./frankenphp/certs:/etc/caddy/certs:ro
  # Uncomment the line below to use external JSON config file
  - ./geoloc.json:/app/geoloc.json:ro
```

Then set in `.env.prod.local`:

```bash
GEOLOC_OBJECTS=/app/geoloc.json
```

## Examples

### Example 1: Sandbox Mode (Testing)

Perfect for testing without real API:

```json
[
  {
    "mapName": "demo",
    "default_latitude": 48.8575,
    "default_longitude": 2.3514,
    "default_zoom_level": 12,
    "refresh_interval": 5000,
    "objects": [
      {
        "name": "Test Vehicle 1",
        "enable_sandbox": true
      },
      {
        "name": "Test Vehicle 2",
        "enable_sandbox": true
      }
    ]
  }
]
```

Access at: `https://your-domain.com/demo`

### Example 2: Real GPS Tracker

```json
[
  {
    "mapName": "fleet",
    "default_latitude": 48.8575,
    "default_longitude": 2.3514,
    "default_zoom_level": 10,
    "refresh_interval": 30000,
    "objects": [
      {
        "name": "Vehicle 001",
        "url": "https://gps-api.example.com/position",
        "query_params": {
          "vehicle_id": "001",
          "api_key": "your-secret-key"
        },
        "latitude_json_path": "location.lat",
        "longitude_json_path": "location.lon"
      }
    ]
  }
]
```

### Example 3: Time-Restricted Tracking

Only show vehicle position during business hours:

```json
[
  {
    "mapName": "company_car",
    "default_latitude": 48.8575,
    "default_longitude": 2.3514,
    "default_zoom_level": 12,
    "refresh_interval": 10000,
    "custom_message": "Véhicule non disponible en dehors des heures de service",
    "time_ranges": [
      {
        "days": ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"],
        "startTime": "08:00",
        "endTime": "18:00"
      }
    ],
    "objects": [
      {
        "name": "Company Vehicle",
        "url": "https://tracker.example.com/api/location",
        "query_params": {
          "device": "company_car_01"
        },
        "latitude_json_path": "position.latitude",
        "longitude_json_path": "position.longitude"
      }
    ]
  }
]
```

Outside Monday-Friday 8:00-18:00, the map shows default coordinates (48.8575, 2.3514) with the custom message.

### Example 4: Multiple Maps

```json
[
  {
    "mapName": "fleet",
    "default_latitude": 48.8575,
    "default_longitude": 2.3514,
    "default_zoom_level": 10,
    "refresh_interval": 30000,
    "objects": [
      {
        "name": "Truck 1",
        "enable_sandbox": true
      },
      {
        "name": "Truck 2",
        "enable_sandbox": true
      }
    ]
  },
  {
    "mapName": "personal",
    "default_latitude": 45.764043,
    "default_longitude": 4.835659,
    "default_zoom_level": 15,
    "refresh_interval": 60000,
    "objects": [
      {
        "name": "My Car",
        "url": "https://my-gps.example.com/location",
        "query_params": {
          "id": "my_car"
        },
        "latitude_json_path": "lat",
        "longitude_json_path": "lng"
      }
    ]
  }
]
```

Access at:
- `https://your-domain.com/fleet`
- `https://your-domain.com/personal`

## Troubleshooting

### Changes Not Visible

**Problem:** Modified `geoloc.json` but no changes appear

**Solutions:**
1. Clear Symfony cache: `docker compose exec php bin/console cache:clear`
2. Check file is mounted: `docker compose exec php cat /app/geoloc.json`
3. Restart container: `docker compose restart`

### Invalid JSON Error

**Problem:** Application shows error about invalid JSON

**Solutions:**
1. Validate your JSON: https://jsonlint.com/
2. Check for:
   - Missing commas
   - Trailing commas (not allowed in JSON)
   - Unescaped quotes in strings
   - Incorrect brackets/braces matching

### Map Not Found (404)

**Problem:** Accessing `https://domain.com/mapName` returns 404

**Solutions:**
1. Check `mapName` matches exactly (case-sensitive)
2. Verify configuration is loaded: check logs or clear cache
3. Ensure JSON file is properly mounted

### File Not Mounted

**Problem:** `docker compose exec php cat /app/geoloc.json` shows error

**Solutions:**
1. Check `geoloc.json` exists in project root
2. Verify volume mount in `compose.prod.yaml`
3. Check file permissions (should be readable)

## Security Considerations

### Protecting API Keys

The `geoloc.json` file may contain sensitive information (API keys, tokens):

1. **Never commit** `geoloc.json` to version control (already in `.gitignore`)
2. **Use file permissions** on the host:
   ```bash
   chmod 600 geoloc.json
   ```
3. **Consider environment variables** for secrets:
   - Store API keys in `.env.prod.local`
   - Reference them in your API requests if your API supports it
4. **Read-only mount** - The file is mounted as `:ro` (read-only) in the container
5. **Secrets in `query_params`, never in `url`** - In `database` mode, the base stores `query_params` encrypted and `url` in clear. Keep `GEOLOC_ENCRYPTION_KEY` apart from the copies of the base (see [Encryption key](#encryption-key))

### Backup Configuration

Always backup your `geoloc.json`:

```bash
# Create backup
cp geoloc.json geoloc.json.backup

# Or with timestamp
cp geoloc.json "geoloc.json.backup.$(date +%Y%m%d_%H%M%S)"
```

## Migration from Environment Variable

If you're currently using `GEOLOC_OBJECTS` environment variable and want to migrate:

1. **Extract current config:**
   ```bash
   # From .env.prod.local, copy the value of GEOLOC_OBJECTS
   echo $GEOLOC_OBJECTS | jq '.' > geoloc.json
   ```

2. **Validate the file:**
   ```bash
   cat geoloc.json | jq '.'
   ```

3. **Update deployment:**
   - Keep `GEOLOC_OBJECTS` in `.env.prod.local` as backup
   - The application will use `geoloc.json` (higher priority)

4. **Test:**
   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml up -d
   docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console cache:clear
   ```

5. **Once confirmed working, optionally remove GEOLOC_OBJECTS from .env.prod.local**

## Best Practices

1. **Start with example file:**
   - Always copy `geoloc.example.json` as a base
   - Don't edit the example file directly

2. **Use sandbox mode for testing:**
   - Test map configuration with `enable_sandbox: true` first
   - Switch to real API once layout is confirmed

3. **Set appropriate refresh intervals:**
   - Too short: Excessive API calls, potential rate limiting
   - Too long: Stale position data
   - Recommended: 10000-60000ms (10-60 seconds) for real-time tracking

4. **Validate JSON before deployment:**
   - Use an online validator or `jq`
   - IDEs like VS Code have built-in JSON validation

5. **Document your configuration:**
   - Add comments in a separate README
   - JSON doesn't support comments, so document externally

6. **Version control strategy:**
   - Commit `geoloc.example.json` with sanitized examples
   - Never commit `geoloc.json` (contains secrets)
   - Document configuration in README or wiki

## Additional Resources

- [Example Configuration](../geoloc.example.json) - Template file
- [Project README](../README.md) - General project documentation
