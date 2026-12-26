# Configuration Guide

This guide is the reference of the format of the maps: the JSON of `GEOLOC_OBJECTS`, of `geoloc.json`, and of the exports and imports of the administration. It also describes the `json` storage mode and the rules of the import.

## Configuration Methods

The application reads the maps from one of two storage modes, chosen by `GEOLOC_CONFIG_STORAGE`:

| Storage mode | Value | Where the maps live | How a change applies |
|--------|-------|---------------------|----------------------|
| JSON (default) | `json`, or the variable unset | `GEOLOC_OBJECTS`, read at each start: inline JSON or the path of a JSON file | Edit the file or the variable, then restart or recreate the container (see [Modifying Configuration at Runtime](#modifying-configuration-at-runtime)) |
| Database | `database` | A SQLite base, edited in the administration under `/admin`. An empty base proposes to import the maps of `GEOLOC_OBJECTS` (see [Import of `GEOLOC_OBJECTS`](installation.md#import-of-geoloc_objects)) | At the next request, without a restart |

This guide describes the format of `GEOLOC_OBJECTS` and the `json` storage mode. The installation of each storage mode, the migration from `json` and the rollback are in the [Installation guide](installation.md), the administration in the [Administration guide](administration.md).

## Inline JSON or file

`GEOLOC_OBJECTS` holds the maps as inline JSON, on one line, or the path of a file in the container that ends with `.json`:

```bash
# In .env: inline JSON, between single quotes
GEOLOC_OBJECTS='[{"mapName":"my_car","default_latitude":48.8575,"default_longitude":2.3514,"default_zoom_level":12,"refresh_interval":5000,"objects":[{"name":"My Car","enable_sandbox":true}]}]'

# In .env: the file config/geoloc.json of the installation folder
GEOLOC_OBJECTS=/etc/geoloc-map/geoloc.json
```

A file is easier to read, to check and to edit than a single line of JSON: use a file beyond a map or two. Start from [geoloc.example.json](../geoloc.example.json). The installation folder mounts the file read-only (see [The `config` folder](installation.md#the-config-folder) and [Without administration](installation.md#without-administration)).

The rest of this guide shows the maps as a file:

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

The map answers at `https://carte.example.com/my_car`. Add `?height=<pixels>` to the address to set the height of the map when the public page is opened directly. A value that is not a whole number from 1 to 10000 keeps the default height, the height of the window. In an iframe, the `width` and `height` of the iframe decide the size of the map; the administration offers to choose them in the section `Intégration` of the `Réglages` tab.

## Configuration Parameters

The rules of these tables are the rules of the administration forms. The import of a file into the base (`database` mode, from the administration or the console) checks every value with them, and refuses the whole file when one value breaks them (see [Values that refuse the import](#values-that-refuse-the-import)). The `json` mode reads the same rules but never refuses the file: an invalid value gets its default, an invalid day, slot, rule or object is skipped, three values that the import refuses are kept, and each one is a warning in the logs. A map that the `json` mode cannot serve, such as a map without `mapName`, is skipped without a warning. See [Warnings of the `json` mode](#warnings-of-the-json-mode). The import of `GEOLOC_OBJECTS` into an empty base reads the file like the `json` mode (see [The import of `GEOLOC_OBJECTS` reproduces the `json` mode](#the-import-of-geoloc_objects-reproduces-the-json-mode)). A restore of a backup reads it with the same rules as the import of a file, except for the four values that this import keeps (see [the values a restore keeps](operations.md#values-a-restore-keeps)).

A value set to `null` counts as a missing value. When a value with a default is missing, the import uses the default and logs a warning.

### Map Configuration

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `mapName` | string | ✅ | Unique identifier for the map, used in the URL (case-sensitive). 1 to 255 characters among letters, digits, `_` and `-`. `admin` (in any case) and any name starting with `_` are reserved. Two names that differ only by case (`fleet` and `Fleet`) are the same name. |
| `default_latitude` | number | ❌ (default `0`) | Default map center latitude, from -90 to 90. Rounded to 7 decimal places (about 1 cm) by the import, the `json` mode and the form. The rounding is not a warning. |
| `default_longitude` | number | ❌ (default `0`) | Default map center longitude, from -180 to 180. Rounded to 7 decimal places (about 1 cm) by the import, the `json` mode and the form. The rounding is not a warning. |
| `default_zoom_level` | integer | ❌ (default `12`) | Default zoom level, from 0 to 19 |
| `refresh_interval` | integer | ❌ (default `5000`) | Refresh interval in milliseconds: a whole number of seconds, from `1000` to `86400000`. `1500` is refused. In `json` mode, any integer from `1000` to `86400000` is accepted. |
| `last_known_position_max_age` | integer | ❌ (default `600`) | Duration in seconds during which the map keeps showing the last known position of an object whose source fails: a whole number of minutes (a multiple of `60`), from `0` to `604800` (7 days). `0` removes the marker at the first failure. In `json` mode, any integer from `0` to `604800` is accepted. See [When a source fails](#when-a-source-fails). |
| `custom_message` | string | ❌ | Message displayed when no position is available, 500 characters at most (default: "Aucune donnée de géolocalisation"). Outside the time rules the page shows `Carte fermée, réouverture lundi à 8h` (or `Carte fermée` when no opening is planned within a year), followed by this message when one is set |
| `time_ranges` | array | ❌ | Visibility time windows (see below) |
| `objects` | array | ❌ (default: no object) | Array of geolocated objects |

### Object Configuration

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `name` | string | ✅ | Display name for the object, 1 to 255 characters. Two objects of the same map cannot have the same name, in any case (`Truck` and `truck` are the same name). |
| `url` | string | ⚠️ | API endpoint URL: an absolute address in `http` or `https`. Never put a secret in it: in `database` mode, the URL is stored in clear. |
| `query_params` | object | ❌ | Query parameters for the API request. A key cannot be empty. Put the API keys and tokens here: in `database` mode, they are stored encrypted (see [Encryption key](operations.md#encryption-key)). |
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

The page is served without waiting for the sources: it shows `Chargement en cours…` and asks for the positions as soon as it is displayed. It asks every source at the same time. A source that has not answered within 5 seconds counts as failing. One case takes longer: when the DNS server does not answer for the host name of a source, the positions wait until the resolver of the system gives up, about 20 seconds.

When the source of an object does not answer, answers with an error or sends coordinates that cannot be read (not numbers, infinite, a latitude outside -90 to 90 or a longitude outside -180 to 180), the map keeps the marker at the last position it fetched. The marker stays for `last_known_position_max_age` seconds, counted from the time of that position. Past that duration the marker is removed. When no object has a position left, the page shows the custom message.

A map outside its time rules shows no marker and the line `Carte fermée, réouverture lundi à 8h` instead of the custom message alone, so a closed map is not mistaken for an outage. The custom message follows on a second line when one is set.

A visitor who opens the page during an outage sees the last known position too, as long as it is younger than `last_known_position_max_age`. Changing the `url`, the `query_params` or the coordinate paths of an object, or its sandbox mode, never shows the position fetched with the old values.

### Time Rule Configuration

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `days` | array | ✅ | Days when the rule applies, at least one: a weekday (`Monday` to `Sunday`), a fixed month day (`MM-DD`), a full date (`YYYY-MM-DD`), a French holiday keyword (`labor_day`, `easter_monday`...) or `french_holidays`. A rule without day is skipped in `json` mode and refused by the import. |
| `startTime` | string | ❌ (default `00:00`) | Start time (`HH:MM`, from `00:00` to `23:59`), or `open` / `closed`. Use it with `endTime` for a single time slot. |
| `endTime` | string | ❌ (default `23:59`) | End time (`HH:MM`, from `00:00` to `23:59`), after the start. Ignored with `open` or `closed`. |
| `timeSlots` | array | ❌ | Several time slots for the same days. Each item has a `startTime` and an `endTime`. |

Without `time_ranges`, the objects are visible at all times. Outside the time rules, the map shows the default coordinates and the custom message instead of the objects.

#### Days

A day of `days` is one of:

- A day of the week: `"Monday"`, `"Tuesday"`... `"Sunday"`.
- A fixed month day, `MM-DD`: `"05-01"` for May 1st of every year.
- A full date, `YYYY-MM-DD`: `"2025-12-24"`.
- `"french_holidays"`: the 11 French public holidays at once.
- One French public holiday, computed for each year:

| Keyword | Holiday |
|---------|---------|
| `new_year` | January 1st |
| `easter_monday` | Monday after Easter (changes each year) |
| `labor_day` | May 1st |
| `victory_day` | May 8th |
| `ascension` | 39 days after Easter (changes each year) |
| `whit_monday` | 50 days after Easter (changes each year) |
| `bastille_day` | July 14th |
| `assumption` | August 15th |
| `all_saints` | November 1st |
| `armistice` | November 11th |
| `christmas` | December 25th |

#### Order of the rules

The rules are read in order, and the first rule whose days match the current date decides: its times say whether the objects are visible, and the next rules are not read. On a date that no rule matches, the objects are hidden. `"startTime": "closed"` hides the objects for the whole day, and `"startTime": "open"` shows them for the whole day. Put the specific rules (holidays, full dates) before the general rules (days of the week):

```json
"time_ranges": [
    {
        "days": ["bastille_day", "assumption"],
        "startTime": "10:00",
        "endTime": "14:00"
    },
    {
        "days": ["french_holidays"],
        "startTime": "closed"
    },
    {
        "days": ["2025-12-24"],
        "startTime": "08:00",
        "endTime": "12:00"
    },
    {
        "days": ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"],
        "timeSlots": [
            { "startTime": "08:00", "endTime": "12:00" },
            { "startTime": "14:00", "endTime": "18:00" }
        ]
    },
    {
        "days": ["Saturday", "Sunday"],
        "startTime": "closed"
    }
]
```

In this example:

1. Bastille Day and Assumption: open from 10:00 to 14:00, before the rule that closes the other holidays.
2. The other French holidays: closed.
3. December 24, 2025: open from 08:00 to 12:00.
4. Monday to Friday: open from 08:00 to 12:00 and from 14:00 to 18:00.
5. Saturday and Sunday: closed.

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

The skipped slots and rules above describe the `json` mode. The import into the base does not skip them: an invalid slot or rule refuses the whole file (see [Values that refuse the import](#values-that-refuse-the-import)).

### Warnings of the `json` mode

In `json` mode, the map is read with the rules of the import, and a map is always served. Each deviation inside a map is one warning line in the logs. The line starts with `Map "<mapName>": configuration warning: `, then gives the French message of the import, which starts with the place of the value: `Carte « <mapName> », refresh_interval`, `Carte « <mapName> », time_ranges[0].days[1]`, `Carte « <mapName> », objects[0].name`. The warning ends with what is done:

| Deviation | What the `json` mode does |
|-----------|---------------------------|
| A map value that is not valid (for example `refresh_interval: "5000"`, `default_latitude: "48.8575"`, `default_zoom_level: -1`) | The default value is applied. A missing value gets its default without a warning. |
| A `default_zoom_level` above 19, such as `20` | The zoom level 19 is applied. |
| A `custom_message` that is not a string, or longer than 500 characters | The default message is applied. |
| An unknown key of a map, a time rule, a slot or an object | The key is ignored. |
| A `time_ranges` that is not a list | Every time rule is ignored. |
| A time rule that is not an object, without `days`, or whose `days` is not a list | The rule is skipped. |
| An invalid day | The day is skipped. A rule without a valid day is skipped. |
| An invalid slot, or a slot that overlaps an earlier one | The slot is skipped. A rule without a valid slot is skipped. |
| An `objects` that is not a list | Every object is ignored. |
| An object that breaks a rule (not a JSON object, no name, a name that is not a string or longer than 255 characters, a name already used by an earlier object, an HTTP source without URL or paths, a path longer than 255 characters, a `url` or a path that is not a string, `enable_sandbox` that is not `true` or `false`, a `query_params` that is neither an object nor a list, an empty parameter key, a number too large to be stored in a parameter value) | The object is skipped. |

When every time rule of a map is skipped, the map has no rule left, and a map without rule is open at all times: it shows its objects day and night.

A worker logs the warnings of a map once, the first time it reads it, since the `json` configuration only changes at a restart: a map that nobody opens logs nothing. In `database` mode, a map is read again at each request, but a worker logs the same warning only once until it restarts.

A map that the `json` mode does not serve logs nothing at all: an entry that is not a JSON object, a map without a usable name, the second map with the same name (see [A `GEOLOC_OBJECTS` that the `json` mode accepts can be refused](#a-geoloc_objects-that-the-json-mode-accepts-can-be-refused)). The preview of the import of `GEOLOC_OBJECTS` shows them (see [Import of `GEOLOC_OBJECTS`](administration.md#import-of-geoloc_objects)).

Three values that the import refuses stay served as they have always been, with a warning: a `refresh_interval` that is not a whole number of seconds (`1500`), a `last_known_position_max_age` that is not a whole number of minutes (`90`), and a URL that is not an absolute `http://` or `https://` address (for example one that holds a space).

A single slot written with `startTime` and `endTime` that break the rules of a slot keeps opening the minutes it has always opened, and the warning gives the slot applied: `08:00` to `24:00` opens `08:00` to `23:59`, `08:00` to `18h00` opens `08:00` to `18:59`, and a slot that crosses midnight (`22:00` to `06:00`) never opens, like a `closed` rule. A slot that opens one minute (`10:00` to `10:00`) is applied as a `closed` rule too, since a slot must end after it starts. A time without its leading zero (`8:00` to `18:00`) and a keyword in capitals (`Open`, `CLOSED`) open no minute at all, so a whole rule written that way closes its days: the warning gives the correction, `écrivez « 08:00 » au lieu de « 8:00 »` or `écrivez « open » en minuscules`.

## Import rules

In `database` mode, the import of a file, from the administration or the console (see [Export and import](administration.md#export-and-import)), checks the file with the rules of the [Configuration Parameters](#configuration-parameters). The import of `GEOLOC_OBJECTS` that an empty base proposes is the one exception: it reads `GEOLOC_OBJECTS` like the `json` mode (see [The import of `GEOLOC_OBJECTS` reproduces the `json` mode](#the-import-of-geoloc_objects-reproduces-the-json-mode)). A restore of a backup, from the list or from a file, applies the same rules too, and accepts the four values that the import of `GEOLOC_OBJECTS` keeps, each with a warning (see [the values a restore keeps](operations.md#values-a-restore-keeps)).

### Messages of the import

Every import (administration, console, and the import of `GEOLOC_OBJECTS`) gives its errors and warnings in French, the language of the administration forms. Each message starts with the place of the value in the file: the map, then the key inside the map. A map is named by its `mapName` and counted from 1: `Carte « company_fleet » (2e du fichier)` is the second map of the file. A map with no usable name (missing, malformed or reserved) is only counted: `2e carte du fichier`. Inside the map, the key keeps its technical name, and the indexes of a list start at 0: `time_ranges[0]` is the first time rule. A message about the whole file starts with `fichier`:

```
Carte « company_fleet » (2e du fichier), time_ranges[0].days[2] : « Mondy » n'est pas un jour reconnu.
2e carte du fichier, mapName : Le nom de la carte est obligatoire.
Carte « company_fleet » (1re du fichier), refresh_interval : L'intervalle de rafraîchissement doit être un nombre entier de secondes. (valeur lue : 1500 ms)
fichier : Le fichier ne contient aucune carte.
```

The messages name maps, objects, keys, days and times. They never show a URL or the value of a query parameter.

In the container logs, the import of `GEOLOC_OBJECTS` writes each of its warnings on its own line once the import is confirmed, after an English prefix: `GEOLOC_OBJECTS imported with a warning: `.

### Values that refuse the import

The import refuses the whole file when one value breaks the rules of the [Configuration Parameters](#configuration-parameters). It lists every refused value, one message each, and writes no map. Among them:

- The file is not valid JSON, is not a list of maps, or holds no map. A file uploaded in the administration is also refused above 1 MB; the console import has no size limit.
- The file starts with a byte order mark (BOM): saved as "UTF-8 with BOM" or in UTF-16. Save it again in UTF-8 without BOM; `json` mode refuses these files too.
- An entry of the list, a time rule, a slot or an object is not a JSON object; `time_ranges`, `objects`, `days` or `timeSlots` is not a list; `query_params` is not an object.
- A value has the wrong type: a `mapName` or a `custom_message` that is not a string, a number written as a string, an `enable_sandbox` that is not `true` or `false`.
- A map without `mapName`, a malformed or reserved `mapName`, or two maps with the same name in any case.
- A latitude, a longitude or a zoom level out of its range, or a `refresh_interval` that is not a whole number of seconds from 1 to 86400 (`1500` is refused).
- A `last_known_position_max_age` that is not a whole number of minutes, in seconds, from 0 to 604800 (`90` is refused).
- A `custom_message` longer than 500 characters.
- A time rule without day (missing `days` or empty list), or with an unknown day (`"Mondy"`) or a date that does not exist (`02-30`).
- A time that is not `HH:MM` from `00:00` to `23:59` (`18h00` and `24:00` are refused), a slot whose start is not before its end, a slot that crosses midnight (`22:00` to `06:00`), overlapping slots, `open` or `closed` in a slot, or an empty `timeSlots`.
- An object without name, two objects of the same map with the same name in any case, or an object that is not in sandbox mode and has no `url`, `latitude_json_path` or `longitude_json_path`, or a `url` that is not an absolute `http` or `https` address.
- An empty key in `query_params`, or a number too large to be stored (for example `1e999`) at any depth of a parameter value.

### Values imported with a warning

The import accepts these values, logs or shows a warning, and stores the map as the `json` mode serves it:

- A missing `default_latitude` or `default_longitude` is stored as `0`, a missing `default_zoom_level` as `12`, a missing `refresh_interval` as `5000` ms, a missing `last_known_position_max_age` as `600` s, and a missing `objects` as no object.
- In a time rule without `timeSlots`, a missing `startTime` is stored as `00:00` and a missing `endTime` as `23:59`.
- An unknown key of a map, a time rule, a slot or an object is ignored. The warning names the key, never its value.
- The `start` and `end` keys of a time rule are ignored, with a dedicated warning: an older version of `geoloc.example.json` used them by mistake. Use `startTime` and `endTime`.
- When a time rule has both `timeSlots` and `startTime` / `endTime`, only `timeSlots` is kept.
- With `startTime` set to `open` or `closed`, `endTime` is ignored.

Without a warning: an empty `query_params` (`{}`) is stored as no parameter, and an empty `custom_message` is kept, so the map shows an empty message.

### A `GEOLOC_OBJECTS` that the `json` mode accepts can be refused

The `json` mode serves files that the import of a file refuses as a whole:

- It reads a root that is a JSON object, not a list, as the list of its values.
- It serves a map under any name that an address can carry, even a name that the import refuses: `my car`, `é`, `a.b`, a name longer than 255 characters, `Admin`, `_x`. It serves two maps whose names differ only by case, such as `fleet` and `Fleet`, at two addresses.
- It replaces or skips the values of the table of [Warnings of the `json` mode](#warnings-of-the-json-mode), and keeps three values that the import refuses: a `refresh_interval` of `1500`, a `last_known_position_max_age` of `90` and a URL that is not an absolute address.
- It applies a single slot that ends at `24:00` until `23:59`, and a rule whose time has no leading zero (`8:00`) or whose keyword is in capitals (`Open`) as a `closed` rule. A map whose rules are all skipped is open at all times.

It never serves, and never warns about, an entry of the list that is not a JSON object, a map without `mapName`, with an empty `mapName` or with a `mapName` that is not a string, a name that contains `/` or is `.`, `..` or `admin`, and the second map with exactly the same name: only the first one is served.

The import from the administration or the console refuses such a file: correct the values that its errors name, for example `23:59` instead of `24:00`, or two slots instead of one that crosses midnight (see [Messages of the import](#messages-of-the-import)). The import of `GEOLOC_OBJECTS` that an empty base proposes does not refuse it (see the next section).

Earlier versions imported `GEOLOC_OBJECTS` at the first start in `database` mode with the rules of the import of a file, so such a file left the base empty. With this version, an empty base proposes its import at the next login.

### The import of `GEOLOC_OBJECTS` reproduces the `json` mode

While the base holds no map, the page `Cartes` proposes to import the maps of `GEOLOC_OBJECTS` (see [Import of `GEOLOC_OBJECTS`](installation.md#import-of-geoloc_objects)). This import reads `GEOLOC_OBJECTS` the way the `json` mode serves it, and stores exactly the maps that the `json` mode served:

- A value that the `json` mode replaced or skipped is stored replaced or skipped.
- A value that it kept is stored as it is: a `refresh_interval` of `1500`, a `last_known_position_max_age` of `90`, a URL that is not an absolute address, and a name that the import of a file refuses but the `json` mode served (`my car`, `Admin`, `_x`, more than 255 characters). The map keeps its public address.
- A map that the `json` mode never served is not imported.
- Of two maps whose names differ only by case, the first one is imported and the later one is not: the administration treats `fleet` and `Fleet` as the same name. Create the later map again under another name.
- A map whose name holds the text `%2F` (such as `north%2Fsouth`) is not imported: the `json` mode serves it, but the addresses of the administration read `%2F` as `/` and could not open it. Rename it in `GEOLOC_OBJECTS` to import it.
- A root that is a JSON object is read as the list of its values.
- A map whose time rules are all skipped is imported without rule, so open at all times, as in `json` mode.

Each of them is one warning of the preview, with its place in the file (see [Messages of the import](#messages-of-the-import)), what is imported, and how to correct it. Only this import reads a file this way: the import of a file from the administration or the console still refuses these values. A restore accepts the four values that it keeps, with a warning, but no other value that the import refuses (see [the values a restore keeps](operations.md#values-a-restore-keeps)).

Correct the values stored as the `json` mode served them in the administration, after the import:

- In the `Réglages` tab, a refresh interval that is not a whole number of seconds and a duration of the last known position that is not a whole number of minutes are shown rounded up (`2 s` for `1500` ms, `2 min` for `90` s), with the stored value named under the field: saving the form stores the rounded value.
- The form of an object refuses to save a URL that is not an absolute address until it is corrected.
- The `Réglages` tab refuses to save a name that the import refuses until the map is renamed, and renaming a map changes its public address (see [Manage maps](administration.md#manage-maps)).

Until then, such a value has two costs. In `database` mode, its warning is logged again by each worker, at each restart. And every backup holds the value, the `Initial` backup written after the import included: a restore accepts these backups and restores the value as it was stored, with a warning (see [the values a restore keeps](operations.md#values-a-restore-keeps)). An export that holds such a value is refused by the import of the page `Export et import`: restore it with `Restaurer depuis un fichier` of the page `Sauvegardes`, or correct the value in the administration before the export.

## Modifying Configuration at Runtime

This section applies to the `json` storage mode only. With the `database` storage mode, a change to `geoloc.json` or `GEOLOC_OBJECTS` has no effect once the base holds maps: import the file instead (see [Export and import](administration.md#export-and-import)).

The application runs as a long-lived FrankenPHP worker: it reads `GEOLOC_OBJECTS` when the process starts and keeps it until the process stops. `cache:clear` does not apply a change of configuration. After a change of `config/geoloc.json`, run `docker compose restart`. After a change of `GEOLOC_OBJECTS` in `.env`, run `docker compose up -d`: `restart` keeps the environment of the old container. A page that is already open follows the configuration at each refresh (see [When a change applies](#when-a-change-applies)).

## When a change applies

In `database` mode, a change saved in the administration applies without a restart. In `json` mode, a change of `geoloc.json` needs a restart (see [Modifying Configuration at Runtime](#modifying-configuration-at-runtime)).

An open map page asks the server for fresh data at each refresh interval. On that refresh it applies the current configuration:

- objects that were added, removed or moved to another URL,
- time rules,
- the custom message.

If the map was deleted or renamed, the page shows the "no data" state with the default message.

The map follows the objects: at each refresh it fits all of them in the view, and it never zooms in closer than the default zoom level. The follow stops as soon as the visitor drags the map, zooms (wheel, zoom buttons, double-click, pinch, shift + drag) or moves it with the keyboard. The `Recentrer` button in the bottom right corner is greyed out while the map follows the objects, and a click on it brings the follow back. A reload of the page restarts the follow.

When an object is outside the visible part of the map, a round blue arrow on the edge of the map points toward it. A click on the arrow centers the map on that object, keeps the zoom, and stops the follow like any other move.

The default center, the default zoom level and how often the page asks the server apply only after the page is reloaded.

The refresh interval also sets how long a fetched position stays in the server cache, and a new interval applies at once: a cached position older than the new interval is fetched again at the next refresh.

When the source of an object fails, the map keeps the marker at the last known position for the duration set by `last_known_position_max_age` (600 s by default), then removes it. A page opened during the outage shows that position too. A source whose `url`, `query_params`, coordinate paths or sandbox mode changed never shows the position fetched with the old values.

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

The problems of the installation (a change with no effect, a map that answers 404, `/admin` that answers 404) are in the [Troubleshooting](installation.md#troubleshooting) table of the Installation guide.

### Invalid JSON

`GEOLOC_OBJECTS` must be valid JSON. Check the file before a restart, with `jq` or the JSON check of your editor:

```bash
jq . config/geoloc.json > /dev/null && echo valid
```

The usual mistakes are a missing comma, a comma after the last item of a list or an object, a quote that is not escaped in a string, and brackets that do not match. In `json` mode, a `GEOLOC_OBJECTS` that is not valid JSON makes every map page answer 500, and the logs give the error. In `database` mode, the page `Cartes` of an empty base shows `GEOLOC_OBJECTS ne peut pas être lu` instead of proposing its import: upload the file in `Export et import`, which gives the line and the column of a syntax error, and names each refused value (see [Messages of the import](#messages-of-the-import)).

### File not mounted

`docker compose exec php cat /etc/geoloc-map/geoloc.json` must print the file. If it answers `No such file or directory`, check that the file is `config/geoloc.json`, next to `compose.yaml`, and that `GEOLOC_OBJECTS` gives the path in the container, `/etc/geoloc-map/geoloc.json`, not the path on the server (see [The `config` folder](installation.md#the-config-folder)).

## Secrets in the configuration

The `query_params` of the objects often hold API keys and tokens:

1. Never commit `geoloc.json` to version control: the `.gitignore` of the repository already excludes it.
2. Keep the file readable by you only, with `chmod 600 config/geoloc.json`. The `config` folder is mounted read-only in the container.
3. Put the secrets in `query_params`, never in `url`: in `database` mode, the base stores `query_params` encrypted and `url` in clear (see [Encryption key](operations.md#encryption-key)).
4. An export, and a backup downloaded from the `Sauvegardes` page, hold every `query_params` value in clear, like `geoloc.json`: apply the same rules, and delete them once used (see [Export and import](administration.md#export-and-import)).

The backups, the copies of the base, the backup destinations and `.env` are covered in the [Operations guide](operations.md): see [Keep the key](operations.md#keep-the-key), [Back up the server files](operations.md#back-up-the-server-files) and [Secrets in `.env`](operations.md#secrets-in-env).

## Best Practices

1. Start from `geoloc.example.json`, and keep the example file unchanged.
2. Try a new map with `enable_sandbox: true` first, then switch to the real source once the map looks right.
3. Choose the refresh interval for the source: too short, it sends many requests and can reach the limits of the API; too long, the positions are old. 10000 to 60000 ms (10 to 60 seconds) suits most trackers.
4. Check the JSON before each restart or import (see [Invalid JSON](#invalid-json)).
5. JSON has no comments: describe the maps in a separate file.

## Additional Resources

- [Example Configuration](../geoloc.example.json) - Template file
- [Project README](../README.md) - General project documentation
