# CLAUDE.md

Symfony app that shows geolocated objects on Leaflet maps, served by FrankenPHP in worker mode, embeddable as iframes. Versions are in `composer.json`. Operator documentation: `docs/installation.md` (install, variables, update), `docs/operations.md` (backups, key, security), `docs/administration.md` (`/admin` pages), `docs/configuration.md` (JSON format). Vocabulary of the interface and of the code: `docs/glossary.md`.

## Commands

- PHP is not installed locally: everything runs in Docker. `make up|down|build|logs|sh`, `make sf c="..."` (console), `make composer c="..."`, `make cc`, `make test c="..."`.
- `make test-backup-destinations` runs the real SFTP and S3 tests (group `backup-destinations`), which `make test` skips.
- `make test-js` runs the JavaScript tests with the host's node (the php image has none); CI runs them too.
- Console commands: `app:configuration:prepare-source`, `app:configuration:describe-geoloc-objects|import|export`, `app:backup:create|list|restore|send-to-destinations|check-schedule`, `app:encryption:generate-key`, `app:encryption:verify`, `app:setup:prepare-address`.
- In `database` mode the container starts without a key or a hash (not configured yet) and prints a one-time `/admin/setup` address that sets them. It refuses a malformed one, so run `app:encryption:generate-key` and `security:hash-password` with `--entrypoint php` (`docs/installation.md#install`).
- KeyManagement is experimental: run `app:encryption:verify` before and after any upgrade of `symfony/*`.

## Constraints

- Worker mode keeps state between requests, and the `json` storage mode is frozen until restart. `json` mode never builds the EntityManager, opens the base, reads the key file nor reads a database-only variable (`GEOLOC_DATA_DIR`, `GEOLOC_BACKUP_DESTINATIONS`). The key (variable, else `encryption.key` of the data directory) and the hash (variable, else the `administrator_password` table) are read at each call, never cached.
- Public routes are `stateless: true`: a session only exists under `/admin`, and an admin Live component is routed under `/admin` (`#[AsLiveComponent(route: ...)]`).
- `/admin` answers 404 unless the mode is `database`, a key is usable and a hash is recognized; without a key no map is served either. An admin test sets the mode and `ADMIN_PASSWORD_HASH`. Tests get their encryption key from `phpunit.dist.xml`.
- `/admin/setup` is the only `/admin` path open before configuration: 404 without the token of the last start, then 403 over HTTP. The token appears only in the start line (the data directory keeps its SHA-256, the gate turns it into a session proof before the router). The page writes the key file before the hash, and never replaces a key file.
- `/admin` over HTTP answers 403 before any session starts, and the session cookie is always `Secure`. Test clients speak HTTPS (`HttpsByDefaultKernelBrowser`): request an absolute `http://` URI to test HTTP.
- A public map stays open for months: a refresh always ends with an answer and schedules the next one, no error window ever shows, and a page of another version (`X-Geoloc-Map-Version`, or a refused checksum answered with a redirect to the map) reloads only once the map page answers.
- The `GEOLOC_OBJECTS` pivot format is the exchange format of every import and export. `PivotMapConfigurationValidator` checks it strictly and must never throw on bad data.
- Every import replaces all maps in one transaction and gives them new ids: the forms `Réglages` and `Règles horaires`, which find their map by name, send back the id of the map their page showed. A map is deleted with a DQL `DELETE` relying on `ON DELETE CASCADE`, never `remove()`, which would decrypt its objects. The `administrator_password` table is never exported, imported, backed up, restored nor touched by a map deletion.
- Every successful save calls `ConfigurationBackupRecorder::record()` once, after the commit; an import from `/admin`, a map deletion and a restore also call it once before the change. It never throws. A path under `backups/` comes only from an id that `ConfigurationBackupStore` parsed, never from a browser value.
- The e-mail and remote destinations, the synchronizer and the scheduler handler never throw. `GEOLOC_BACKUP_DESTINATIONS` and the mailer transport are reached through service closures only.
- No query parameter value, URL query string, DSN, credential or third-party exception message in a log, message or view. Object pages decrypt only the edited object.
- A command exits 1 when it refuses or fails and 0 when it did its job or had nothing to do; refusals and errors go to stderr. A command that needs the base calls `DatabaseModeRequirement::refuses()` first. An exception about a setting implements `ConfigurationErrorInterface`, which `prepare-source` prints on one line. At container start a configuration error stops the start (`prepare-source`), while a missing key or hash and an unreadable `GEOLOC_OBJECTS` do not (`describe-geoloc-objects`). Nothing imports `GEOLOC_OBJECTS` at start: an empty base proposes it on `/admin`. A `SUCCESS` returned after a failure carries a comment saying why.
- The entrypoint reads the storage mode from the stdout of `app:configuration:prepare-source`: nothing else may print there.

## Pitfalls

- The `$` of a password hash: single quotes in a `.env` file, `$$` in a Compose file.
- A changed environment variable needs `docker compose up -d`, not `restart`.
- Any `doctrine:migrations:*` command runs with foreign keys off, so a table rebuild cannot cascade-delete rows.
- A migration that rebuilds `map_definition` keeps its row of `sqlite_sequence`, as `Version20261214090000` does for the objects: an id given twice would let a stale page overwrite an import.
- A test that submits the login form clears the `cache.rate_limiter` pool (`RateLimiterCleanupTrait`).
