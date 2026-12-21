# geoloc-map

[![CI](https://github.com/nicolas-codemate/geoloc-map/actions/workflows/ci.yml/badge.svg)](https://github.com/nicolas-codemate/geoloc-map/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/nicolas-codemate/geoloc-map/graph/badge.svg)](https://codecov.io/gh/nicolas-codemate/geoloc-map)

geoloc-map shows the position of geolocated objects, such as vehicles, on maps that other websites embed as iframes. Each map has its own address, and reads the position of each object from an HTTP API at a regular interval.

- **Several maps**: each map has its own address (`https://carte.example.com/my_car`), default center, zoom level and refresh interval. `?height=400` sets the height of the map in an iframe.
- **Any JSON API**: each object names the URL of its source, the query parameters and where the coordinates are in the response.
- **Opening hours**: time rules show the objects on some days and hours only, French public holidays included. Outside them, the map shows a custom message.
- **Outages**: when a source fails, the map keeps the last known position for a set duration.
- **Auto-follow**: the map fits all the objects at each refresh, until the visitor moves or zooms the map. A `Recentrer` button then brings the follow back.
- **Sandbox mode**: random positions, to try a map without a real source.
- **Administration** (optional): the maps are edited in the browser under `/admin`, the API keys are stored encrypted, and each change is saved as a backup that can be sent to SFTP, S3 or by e-mail.

## Quick install

On a server with Docker Compose, a domain name that points to it, and the ports 80 and 443 open. The [Installation guide](docs/installation.md#install) explains each step, the install from Portainer, and the install with the key and the password hash set in variables.

1. Download the two files and generate the secret of the application:

   ```bash
   mkdir geoloc-map && cd geoloc-map
   curl -fsSLO https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/deploy/compose.yaml
   curl -fsSLO https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/deploy/.env.example
   cp .env.example .env && chmod 600 .env && mkdir config

   openssl rand -hex 32
   ```

2. Fill `.env`. `GEOLOC_MAP_VERSION` is the value of `.env.example`, such as `1.1.0`:

   ```bash
   GEOLOC_MAP_VERSION=1.1.0
   SERVER_NAME=carte.example.com
   APP_SECRET=the-64-characters-printed-by-openssl
   GEOLOC_CONFIG_STORAGE=database
   ```

3. Start it, then read the one-time setup address in the logs:

   ```bash
   docker compose up -d
   docker compose logs php | grep "Setup address" | tail -n 1
   ```

4. Open the address in a browser: the page generates the encryption key, which you copy outside the server, and asks the administrator password. It then opens the administration (see [The setup address](docs/installation.md#the-setup-address)).

Without administration, the maps come from a JSON file: put it in `config/geoloc.json`, and set `GEOLOC_CONFIG_STORAGE=json` and `GEOLOC_OBJECTS=/etc/geoloc-map/geoloc.json` instead (see [Without administration](docs/installation.md#without-administration)). Every variable is described in [Environment variables](docs/installation.md#environment-variables).

**Docker Desktop**: use the same folder and the same two files, then run `docker compose up -d` in a terminal. With `SERVER_NAME=localhost`, the browser warns about the certificate (see [HTTPS](docs/installation.md#https)).

**Portainer**: create a stack, paste `compose.yaml` in its editor, replace `env_file: .env` with `env_file: stack.env` in both services, and add the variables of step 2 under `Environment variables`. The setup address is in the logs of the `php` container (see [With Portainer](docs/installation.md#with-portainer)).

## Documentation

- [Installation guide](docs/installation.md): install, environment variables, HTTPS, update, move from an older installation.
- [Operations guide](docs/operations.md): logs, encryption key, backups, security.
- [Administration guide](docs/administration.md): the pages under `/admin`.
- [Configuration guide](docs/configuration.md): the format of the maps, the `json` mode and the rules of the import.
- [Glossary](docs/glossary.md): the terms of the interface and of the code.
- [Development guide](docs/development.md): run the code from a clone, tests, Xdebug, build the image.
- [geoloc.example.json](geoloc.example.json): maps to start from.

## License

See [LICENSE](LICENSE).
