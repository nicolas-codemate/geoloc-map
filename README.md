# geoloc-map

[![CI](https://github.com/nicolas-codemate/geoloc-map/actions/workflows/ci.yml/badge.svg)](https://github.com/nicolas-codemate/geoloc-map/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/nicolas-codemate/geoloc-map/graph/badge.svg)](https://codecov.io/gh/nicolas-codemate/geoloc-map)

This project provides a simple and flexible way to geolocate multiple objects based on environment variable. Each object is associated with a specific source from which its geolocation data is retrieved.

## Features

- **Configurable Maps**: Define multiple maps with specific parameters (default latitude/longitude, zoom, etc.).
- **Interactive Objects**: Each object has its own interactive map displaying its geolocation data. Data is fetched from a specified URL.
- **Easy Integration**: The maps can be seamlessly embedded into other websites as iframes. You can also define the height of the iframe by passing `height` as a query parameter.
- **Auto-follow**: The map fits all the objects at each refresh, until the visitor moves or zooms the map. A `Recentrer` button then brings the follow back.
- **Sandbox mode**: Mock some random coordinate to test the module

## Use Case

This project is ideal for scenarios where you need to display geolocation data for multiple objects on individual maps, with the ability to integrate these maps into external web pages.

## Configuration

Geoloc-Map uses JSON configuration to define maps and their geolocatable objects. You can configure using either:

1. **External JSON file** (recommended) - `geoloc.json`
2. **Environment variable** - `GEOLOC_OBJECTS`

By default, the maps are read from `GEOLOC_OBJECTS` at each start. With `GEOLOC_CONFIG_SOURCE=database`, `GEOLOC_OBJECTS` is imported once into a SQLite base, and the maps are then read from the base. See [Configuration source](docs/administration.md#configuration-source).

**Quick example:**
```json
[
    {
        "mapName": "my_car",
        "default_latitude": 48.8575,
        "default_longitude": 2.3514,
        "default_zoom_level": 12,
        "refresh_interval": 5000,
        "custom_message": "Véhicule non disponible",
        "time_ranges": [
            {
                "days": ["bastille_day"],
                "startTime": "10:00",
                "endTime": "14:00"
            },
            {
                "days": ["french_holidays"],
                "startTime": "closed"
            },
            {
                "days": ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"],
                "startTime": "08:00",
                "endTime": "12:00"
            },
            {
                "days": ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"],
                "startTime": "14:00",
                "endTime": "18:00"
            },
            {
                "days": ["Saturday"],
                "startTime": "09:00",
                "endTime": "12:00"
            }
        ],
        "objects": [
            {
                "name": "Mon super véhicule",
                "url": "https://my_jeedom_domain.com/core/api/jeeApi.php",
                "query_params": {
                    "apikey": "**JEEDOM_API_KEY**",
                    "method": "get",
                    "plugin": "jMQTT",
                    "type": "cmd",
                    "id": "[779,780]"
                },
                "latitude_json_path": "779",
                "longitude_json_path": "780"
            }
        ]
    }
]
```

Access your map at: `https://your-domain.com/my_car`

**📖 For complete configuration options, examples, and best practices, see:**
- **[Configuration Guide](docs/configuration.md)** - Format of the maps and the `json` source
- **[Administration Guide](docs/administration.md)** - `database` mode, administration, backups
- **[geoloc.example.json](geoloc.example.json)** - Template with examples

## Production Deployment

### Option A: Using Pre-built DockerHub Image (Recommended)

The easiest way to deploy in production is using our pre-built Docker image.

**⚠️ First, create persistent volumes for Let's Encrypt certificates:**
```bash
docker volume create caddy_data
docker volume create caddy_config
```

Then deploy the container:

**With inline JSON configuration:**
```bash
docker run -d \
  --name geoloc-map \
  -p 80:80 \
  -p 443:443 \
  -v caddy_data:/data \
  -v caddy_config:/config \
  -e SERVER_NAME="your-domain.example.com" \
  -e APP_SECRET="$(openssl rand -hex 32)" \
  -e GEOLOC_OBJECTS='[{"mapName":"example","default_latitude":48.8575,"default_longitude":2.3514,"default_zoom_level":12,"refresh_interval":5000,"objects":[{"name":"Test Object","enable_sandbox":true}]}]' \
  nicolascodemate/geoloc-map:latest
```

**With external JSON file (Recommended):**
```bash
# First, create your geoloc.json file, then:
docker run -d \
  --name geoloc-map \
  -p 80:80 \
  -p 443:443 \
  -v caddy_data:/data \
  -v caddy_config:/config \
  -v $(pwd)/geoloc.json:/app/geoloc.json:ro \
  -e SERVER_NAME="your-domain.example.com" \
  -e APP_SECRET="$(openssl rand -hex 32)" \
  -e GEOLOC_OBJECTS="/app/geoloc.json" \
  nicolascodemate/geoloc-map:latest
```

**With the configuration stored in a SQLite base:**
```bash
docker run -d \
  --name geoloc-map \
  -p 80:80 \
  -p 443:443 \
  -v caddy_data:/data \
  -v caddy_config:/config \
  -v geoloc_data:/app/var/data \
  -v $(pwd)/geoloc.json:/app/geoloc.json:ro \
  -e SERVER_NAME="your-domain.example.com" \
  -e APP_SECRET="$(openssl rand -hex 32)" \
  -e GEOLOC_CONFIG_SOURCE=database \
  -e GEOLOC_ENCRYPTION_KEY="your-generated-key" \
  -e GEOLOC_OBJECTS="/app/geoloc.json" \
  nicolascodemate/geoloc-map:latest
```

The base stores the query parameters of the objects encrypted with `GEOLOC_ENCRYPTION_KEY`. Generate the key once, keep a copy outside the server, and do not change it afterwards:

```bash
docker run --rm --entrypoint php nicolascodemate/geoloc-map:latest bin/console app:encryption-key:generate
```

At the first start, the maps of `GEOLOC_OBJECTS` are imported into the base. At the next starts, the base already holds maps, so `GEOLOC_OBJECTS` is ignored. To load another file afterwards, or to get the configuration back as a `GEOLOC_OBJECTS` file, use the export and the import of the administration or of the console (see [Export and import](docs/administration.md#export-and-import)). Keep the `-v geoloc_data:/app/var/data` volume: without it, the base and the snapshots of the configuration are stored in the anonymous volume of `/app/var`, they are lost when the container is replaced, and the import runs again from `GEOLOC_OBJECTS`. Deleting the volume deletes the snapshots too. See [Configuration source](docs/administration.md#configuration-source).

**Required Environment Variables:**
- `SERVER_NAME`: Your domain name or `:80` for HTTP-only
- `APP_SECRET`: Generate with `openssl rand -hex 32`
- `GEOLOC_OBJECTS`: JSON configuration string **OR** path to json file

**Optional:**
- `CADDY_SERVER_EXTRA_DIRECTIVES`: For custom SSL certificates
- `GEOLOC_CONFIG_SOURCE`: `json` (default) reads `GEOLOC_OBJECTS` at each start; `database` imports `GEOLOC_OBJECTS` once into a SQLite base and then reads the maps from the base. Any other value stops the container at startup.
- `GEOLOC_DATA_DIR`: Directory of the SQLite base, `var/data` by default (`/app/var/data` in the image). Keep it under `/app/var` and mount the volume on it.
- `GEOLOC_ENCRYPTION_KEY`: Required with `GEOLOC_CONFIG_SOURCE=database`, ignored in `json` mode. Key that encrypts the query parameters stored in the base; a missing or malformed key stops the container at startup. See [Encryption key](docs/administration.md#encryption-key).
- `ADMIN_PASSWORD_HASH`: Hash of the administrator password, read with `GEOLOC_CONFIG_SOURCE=database` only. Empty (default): every path under `/admin` answers 404. A malformed hash stops the container at startup. Generate it with `bin/console security:hash-password`, and wrap it in single quotes (`-e ADMIN_PASSWORD_HASH='$2y$13$...'`), because each `$` would be read as a variable. See [Administration](docs/administration.md#administration).
- `TRUSTED_PROXIES`: Only behind a reverse proxy: the IP address of the proxy, or `PRIVATE_SUBNETS`. Empty by default. See [Behind a reverse proxy](docs/administration.md#behind-a-reverse-proxy).
- `GEOLOC_BACKUP_RETENTION_COUNT`: Read with `GEOLOC_CONFIG_SOURCE=database` only. Number of encrypted snapshots of the configuration kept in `backups/` of the data directory, `30` by default, minimum `2`; another value stops the container at startup. A snapshot is written after each change, and can be restored from the administration or with `bin/console app:backup:restore`. See [Backups](docs/administration.md#backups).
- `GEOLOC_BACKUP_SCHEDULE`: Read by the optional `scheduler` service only, which writes a snapshot of the configuration once a day. Cron expression in Europe/Paris time, `0 3 * * *` by default; another value stops that service, never the website. See [Scheduled backups](docs/administration.md#scheduled-backups).
- `GEOLOC_BACKUP_DESTINATIONS`: Read with `GEOLOC_CONFIG_SOURCE=database` only. SFTP servers or S3-compatible storages that receive a copy of each encrypted snapshot, as URLs separated by spaces, such as `sftp://user:password@backup.example.com:22/backups/geoloc-map?host_fingerprint=SHA256:…` or `s3://access-key-id:secret@bucket/prefix?region=eu-west-3`. Empty (default): nothing is sent. An entry that cannot be read stops the container at startup; a destination that cannot be reached never does, and shows on the `Sauvegardes` page. Wrap the value in single quotes (`-e GEOLOC_BACKUP_DESTINATIONS='sftp://…'`). See [Copies outside the server](docs/administration.md#copies-outside-the-server).
- `GEOLOC_BACKUP_EMAIL_RECIPIENTS`: Read with `GEOLOC_CONFIG_SOURCE=database` only. Addresses that receive each new encrypted snapshot by e-mail, one e-mail per snapshot with the file attached, separated by spaces, commas or line breaks, such as `admin@example.com backup@example.com`. Empty (default): nothing is sent. Needs `GEOLOC_BACKUP_EMAIL_SENDER` and `MAILER_DSN`: an invalid value, or a `MAILER_DSN` that sends nothing, stops the container at startup; a mail server that cannot be reached never does, and shows on the `Sauvegardes` page. See [By e-mail](docs/administration.md#by-e-mail).
- `GEOLOC_BACKUP_EMAIL_SENDER`: Required when `GEOLOC_BACKUP_EMAIL_RECIPIENTS` is set, ignored otherwise. The address the backup e-mails are sent from, such as `geoloc-map@example.com`, a bare address that the mail server accepts.
- `MAILER_DSN`: Required when `GEOLOC_BACKUP_EMAIL_RECIPIENTS` is set, ignored otherwise. The mail server, such as `smtp://user:password@smtp.example.com:587`, with the reserved characters of the user name and the password percent-encoded. The default, `null://null`, sends nothing and is refused when recipients are set. Wrap the value in single quotes.

**Configuration Examples:**
- `geoloc.example.json`: Template file with examples
- [Configuration Guide](docs/configuration.md): Format of the maps and the `json` source
- [Administration Guide](docs/administration.md): `database` mode, administration, backups

### Docker Desktop Quick Setup

**⚠️ First, create volumes for certificate persistence:**
Go to **Volumes** → Create two volumes: `caddy_data` and `caddy_config`

Then deploy the container:

1. Open Docker Desktop
2. Go to **Images** → Search for `nicolascodemate/geoloc-map`
3. Click **Run** → **Optional settings**
4. **Port mappings**: Add `80:80` and `443:443`
5. **Volumes**:
   - Host path: `caddy_data` → Container path: `/data`
   - Host path: `caddy_config` → Container path: `/config`
   - With `GEOLOC_CONFIG_SOURCE=database`, also: Host path: `geoloc_data` → Container path: `/app/var/data`
6. **Environment variables**:
   ```
   SERVER_NAME=localhost
   APP_SECRET=your-generated-secret-32-chars
   GEOLOC_OBJECTS=your-json-config
   ```
7. **Run** the container
8. Access your maps at: `http://localhost/{mapName}`

### Portainer Quick Setup

**⚠️ First, create volumes for certificate persistence:**
Go to **Volumes** → **Add volume**:
- Name: `caddy_data` → Create
- Name: `caddy_config` → Create

Then create the container:

1. Go to **Containers** → **Add container**
2. **Image**: `nicolascodemate/geoloc-map:latest`
3. **Network ports**:
   - `80:80/tcp`
   - `443:443/tcp`
4. **Environment variables** (see [Configuration Guide](docs/configuration.md) for GEOLOC_OBJECTS format):
   ```
   SERVER_NAME=your-domain.example.com
   APP_SECRET=your-generated-secret
   GEOLOC_OBJECTS=[{"mapName":"demo","default_latitude":48.8575,...}]
   ```
5. **Volumes** (required for certificate persistence):
   - `caddy_data:/data`
   - `caddy_config:/config`

   With `GEOLOC_CONFIG_SOURCE=database` (keeps the SQLite base when the container is replaced):
   - `geoloc_data:/app/var/data`

   Optional (if using custom certificates):
   - `/host/path/to/certs:/etc/caddy/certs:ro`
6. **Deploy the container**

### Option B: Build from Source

For customization or development.

**⚠️ First, create persistent volumes:**
```bash
docker volume create caddy_data
docker volume create caddy_config
```

Then build and deploy:

```bash
docker compose -f compose.yaml -f compose.prod.yaml build --pull --no-cache
SERVER_NAME=your-domain-name.example.com \
docker compose -f compose.yaml -f compose.prod.yaml up --wait
```

### Custom SSL Certificates

Mount your certificates and configure Caddy:

```bash
docker run -d \
  --name geoloc-map \
  -p 80:80 -p 443:443 \
  -v /path/to/your/certs:/etc/caddy/certs:ro \
  -e SERVER_NAME="your-domain.example.com" \
  -e APP_SECRET="your-secure-secret" \
  -e GEOLOC_OBJECTS='your-json-config' \
  -e CADDY_SERVER_EXTRA_DIRECTIVES="tls /etc/caddy/certs/cert.crt /etc/caddy/certs/key.key" \
  nicolascodemate/geoloc-map:latest
```

### Configuration Details:

* `mapName`: The name of the map, which also serves as the URI of the iframe. For example, my_car will be accessible at https://mydomain.com/my_car.
* `default_latitude`: The default latitude for the map when no object is visible.
* `default_longitude`: The default longitude for the map when no object is visible.
* `default_zoom_level`: The default zoom level for the map when no object is visible.
* `refresh_interval`: The interval (in milliseconds) at which the map will refresh to fetch new geolocation data.
* Optional `time_ranges`: An array of time ranges with priority-based matching (first match wins).
    * If omitted, objects will always be visible (24/7).
    * Outside the specified time ranges, the map will display the default latitude and longitude with a message indicating no geolocatable objects.
    * **Priority System**: Time ranges are evaluated in order. The first rule that matches the current date/time determines visibility. Place more restrictive rules (holidays) before general rules (weekdays).
    * Each time range includes:
        * `days`: An array of day specifiers. Supported formats:
            * **Day of week**: `"Monday"`, `"Tuesday"`, etc.
            * **Fixed date** (MM-DD): `"05-01"` for May 1st (any year)
            * **Full date** (YYYY-MM-DD): `"2025-12-24"` for a specific date
            * **All French holidays**: `"french_holidays"` for all 11 French public holidays at once
            * **Individual French holiday keywords**: `"labor_day"`, `"easter_monday"`, `"bastille_day"`, etc. (see list below)
        * `startTime`: The start time in HH:MM format (e.g., `"08:00"`), or special keywords:
            * `"closed"`: Force closure (objects hidden)
            * `"open"`: Force opening (objects shown 24/7)
        * `endTime`: The end time in HH:MM format (e.g., `"18:00"`). Ignored if `startTime` is `"closed"` or `"open"`.
        * `timeSlots`: An array of time slots, used instead of `startTime` and `endTime` when the same days have several opening periods. Each slot has a `startTime` and an `endTime` in HH:MM format. The rule is open when the current time is in one of its slots (bounds included).
            * Slots cannot overlap, and a slot cannot cross midnight. Two slots that share a bound, such as `"08:00"-"12:00"` and `"12:00"-"14:00"`, overlap.
            * An invalid or overlapping slot is skipped with a warning in the logs. If no valid slot is left, the whole rule is skipped.
            * If `timeSlots` is set together with `startTime` or `endTime`, only `timeSlots` is used. `"open"` and `"closed"` are not valid in a slot.
    * **French Holiday Keywords** (automatically calculated):
        * `new_year` - January 1st
        * `easter_monday` - Monday after Easter (mobile date)
        * `labor_day` - May 1st
        * `victory_day` - May 8th (Victory in Europe Day)
        * `ascension` - 39 days after Easter (mobile date)
        * `whit_monday` - 50 days after Easter (mobile date)
        * `bastille_day` - July 14th
        * `assumption` - August 15th
        * `all_saints` - November 1st
        * `armistice` - November 11th
        * `christmas` - December 25th
    * **Example Configuration**:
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
        In this example (evaluated in order, first match wins):
        1. Bastille Day and Assumption: open 10am-2pm (exception to general holiday closure)
        2. All other French holidays: completely closed
        3. December 24, 2025: open 8am-12pm (special Christmas Eve hours)
        4. Weekdays: open 8am-12pm and 2pm-6pm (closed at lunch time)
        5. Weekends: closed
* Optional `custom_message`: A custom message to display when no geolocation data is available (outside time ranges or when objects cannot be fetched). Default: `"Aucune donnée de géolocalisation"`.
    * **Example**: `"Service momentanément indisponible"` or `"Véhicule non disponible"`
* `objects`: An array of objects to display on the map:
    * `name`: The name of the object.
    * `url`: The URL to retrieve the geolocation data for the object.
    * `query_params`: The query parameters to include in the request.
    * `latitude_json_path`: Where to find the latitude in the response: a top-level key, or keys separated by dots (e.g. `lat`, `data.latitude`, `positions.0.lat`). A number selects an item of a list. Filters and wildcards are not supported.
    * `longitude_json_path`: Where to find the longitude in the response, with the same notation.
    * `enable_sandbox`: set to true and omit all other param except name to enable a sandbox mode. It will generate some random coordinate.

## Installation

On Linux, the following CLI commands are based on a recent Ubuntu release. Please adjust them as needed for your specific distribution.

### Prerequisites
- A Linux server (Ubuntu 20.04 or later is recommended)
- A user with sudo privileges
- Docker and Docker Compose installed
- Git installed

Follow the steps below to install the necessary dependencies, or skip to the [Start the Application](#Start-the-Application) section if you already have them installed.

1. Update the package manager

```bash
sudo apt update
```
2. Install GIT

```bash
sudo apt install git
```
3. Clone the repository in wanted directory

```bash
git clone https://github.com/nicolas-codemate/geoloc-map.git
```

4. [Install Docker and Docker Compose](https://docs.docker.com/engine/install/ubuntu/#install-using-the-repository)

```bash
# Add Docker's official GPG key:
sudo apt-get update
sudo apt-get install ca-certificates curl
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc

# Add the repository to Apt sources:
echo \
  "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu \
  $(. /etc/os-release && echo "${UBUNTU_CODENAME:-$VERSION_CODENAME}") stable" | \
  sudo tee /etc/apt/sources.list.d/docker.list > /dev/null
sudo apt-get update
```

Install Docker Engine, CLI, and Containerd:

```bash
sudo apt-get install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
```

5. Allow your user to run Docker commands without sudo

```bash
sudo groupadd docker
sudo usermod -aG docker $USER
```

6. Log out and log back in to apply the group changes.

You can verify everything is working by running:

```bash
docker run hello-world
```

### Start the Application

1. Navigate to the cloned repository directory:

```bash
cd geoloc-map
```

2. Build the Docker images:

```bash
docker compose -f compose.yaml -f compose.prod.yaml build --pull --no-cache
```

3. Create a `.env.prod.local` file in the root of your project with the following content:
```env
APP_SECRET=AnyRandomStringToSecureYourApp
GEOLOC_OBJECTS='[...]' # Replace with your actual JSON configuration
```

4. Start the application:

```bash
SERVER_NAME=your-domain-name.example.com \
docker compose -f compose.yaml -f compose.prod.yaml up --wait           
```

By default, the application uses Let's Encrypt to automatically generate a TLS certificate for your domain. To disable HTTPS, set `SERVER_NAME` to `:80` instead of your domain name.
If your server is behind a firewall, ensure that ports 80 and 443 are open to allow incoming traffic for successful TLS certificate generation with Let's Encrypt.

**⚠️ Important**: To avoid hitting Let's Encrypt rate limits, create persistent volumes before your first deployment:
```bash
docker volume create caddy_data
docker volume create caddy_config
```
This ensures certificates persist across container restarts. See [docs/letsencrypt.md](docs/letsencrypt.md) for detailed information.

### Use your own TLS certificates

Put your TLS certificates in the `frankenphp/certs`
And run

```bash
SERVER_NAME=your-domain-name.example.com:443 \
CADDY_SERVER_EXTRA_DIRECTIVES="tls /etc/caddy/certs/your_custom_public_certificate.crt /etc/caddy/certs/your_custom_private_certificate.key" \
docker compose -f compose.yaml -f compose.prod.yaml up --wait
```
