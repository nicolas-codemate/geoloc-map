# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

This is a Symfony 8.2 geolocation mapping application built with PHP 8.6 and FrankenPHP. It displays geolocated objects on interactive maps using Leaflet through Symfony UX components. Maps are configured via environment variables and can be embedded as iframes in external websites.

## Development Commands

### Docker-based Development (Required)
PHP is not installed locally - all commands must run through Docker containers:

- `make up` - Start development containers (uses ports 8080, 4443, 8443)
- `make down` - Stop containers
- `make build` - Build Docker images
- `make start` - Build and start containers
- `make logs` - View container logs
- `make sh` or `make bash` - Access PHP container shell

### PHP Commands (via Docker)
- `make sf c="console_command"` - Run Symfony console commands
- `make cc` - Clear Symfony cache
- `make composer c="composer_command"` - Run Composer commands
- `make test c="phpunit_options"` - Run PHPUnit tests

### Production Deployment
```bash
# Build production images
make build-prod

# Deploy with custom domain
SERVER_NAME=your-domain.example.com docker compose -f compose.yaml -f compose.prod.yaml up --wait
```

## Architecture Overview

### Core Components
- **MapController** (`src/Controller/MapController.php`) - Main route handler for `/{mapName}`
- **MapConfigurationSourceInterface** (`src/Service/MapConfigurationSourceInterface.php`) - Where map configurations are read from, in the pivot format (one entry of `GEOLOC_OBJECTS`); `JsonMapConfigurationSource` wraps the `GEOLOC_OBJECTS` JSON and stays frozen until restart; `DatabaseMapConfigurationSource` reads the SQLite base at each call
- **ConfiguredMapConfigurationSource** (`src/Service/ConfiguredMapConfigurationSource.php`) - The alias of `MapConfigurationSourceInterface`: picks the json or database source from `GEOLOC_CONFIG_SOURCE` at runtime, through a service locator, so `json` mode never builds the EntityManager
- **MapDefinitionConverter** (`src/Service/MapDefinitionConverter.php`) - Converts the entities to the pivot format and back; `MapConfigBuilder` stays the only interpreter of the pivot format
- **PivotMapConfigurationValidator** (`src/Service/PivotMapConfigurationValidator.php`) - Strict check of every import (initial, admin, console) with the form constraints, one rule set: any error refuses the whole file, defaults and ignored keys are warnings; messages are French and located (`cartes[1].time_ranges[0].days[2] : ...`). It must never throw on bad data: type-check a value before any constraint
- **MapConfigBuilder** (`src/Service/MapConfigBuilder.php`) - Builds map configurations from environment JSON
- **MapLive** (`src/Twig/Components/MapLive.php`) - Live component handling real-time map updates
- **GeolocatableObject** (`src/Model/GeolocatableObject.php`) - Fetches geolocation data from external APIs

### Key Models
- **MapConfig** - Contains map settings (default coordinates, zoom, refresh interval, time ranges, custom message)
- **GeolocatableObject** - Represents objects that can be geolocated via HTTP APIs
- **Coordinates** - Latitude/longitude data container
- **TimeRangeContainer** - Manages visibility time windows with first-match-wins priority logic
- **TimeRange** - Individual time range rule with day matchers and one or more time slots
- **TimeSlot** - One start/end time pair (bounds included); a rule is open when the time falls in one of its slots
- **DayMatcher** - Flexible day matching (weekdays, dates, holiday keywords)
- **FrenchHoliday** (enum) - All 11 French public holidays with keyword mapping
- **FrenchHolidayCalculator** - Calculates holiday dates including mobile holidays (Easter-based)

### Configuration System
Maps are configured via the `GEOLOC_OBJECTS` environment variable containing JSON array:
```json
[{
    "mapName": "my_car",
    "default_latitude": 48.8575,
    "default_longitude": 2.3514,
    "default_zoom_level": 12,
    "refresh_interval": 5000,
    "custom_message": "Véhicule non disponible",
    "time_ranges": [...],
    "objects": [...]
}]
```
- `custom_message` (optional): Message displayed when no data is available (outside time ranges or when objects cannot be fetched). Default: "Aucune donnée de géolocalisation"
- Open pages follow the current configuration at each refresh (objects, time ranges, custom message, deleted map); default center, zoom and polling frequency apply on reload only, while the position cache lifetime follows `refresh_interval` from the next fetch

`GEOLOC_CONFIG_SOURCE` picks where maps are read: `json` (default, `GEOLOC_OBJECTS` at each start) or `database` (a SQLite base); any other value is a startup error listing both. `GEOLOC_DATA_DIR` (default `var/data`, relative to the project directory through the `project_path:` env processor) holds `geoloc-map.sqlite`; it is resolved in `database` mode only (`GeolocDataDirectory`, injected through a service closure), so `json` mode ignores an empty value. The entrypoint reads the source from the stdout of `app:configuration-source:prepare`, run with `SHELL_VERBOSITY=0` and `display_errors=stderr` so quiet mode or a PHP message cannot empty or pollute it. In `database` mode the entrypoint runs `app:configuration-source:prepare` (checks the key and `GEOLOC_BACKUP_RETENTION_COUNT`, default 30, minimum 2, creates the directory), the migrations (any `doctrine:migrations:*` command runs with foreign keys off, so a table rebuild cannot cascade-delete rows), then `app:configuration:import-initial` (imports `GEOLOC_OBJECTS` only into an empty base, always exits 0). `compose.prod.yaml` mounts the named volume `geoloc_data` on `/app/var/data`. Nothing reads `DATABASE_URL`. Operator docs: `docs/configuration.md#configuration-source`.

`GEOLOC_ENCRYPTION_KEY` is required in `database` mode only (checked by `app:configuration-source:prepare`, so generate it with `app:encryption-key:generate` run without the entrypoint); tests get their key from `phpunit.dist.xml`. KeyManagement is experimental in 8.2: run `app:encryption:verify` before and after any upgrade of `symfony/*`.

`/admin` exists only in `database` mode with a recognized `ADMIN_PASSWORD_HASH`; otherwise every path under it answers 404 before routing and the firewall, so an admin test sets both. A hash in a `.env` file needs single quotes, `$$` in a Compose file. Public routes are `stateless: true`: keep any session use under `/admin`. An admin Live component needs `#[AsLiveComponent(route: ...)]` under `/admin`, since `/_components` is outside the firewall. Admin routes take `priority: 1`; the fallback `admin_not_found` stays at `-10` so it never shadows them. Tests that submit the login form clear the `cache.rate_limiter` pool. Map setting rules live in the `src/Validator/*Requirements` constraints, on pivot values (milliseconds for the interval), so the import reuses them. Deleting a map goes through a DQL `DELETE` relying on `ON DELETE CASCADE`: never `remove()` it, which would decrypt its objects. The time rules form saves the rules in collection key order (`assets/admin/time_rules_editor.js` renumbers the indexes in DOM order), through `MapDefinition::replaceTimeRules()`; its nested types set `error_bubbling` to `false` so a rule error stays in the rule. Object pages decrypt only the edited object: never `appendGeolocatedObject()` nor the `geolocatedObjects` collection there, and a secret query parameter value never reaches a view (`QueryParameterType::finishView()`). Source tests go through `GeolocationSourceTester`, never write the `geolocated_objects` pool, and never output an HTTP client exception message (it holds the query string). Operator docs: `docs/configuration.md#administration`.

Every import goes through `MapConfigurationImporter`: it replaces all maps in one transaction (DQL `DELETE`, never a merge) and refuses when `MapDefinitionRepository::computeConfigurationFingerprint()` changed since the analysis; after a failure the EntityManager is closed, so a controller answers with a redirect only. The file waiting for confirmation lives in `PendingConfigurationImportStore` (encrypted, one hour at most): never put its contents in the session, a hidden field or a plaintext file. The export refuses the whole file when one object cannot be decrypted, since a file without it would delete it at the next import. No import or export message, log or preview prints a `query_params` value or a URL. Operator docs: `docs/configuration.md#export-and-import`.

Every successful save (admin save, import confirm, console import, initial import, restore) calls `ConfigurationBackupRecorder::record()` once, after the commit, never on a failure path; a failed snapshot only warns and never undoes the save, so `record()` must never throw. The snapshot is compared as plaintext (`exportAsJson()`) with the decrypted newest one, never with `computeConfigurationFingerprint()` (an unchanged save changes the rows). `BeforeRestore` is never deduplicated and a failure to write it refuses the restore. A restore goes through `ConfigurationBackupRestorer`, hence `MapConfigurationImporter`, with its source already read into memory: the rotation it triggers may delete that file. Snapshots live in `GEOLOC_DATA_DIR/backups`: build a path only from an id that `ConfigurationBackupStore` parsed (strict anchored pattern + `ConfigurationBackupReason::tryFrom()`), never from a browser value; temporary names stay outside that pattern, and the lock file stays in `backups/` so every container on the volume shares it. Operator docs: `docs/configuration.md#backups`.

The optional `scheduler` service (commented out in `compose.prod.yaml`) starts through the `scheduler` branch of `docker-entrypoint.sh`, which never migrates; its handler never throws, and `GEOLOC_BACKUP_SCHEDULE` is checked by `app:backup:check-schedule`, never by `app:configuration-source:prepare`, so a bad cron never stops the website.

`GEOLOC_BACKUP_DESTINATIONS` is resolved through a service closure only (never read in `json` mode). `record()` only marks `BackupDestinationSynchronizationRequest`; `BackupDestinationSynchronizer` runs on `kernel.terminate`/`console.terminate` (non-blocking lock, 10 s budget checked before each remote operation, `set_time_limit()` called first since the worker's timer covers terminate, and the previous limit put back when the run returns), from the scheduler handler or `app:backup:send-to-destinations`, never under the backup lock, and never throws, lock included. Remote operations go through `BackupDestinationRemoteDirectory`, shared with `BackupDestinationTester`: it connects at its first operation, so keep that operation inside the per-destination `try` (an unreadable key throws there), and it keeps the connection, or the failure to open it, for the whole run. A snapshot that cannot be read or written stops neither the other snapshots nor the rotation, unless the failure is one of `BackupDestinationFailure::concernsTheWholeDestination()`; the destination still ends as failed, with the first failure. `backups/` is listed once before the first pass and once after each pass, never per destination. A failed or stopped attempt saves its status at once; a completed one saves it when its pass ends, dated when the attempt ended: `withInterruptedAttempt()`, never a success, when the listing after the pass holds a newer snapshot. Statuses are read once per run (`BackupDestinationStatusStore::loadForRun()`), under the synchronization lock. Remote names go through `ConfigurationBackupStore::parseBackupFileName()` and `buildBackupFileName()`. Confirm sends and deletes with one re-listing (`confirmOperationsByListing()`), never `fileSize()`/`fileExists()`: the SFTP adapter ignores a refused delete and lists nothing on failure, and on S3 they are HEAD requests needing `s3:GetObject`. Remote rotation keeps the newest ids of local and remote together: never delete a remote snapshot because it is missing locally. `ConfiguredBackupDestinations` first refuses an entry that does not hold exactly one unencoded `@`, so two entries joined by a comma are refused wherever the second one sits; host, bucket, region and endpoint host keep their own strict patterns. No DSN, credential or third-party exception message in a log, message or view (`BackupDestinationFailureClassifier::describeForLog()` gives classes and AWS code); Twig gets `BackupDestinationOverview`, never `BackupDestination`. The e-mail destination (`GEOLOC_BACKUP_EMAIL_RECIPIENTS`, type `Email`, appended by `ConfiguredBackupDestinations`, never an `email://` entry) keeps `lastSentBackupId` in its status and sends the snapshots newer than it, the newest only when it is absent; it goes through `BackupEmailSender` (service closure on `mailer.default_transport`, socket timeout), never `MailerInterface`, and `MAILER_DSN` never reaches a log, message, view or status file. Operator docs: `docs/configuration.md#by-e-mail`. Real SFTP/S3 tests: `make test-backup-destinations` (group `backup-destinations`, skipped by `make test`). Operator docs: `docs/configuration.md#copies-outside-the-server`.

## Important Technical Details

### Live Components & Caching
- Maps use Symfony UX Live Components for real-time updates
- Geolocation data is cached to reduce API load, in the `geolocated_objects` pool on the filesystem adapter (APCu is not installed)
- Cache TTL matches refresh intervals
- Sandbox mode generates mock coordinates for testing

### Time Range System
- **Priority-based matching**: TimeRanges evaluated sequentially (first match wins)
- Supports multiple day specifier formats:
  - Day of week: `"Monday"`, `"Tuesday"`, etc.
  - Fixed date (MM-DD): `"05-01"` for May 1st
  - Full date (YYYY-MM-DD): `"2025-12-24"` for specific date
  - French holiday keywords: `"labor_day"`, `"easter_monday"`, `"bastille_day"`, etc.
- Special time keywords:
  - `"closed"`: Force closure (objects hidden)
  - `"open"`: Force opening 24/7
- Mobile holiday calculation: Easter-based holidays (Easter Monday, Ascension, Whit Monday) calculated using Computus algorithm
- Several time slots per rule: `"timeSlots": [{"startTime": "08:00", "endTime": "12:00"}, {"startTime": "14:00", "endTime": "18:00"}]` replaces `startTime`/`endTime`; slots cannot overlap or cross midnight, an invalid slot is skipped with a warning
- Outside time ranges, maps show default coordinates
- MapLive component (`src/Twig/Components/MapLive.php:97`) checks time ranges before fetching geolocation

### French Holiday Management System
- **FrenchHoliday enum** (`src/Enum/FrenchHoliday.php`): Backed enum with 11 French public holidays
  - Fixed holidays: New Year, Labor Day, Victory Day, Bastille Day, Assumption, All Saints, Armistice, Christmas
  - Mobile holidays: Easter Monday, Ascension, Whit Monday
  - Methods: `getKeyword()`, `isFixedDate()`, `getFixedMonthDay()`, `getName()`, `fromKeyword()`
- **FrenchHolidayCalculator service** (`src/Service/FrenchHolidayCalculator.php`):
  - Calculates exact date for any holiday in any year
  - Uses Meeus/Jones/Butcher Computus algorithm for Easter calculation
  - Internal caching for performance
  - Readonly service with dependency injection
- **DayMatcher value object** (`src/Model/DayMatcher.php`):
  - Polymorphic day matching with 4 types (DayMatcherType enum)
  - Factory method `fromString()` parses any format (weekday/date/keyword)
  - Method `matches(DatePoint, FrenchHolidayCalculator)` for date matching
  - Stringable for logging
- **TimeRange model** (`src/Model/TimeRange.php`):
  - Holds array of DayMatchers instead of raw day strings
  - Two-step evaluation: `appliesTo()` checks if day matches, `isOpen()` checks if time is allowed
  - Holds one or more `TimeSlot` objects; `isOpen()` is true when the time falls in one of them
  - Supports `"open"` and `"closed"` special keywords (rule-level `startTime` only, not inside a slot)
- **TimeRangeContainer** (`src/Model/TimeRangeContainer.php`):
  - Requires `FrenchHolidayCalculator` in constructor
  - Method `matches(DatePoint)` implements first-match-wins logic
  - Empty ranges = always open (backward compatibility)
- **MapConfigBuilder parsing** (`src/Service/MapConfigBuilder.php:102-117`):
  - `parseDayMatchers()` converts JSON days array to DayMatcher objects
  - Graceful error handling (logs warnings, skips invalid entries)
  - Injects FrenchHolidayCalculator into TimeRangeContainer

### External API Integration
- Flexible JSON path extraction for coordinates
- HTTP client with configurable query parameters
- Error handling for network/parsing failures
- Ngrok bypass headers for development testing

## File Structure Patterns

- **Controllers**: Single-action controllers using `__invoke()`
- **Models**: Immutable value objects with readonly properties
  - `src/Model/TimeRange.php` - Time range with day matchers
  - `src/Model/TimeSlot.php` - Start/end time pair
  - `src/Model/TimeRangeContainer.php` - Container with first-match-wins logic
  - `src/Model/DayMatcher.php` - Polymorphic day matching
  - `src/Model/DayMatcherType.php` - Enum for matcher types
  - `src/Model/MapConfig.php` - Map configuration container
  - `src/Model/Coordinates.php` - Latitude/longitude
  - `src/Model/GeolocatableObject.php` - Object with API fetching
- **Entities**: Doctrine ORM on SQLite, migrations in `src/Migrations/`
  - `src/Entity/MapDefinition.php` - Map, with ordered time rules and objects (deleted with the map)
  - `src/Entity/TimeRuleDefinition.php` - Time rule: position, days, `TimeRuleMode`, time slots
  - `src/Entity/GeolocatedObjectDefinition.php` - Geolocated object: position, URL, query parameters, coordinate paths, sandbox
  - `src/Repository/MapDefinitionRepository.php` - Fetch-join queries ordered by position
  - `src/Doctrine/` - SQLite: `SqliteConnectionSettingsMiddleware` sets `busy_timeout`, WAL and `secure_delete`; foreign keys on through DBAL's `EnableForeignKeys` (`config/services.yaml`), off while a `doctrine:migrations:*` command runs (console listener)
- **Commands**:
  - `src/Command/PrepareConfigurationSourceCommand.php` - `app:configuration-source:prepare`, prints the source for the entrypoint
  - `src/Command/ImportInitialMapConfigurationCommand.php` - `app:configuration:import-initial`, runs `InitialMapConfigurationImporter`
- **Services**: Readonly services with dependency injection
  - `src/Service/MapConfigBuilder.php` - Parses JSON config
  - `src/Service/FrenchHolidayCalculator.php` - Holiday date calculation
  - `src/Service/MapScheduleStateCalculator.php` - State, deciding rule and next change within one year, through `MapConfigBuilder::buildTimeRanges()` and `TimeRangeContainer`
  - `src/Service/InitialMapConfigurationImporter.php` - Initial import of `GEOLOC_OBJECTS` into an empty base
  - `src/Service/GeolocDataDirectory.php` - `GEOLOC_DATA_DIR` resolved to an absolute path, for database mode only
- **Enums**: Backed enums with methods
  - `src/Enum/FrenchHoliday.php` - French public holidays
  - `src/Enum/ConfigurationSource.php` - `json` / `database`
  - `src/Enum/TimeRuleMode.php` - Time slots, open all day, closed all day
  - `src/Enum/InitialImportOutcome.php` - Outcome of the initial import
- **Exceptions**: Custom exceptions for domain errors
  - `src/Exception/InvalidDayMatcherException.php` - Invalid day format
  - `src/Exception/InvalidTimeRangeException.php` - Invalid time range
  - `src/Exception/CoordinatesException.php` - Coordinate errors
  - `src/Exception/MapConfigNotFoundException.php` - Config not found
  - `src/Exception/InvalidConfigurationSourceException.php` - Unknown `GEOLOC_CONFIG_SOURCE` value
- **Twig Components**: Live components for interactive features
  - `src/Twig/Components/MapLive.php` - Real-time map updates

## Development Notes

- Uses Symfony 8.2 with PHP 8.6 strict typing
- FrankenPHP runtime for performance
- Leaflet maps via Symfony UX Map bundle
- Asset Mapper for frontend asset management
- No database required in `json` mode (default); `database` mode stores the configuration in a SQLite file, no database server
