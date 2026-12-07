# Configuration Guide

This guide explains the format of the maps and how to configure them with the `GEOLOC_OBJECTS` environment variable, either as inline JSON or as the path of an external JSON file.

## Configuration Methods

The application reads the maps from one of two sources, chosen by `GEOLOC_CONFIG_SOURCE`:

| Source | Value | Where the maps live | How a change applies |
|--------|-------|---------------------|----------------------|
| JSON (default) | `json`, or the variable unset | `GEOLOC_OBJECTS`, read at each start: inline JSON or the path of a JSON file | Edit the file or the variable, then restart or recreate the container (see [Modifying Configuration at Runtime](#modifying-configuration-at-runtime)) |
| Database | `database` | A SQLite base, filled from `GEOLOC_OBJECTS` once and then edited in the administration under `/admin` | At the next request, without a restart |

This guide describes the format of `GEOLOC_OBJECTS` and the `json` source. The `database` source, the administration, the migration from `json` and the rollback are in the [Administration Guide](administration.md).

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
- Needs a container restart to see changes

## Configuration Parameters

The rules of these tables are the rules of the administration forms. The import into the base (`database` mode: initial import, import from the administration or the console) checks every value with them, and refuses the whole file when one value breaks them (see [Values that refuse the import](administration.md#values-that-refuse-the-import)). The `json` mode reads the same rules but never refuses the file: an invalid value gets its default, an invalid day, slot, rule or object is skipped, and each one is a warning in the logs. See [Warnings of the `json` mode](#warnings-of-the-json-mode).

A value set to `null` counts as a missing value. When a value with a default is missing, the import uses the default and logs a warning.

### Map Configuration

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `mapName` | string | ✅ | Unique identifier for the map, used in the URL (case-sensitive). 1 to 255 characters among letters, digits, `_` and `-`. `admin` (in any case) and any name starting with `_` are reserved. Two names that differ only by case (`fleet` and `Fleet`) are the same name. |
| `default_latitude` | number | ❌ (default `0`) | Default map center latitude, from -90 to 90 |
| `default_longitude` | number | ❌ (default `0`) | Default map center longitude, from -180 to 180 |
| `default_zoom_level` | integer | ❌ (default `12`) | Default zoom level, from 0 to 19 |
| `refresh_interval` | integer | ❌ (default `5000`) | Refresh interval in milliseconds: a whole number of seconds, from `1000` to `86400000`. `1500` is refused. In `json` mode, any integer from `1000` to `86400000` is accepted. |
| `last_known_position_max_age` | integer | ❌ (default `600`) | Duration in seconds during which the map keeps showing the last known position of an object whose source fails: a whole number of minutes (a multiple of `60`), from `0` to `604800` (7 days). `0` removes the marker at the first failure. In `json` mode, any integer from `0` to `604800` is accepted. See [When a source fails](#when-a-source-fails). |
| `custom_message` | string | ❌ | Message displayed when no data is available, 500 characters at most (default: "Aucune donnée de géolocalisation") |
| `time_ranges` | array | ❌ | Visibility time windows (see below) |
| `objects` | array | ❌ (default: no object) | Array of geolocatable objects |

### Object Configuration

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `name` | string | ✅ | Display name for the object, 1 to 255 characters. Two objects of the same map cannot have the same name, in any case (`Truck` and `truck` are the same name). |
| `url` | string | ⚠️ | API endpoint URL: an absolute address in `http` or `https`. Never put a secret in it: in `database` mode, the URL is stored in clear. |
| `query_params` | object | ❌ | Query parameters for the API request. A key cannot be empty. Put the API keys and tokens here: in `database` mode, they are stored encrypted (see [Encryption key](administration.md#encryption-key)). |
| `latitude_json_path` | string | ⚠️ | Path to latitude in API response, 255 characters at most (see [Coordinate paths](#coordinate-paths)) |
| `longitude_json_path` | string | ⚠️ | Path to longitude in API response, 255 characters at most (see [Coordinate paths](#coordinate-paths)) |
| `enable_sandbox` | boolean | ❌ | `true` uses fake random coordinates for testing. Only `true` or `false` is accepted. |

⚠️ Required unless `enable_sandbox` is `true`. With `enable_sandbox` set to `true`, these fields are optional and kept as written.

#### Coordinate paths

A coordinate path is a top-level key of the response, or keys separated by dots. A number selects an item of a list. Filters and wildcards are not supported.

| Response | Path |
|----------|------|
| `{"lat": 48.85, "lng": 2.35}` | `lat` |
| `{"data": {"latitude": 48.85}}` | `data.latitude` |
| `{"positions": [{"lat": 48.85}]}` | `positions.0.lat` |

When the response has a top-level key equal to the whole path (for example `"data.latitude"` or `"779"`), that key is used first.

#### When a source fails

When the source of an object does not answer, answers with an error or sends coordinates that cannot be read (not numbers, infinite, a latitude outside -90 to 90 or a longitude outside -180 to 180), the map keeps the marker at the last position it fetched. The marker stays for `last_known_position_max_age` seconds, counted from the time of that position. Past that duration the marker is removed. When no object has a position left, the page shows the custom message.

A visitor who opens the page during an outage sees the last known position too, as long as it is younger than `last_known_position_max_age`. Changing the `url`, the `query_params` or the coordinate paths of an object, or its sandbox mode, never shows the position fetched with the old values.

### Time Range Configuration

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `days` | array | ✅ | Days when the rule applies, at least one: a weekday (`Monday` to `Sunday`), an annual date (`MM-DD`), a precise date (`YYYY-MM-DD`), a French holiday keyword (`labor_day`, `easter_monday`...) or `french_holidays`. A rule without day is skipped in `json` mode and refused by the import. |
| `startTime` | string | ❌ (default `00:00`) | Start time (`HH:MM`, from `00:00` to `23:59`), or `open` / `closed`. Use it with `endTime` for a single time slot. |
| `endTime` | string | ❌ (default `23:59`) | End time (`HH:MM`, from `00:00` to `23:59`), after the start. Ignored with `open` or `closed`. |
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
- A rule whose `timeSlots` is not a list, or has no valid slot left, is skipped and a warning is logged. The next rules then decide.
- When a rule has both `timeSlots` and `startTime` / `endTime`, only `timeSlots` is used and a warning is logged.
- `open` and `closed` are not valid in a slot. Use them as the `startTime` of the rule, without `timeSlots`.
- A rule with `startTime` and `endTime` and no `timeSlots` works as before.

The skipped slots and rules above describe the `json` mode. The import into the base does not skip them: an invalid slot or rule refuses the whole file (see [Values that refuse the import](administration.md#values-that-refuse-the-import)).

### Warnings of the `json` mode

In `json` mode, the map is read with the rules of the import, and a map is always served. Each deviation is one warning in the logs, in French, that starts with the place of the value: `cartes[<mapName>].refresh_interval`, `cartes[<mapName>].time_ranges[0].days[1]`, `cartes[<mapName>].objects[0].name`. The warning ends with what is done:

| Deviation | What the `json` mode does |
|-----------|---------------------------|
| A map value that is not valid (for example `refresh_interval: "5000"`, `default_latitude: "48.8575"`) | The default value is applied. A missing value gets its default without a warning. |
| A `custom_message` that is not a string, or longer than 500 characters | The default message is applied. |
| An unknown key of a map, a time range, a slot or an object | The key is ignored. |
| An invalid day | The day is skipped. A rule without a valid day is skipped. |
| An invalid slot, or a slot that overlaps an earlier one | The slot is skipped. A rule without a valid slot is skipped. |
| An object that breaks a rule (no name or a name that is not a string, a name already used by an earlier object, an HTTP source without URL or paths, `enable_sandbox` that is not `true` or `false`, invalid `query_params`) | The object is skipped. |

Three values that the import refuses stay served as they have always been, with a warning: a `refresh_interval` that is not a whole number of seconds (`1500`), a `last_known_position_max_age` that is not a whole number of minutes (`90`), and a URL that is not an absolute `http://` or `https://` address (for example one that holds a space).

A single slot written with `startTime` and `endTime` that break the rules of a slot keeps opening the minutes it has always opened, and the warning gives the slot applied: `08:00` to `24:00` opens `08:00` to `23:59`, `08:00` to `18h00` opens `08:00` to `18:59`, and a slot that crosses midnight (`22:00` to `06:00`) never opens, like a `closed` rule. A slot that opens one minute (`10:00` to `10:00`) is applied as a `closed` rule too, since a slot must end after it starts.

## Modifying Configuration at Runtime

This section applies to the `json` source only. With the `database` source, a change to `geoloc.json` or `GEOLOC_OBJECTS` has no effect once the base holds maps: import the file instead (see [Export and import](administration.md#export-and-import)).

The application runs as a long-lived FrankenPHP worker: it reads `GEOLOC_OBJECTS` when the process starts and keeps it until the process stops. `cache:clear` does not apply a change of configuration.

### For External JSON File Users

After editing `geoloc.json`, restart the container so that the process reads the file again:

```bash
docker compose -f compose.yaml -f compose.prod.yaml restart
```

### For Environment Variable Users

If using `GEOLOC_OBJECTS` environment variable:

1. Edit `.env.prod.local`
2. Recreate the container. `docker compose restart` keeps the environment of the old container, so only `up -d` applies the new value:
   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml up -d
   ```

### Open pages

A page that is already open follows the configuration at each refresh. See [When a change applies](administration.md#when-a-change-applies).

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
    "last_known_position_max_age": 1200,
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
1. Check file is mounted: `docker compose exec php cat /app/geoloc.json`
2. Restart container: `docker compose restart`. After a change in `.env.prod.local`, use `docker compose up -d` instead, since `restart` keeps the old environment.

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
2. Verify configuration is loaded: check the logs, then restart the container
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
5. **Secrets in `query_params`, never in `url`** - In `database` mode, the base stores `query_params` encrypted and `url` in clear. Keep `GEOLOC_ENCRYPTION_KEY` apart from the copies of the base (see [Encryption key](administration.md#encryption-key))
6. **Exports hold the secrets in clear** - A file exported from the administration or with `app:configuration:export` holds every `query_params` value in clear, like `geoloc.json`. Apply the same rules: `chmod 600`, never committed, deleted once used (see [Export and import](administration.md#export-and-import)). So does a snapshot downloaded from the `Sauvegardes` page
7. **Keep the snapshots apart from the key** - The `.json.enc` files of `backups/` are encrypted with `GEOLOC_ENCRYPTION_KEY`: keep their copies apart from the key, like the copies of the base (see [Backups](administration.md#backups))
8. **Credentials of the backup destinations** - `GEOLOC_BACKUP_DESTINATIONS` holds passwords and S3 secrets: keep it in `.env.prod.local`, readable by you only (`chmod 600`), and the SFTP private key file likewise. The application never shows them and never logs them: the `Sauvegardes` page, the messages and the logs show the type, host and path only. The destinations receive the encrypted snapshots only. Never store `GEOLOC_ENCRYPTION_KEY`, nor `.env.prod.local`, which holds it, on a destination: whoever reads that destination could decrypt the snapshots. Give each destination an account limited to its directory or prefix (see [Permissions on the destination](administration.md#permissions-on-the-destination)). Like any environment variable, their values show in the Symfony profiler (development only) and in the output of `bin/console debug:container --env-vars`, to anyone with a shell in the container
9. **Backups sent by e-mail** - The attachment is the encrypted snapshot, as in `backups/`: a mailbox that holds it cannot read it without `GEOLOC_ENCRYPTION_KEY`, which never goes by e-mail. Keep the key apart from that mailbox, like from any other copy. `MAILER_DSN` holds the password of the mail server: keep it in `.env.prod.local` with the other secrets; the application never shows it and never logs it, and the startup messages never quote it. The recipients are not secrets: they appear on the `Sauvegardes` page, in the logs and in the status file. The e-mail text gives the instance name, the date, the reason and the number of maps, and the e-mail travels over the channel that `MAILER_DSN` sets: prefer a server that uses TLS. Nothing deletes the e-mails of a mailbox

### Backup Configuration

Always backup your `geoloc.json`:

```bash
# Create backup
cp geoloc.json geoloc.json.backup

# Or with timestamp
cp geoloc.json "geoloc.json.backup.$(date +%Y%m%d_%H%M%S)"
```

In `database` mode, the maps changed in the administration are not in `geoloc.json`. The application keeps encrypted snapshots of the configuration after each change, in the volume of the base (see [Backups](administration.md#backups)): send them out of the server with `GEOLOC_BACKUP_DESTINATIONS` or `GEOLOC_BACKUP_EMAIL_RECIPIENTS` (see [Copies outside the server](administration.md#copies-outside-the-server)), or copy them, since they are lost with the volume. An export gives a readable copy of the whole configuration, which can be imported again (see [Export and import](administration.md#export-and-import)). It holds the secrets in clear: keep it readable by you only, in a place as safe as the key:

```bash
(umask 077 && docker compose -f compose.yaml -f compose.prod.yaml exec -T php bin/console app:configuration:export > "geoloc-export-$(date +%Y%m%d_%H%M%S).json")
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
   - Mount `geoloc.json` in the container (uncomment the `geoloc.json` volume line in `compose.prod.yaml`)
   - Replace the value of `GEOLOC_OBJECTS` in `.env.prod.local` with the path of the file, `GEOLOC_OBJECTS=/app/geoloc.json`. There is only one variable: it holds either the JSON or the path of a file ending with `.json`, so the old inline value is no longer read. Keep a copy of it outside `.env.prod.local` if you want a backup

4. **Test:**
   ```bash
   docker compose -f compose.yaml -f compose.prod.yaml up -d
   ```

5. **Once confirmed working, delete the copy of the old inline value**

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
