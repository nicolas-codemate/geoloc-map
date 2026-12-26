# Installation and update

This guide installs geoloc-map on a server from the published Docker image, then keeps it up to date. Two files are enough: `compose.yaml` and `.env`, in a folder of the server. No clone of the repository and no build are needed.

- [Requirements](#requirements) and [Install](#install): a new installation with the administration under `/admin`, with `docker compose` or Portainer. The key and the password are set in the browser, from the [setup address](#the-setup-address) of the logs, or in variables.
- [Without administration](#without-administration): the maps served from a JSON file.
- [Environment variables](#environment-variables): every variable, in one table, [the "$" in the hash](#the--in-the-hash), and [`GEOLOC_OBJECTS` as inline JSON](#geoloc_objects-as-inline-json), in `.env` or in a Portainer stack.
- [The `config` folder](#the-config-folder), [HTTPS](#https) and the optional [scheduled backups service](#scheduled-backups-service).
- [Configuration storage mode](#configuration-storage-mode): what happens at each start in `database` mode, where the key and the hash are read, the state [not configured yet](#not-configured-yet), and the [import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects).
- [Migrate a json deployment](#migrate-a-json-deployment) and [Roll back](#roll-back).
- [Update](#update): change the version, also for [a single container in Portainer](#update-a-single-container-in-portainer), read the [changes since 1.0.0 in `json` mode](#changes-since-100-in-json-mode), and [move from `compose.prod.yaml`](#move-from-composeprodyaml).
- [Troubleshooting](#troubleshooting).

The backups, the encryption key and the security settings are in the [Operations guide](operations.md), the pages under `/admin` in the [Administration guide](administration.md), and the format of the maps in the [Configuration guide](configuration.md).

## Requirements

- Docker Engine with the Compose plugin: `docker compose version` must answer. See [Install Docker Engine](https://docs.docker.com/engine/install/).
- A domain name whose DNS `A` record (and `AAAA` record, with IPv6) points to the server, such as `carte.example.com.  IN  A  203.0.113.10`. Let's Encrypt does not issue a certificate for a bare IP address.
- The ports 80 and 443 of the server open to the Internet: Let's Encrypt checks the domain through them, and the site answers on them.

## Install

This installation runs in `database` mode, with the administration under `/admin`: the maps are created and edited in the browser. To serve the maps from a JSON file instead, see [Without administration](#without-administration).

Choose one of three ways:

- [With `docker compose`](#with-docker-compose): on a server where you run commands. The encryption key and the password are set in the browser.
- [With Portainer](#with-portainer): from the web interface of Portainer, without a terminal. The encryption key and the password are set in the browser.
- [With the key and the hash in variables](#with-the-key-and-the-hash-in-variables): commands generate the key and the hash of the password, and `.env` holds them, for an installation whose secrets are managed outside the application.

In the first two ways, the container starts [not configured yet](#not-configured-yet) and writes a one-time setup address in its logs. The page at this address generates the encryption key, writes it to the key file of the data volume, and asks the administrator password (see [The setup address](#the-setup-address)).

### With `docker compose`

1. Create a folder, download the two files, and generate the secret of the application:

   ```bash
   mkdir geoloc-map && cd geoloc-map
   curl -fsSLO https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/deploy/compose.yaml
   curl -fsSLO https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/deploy/.env.example
   cp .env.example .env
   chmod 600 .env
   mkdir config
   openssl rand -hex 32
   ```

2. Fill `.env`. `GEOLOC_MAP_VERSION` is the value of `.env.example`, such as `2.0.0`:

   ```bash
   GEOLOC_MAP_VERSION=2.0.0
   SERVER_NAME=carte.example.com
   APP_SECRET=the-64-characters-printed-by-openssl
   GEOLOC_CONFIG_STORAGE=database
   ```

   The other lines of `.env` are optional and commented out. Each one is described in [Environment variables](#environment-variables).

3. Start the containers, then read the setup address in the logs:

   ```bash
   docker compose up -d
   docker compose logs php | grep "Setup address" | tail -n 1
   ```

   The line reads `Setup address, valid until the next start: https://carte.example.com/admin/setup?token=...`. Each start writes a new address, and the previous ones stop working: use the last line. Caddy obtains the certificate of the domain at this first start (see [HTTPS](#https)).

4. Open the address in a browser. The page shows the generated encryption key: copy it outside the server, in a password manager for example, with `Copier la clé` or `Télécharger la clé`, and check `J'ai copié la clé en lieu sûr`. Without this copy, the backups sent out of the server cannot be decrypted after the loss of the data volume (see [Encryption key](operations.md#encryption-key)). Then type the administrator password twice, 12 characters at least, and press `Enregistrer la configuration`.

   The page then opens `Cartes`, logged in, which offers to create the first map. A map answers at `https://carte.example.com/<name of the map>`. The setup address now answers 404: the next logins go through `https://carte.example.com/admin/login`. The page is described in [Setup page](administration.md#setup-page).

### With Portainer

1. Create a stack (`Stacks`, then `Add stack`), and paste this stack in the `Web editor`. It is [`compose.yaml`](https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/deploy/compose.yaml) without the `scheduler` service and the `./config` folder, and with `env_file: stack.env`: Portainer saves the variables of the stack in a file named `stack.env`.

   ```yaml
   services:
     php:
       image: nicolascodemate/geoloc-map:${GEOLOC_MAP_VERSION:?Set GEOLOC_MAP_VERSION}
       restart: unless-stopped
       env_file: stack.env
       volumes:
         - caddy_data:/data
         - caddy_config:/config
         - geoloc_data:/app/var/data
       ports:
         - "80:80"
         - "443:443"
         - "443:443/udp"

   volumes:
     caddy_data:
     caddy_config:
     geoloc_data:
   ```

   Keep the line `- geoloc_data:/app/var/data`. The named volume `geoloc_data` holds the base, the backups, and the key file that the setup page writes: without it, the next update of the image loses them, and each start logs `is not a mount point` (see [Data directory](#data-directory)). For the scheduled backups, add the `scheduler` service of `compose.yaml` with the same `env_file: stack.env`, without its `profiles` line and its `./config` line (see [Scheduled backups service](#scheduled-backups-service)).

2. Add these variables under `Environment variables`. `APP_SECRET` is a random value, such as 64 hexadecimal characters from a password manager or from `openssl rand -hex 32`:

   | Name | Value |
   |------|-------|
   | `GEOLOC_MAP_VERSION` | The value of `GEOLOC_MAP_VERSION` in [`.env.example`](https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/deploy/.env.example), such as `2.0.0` |
   | `SERVER_NAME` | The domain name of the site, such as `carte.example.com` |
   | `APP_SECRET` | The random value |
   | `GEOLOC_CONFIG_STORAGE` | `database` |

   The other variables are optional, and described in [Environment variables](#environment-variables).

3. Press `Deploy the stack`. Then open the logs of the `php` container: in `Containers`, the container named after the stack, such as `geoloc-map-php-1`, then `Logs`. Type `Setup address` in the search field of the logs, and use the last line: each start writes a new address, and the previous ones stop working.

4. Open the address in a browser, and fill the page as in step 4 of [With `docker compose`](#with-docker-compose).

### With the key and the hash in variables

The key and the hash are generated before the first start and set in `.env`. The container starts configured, so it writes no setup address.

1. Create a folder, download the two files, and generate the three secrets. `<version>` is the value of `GEOLOC_MAP_VERSION` in `.env.example`, such as `2.0.0`:

   ```bash
   mkdir geoloc-map && cd geoloc-map
   curl -fsSLO https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/deploy/compose.yaml
   curl -fsSLO https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/deploy/.env.example
   cp .env.example .env
   chmod 600 .env
   mkdir config

   # The encryption key of the base: 43 characters
   docker run --rm --entrypoint php nicolascodemate/geoloc-map:<version> bin/console app:encryption:generate-key

   # The hash of the administrator password: the command asks for the password
   docker run --rm -it --entrypoint php nicolascodemate/geoloc-map:<version> bin/console security:hash-password

   # The secret of the application
   openssl rand -hex 32
   ```

   The two first commands run without the container entrypoint, which would run the startup steps of the application first (see [Startup in `database` mode](#startup-in-database-mode)). Keep a copy of the key outside the server, in a password manager for example: without it, the API keys stored in the base are lost (see [Encryption key](operations.md#encryption-key)).

2. Fill `.env`. The hash goes between single quotes (see [The "$" in the hash](#the--in-the-hash)):

   ```bash
   GEOLOC_MAP_VERSION=2.0.0
   SERVER_NAME=carte.example.com
   APP_SECRET=the-64-characters-printed-by-openssl
   GEOLOC_CONFIG_STORAGE=database
   GEOLOC_ENCRYPTION_KEY=the-43-characters-of-the-generated-key
   ADMIN_PASSWORD_HASH='$2y$13$the-rest-of-the-printed-hash'
   ```

   The other lines of `.env` are optional and commented out. Each one is described in [Environment variables](#environment-variables). The key can be written to a file of the data volume instead of `.env` (see [Key file](operations.md#key-file)).

3. Start the containers, then read the line of the logs about `GEOLOC_OBJECTS`:

   ```bash
   docker compose up -d
   docker compose logs php | grep "GEOLOC_OBJECTS"
   ```

   Without `GEOLOC_OBJECTS`, the base starts empty and the logs show `GEOLOC_OBJECTS holds no map to import.` Caddy obtains the certificate of the domain at this first start (see [HTTPS](#https)).

   Open `https://carte.example.com/admin/login` and enter the password. The page `Cartes` offers to create the first map. A map answers at `https://carte.example.com/<name of the map>`.

### After the install

Restrict `/admin` to your network if it does not need to be public (see [Restrict /admin to an internal network](operations.md#restrict-admin-to-an-internal-network)), and send the backups out of the server (see [Copies outside the server](operations.md#copies-outside-the-server)).

To start from maps that already exist in a JSON file, put the file in `config/geoloc.json` and add `GEOLOC_OBJECTS=/etc/geoloc-map/geoloc.json` to `.env`, then run `docker compose up -d`. In a Portainer stack, which has no `config` folder, set `GEOLOC_OBJECTS` to the JSON itself (see [`GEOLOC_OBJECTS` as inline JSON](#geoloc_objects-as-inline-json)). No start imports these maps: while the base holds no map, the page `Cartes`, opened after each login and after the setup page, proposes their import, with a preview (see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)).

`docker compose down` stops the containers and keeps the volumes. Never run `docker compose down -v` on a server you keep: it deletes the base, the backups, the key file and the certificates (see [Back up the server files](operations.md#back-up-the-server-files)).

### The setup address

In `database` mode, while the installation is [not configured yet](#not-configured-yet), each start of the `php` service ends its startup steps with two lines like these:

```
Setup address, valid until the next start: https://carte.example.com/admin/setup?token=3vJ1q0bS0kq3...
Open it in a browser: the setup page generates the encryption key and asks the administrator password.
```

The second line says what the page asks: the key and the password, the password only when the key file holds a key, the key only when a hash is set. A key in `GEOLOC_ENCRYPTION_KEY` without a hash writes no address: the administration stays disabled (see [Not configured yet](#not-configured-yet)). When the data volume already holds encrypted data, in the base or in `backups/`, the page asks the key this data was encrypted with instead of generating one (see [Setup page](administration.md#setup-page)). When the key file `encryption.key` exists but holds no usable key (it cannot be read, its content is not a key, or it is a link to a missing file), the line says so instead: the page never replaces this file and saves nothing until it is fixed or removed.

- The address works until the setup is saved, or until the next start. Each start writes a new address and the previous ones stop working: use the last line of the logs. The `scheduler` service and the one-off containers that run a console command never write one.
- The address takes the host and the port of the first address of `SERVER_NAME`. When the browser reaches the site at another address, change them in the address: with `HTTPS_PORT=8443`, add `:8443` after the host; behind a reverse proxy, use the public domain of the site. When `SERVER_NAME` names no host, such as `:80`, the address holds `YOUR-DOMAIN` and a third line asks to replace it.
- The page needs HTTPS. A valid address that reaches the application over HTTP answers 403 with the page `Adresse de configuration désactivée`, and stops working: the token travelled in clear. The page and its log line say to serve the site over HTTPS, and to set `TRUSTED_PROXIES` behind a reverse proxy that handles HTTPS (see [Behind a reverse proxy](operations.md#behind-a-reverse-proxy)), then restart the container to get a new address. Without `TRUSTED_PROXIES`, every new address is disabled the same way.
- Without the token, with the token of an earlier start, or once the setup is saved, `/admin/setup` answers 404 like an unknown page.
- The restriction of `/admin` to an internal network applies to `/admin/setup` too (see [Restrict /admin to an internal network](operations.md#restrict-admin-to-an-internal-network)): open the address from that network, or add the restriction after the setup.
- The token appears in the start line only: Caddy writes `token=REDACTED` in its access log, in the address of the request, in the address of its redirect to HTTPS and in the `Referer` header, and the page drops the token from the address bar as soon as it opens. The page `Adresse de configuration désactivée` sends no `Referer` at all. A reverse proxy in front of the container can log the whole address, though. Until the setup is saved, whoever reads these logs, or the logs of the container, can open the page: keep them private.
- The page writes the key to the key file `encryption.key` of the data volume (see [Key file](operations.md#key-file)), then the hash in the table `administrator_password` of the base. The application leaves the state not configured yet at once, without a restart, and logs `Administration configured.` in the channel `admin_authentication`. The page imports nothing: the page `Cartes`, opened after the setup or after the login that follows it, proposes the import of `GEOLOC_OBJECTS` when the base is empty, without a restart (see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)).

## Without administration

In `json` mode, the application serves the maps of `GEOLOC_OBJECTS`, read at each start. It stores nothing, needs no key, and every path under `/admin` answers 404. The format of the maps is in the [Configuration guide](configuration.md).

1. Follow step 1 of [With `docker compose`](#with-docker-compose), then write the maps in `config/geoloc.json`, starting from the example of the repository. The file can hold API keys: keep it readable by you only.

   ```bash
   curl -fsSL -o config/geoloc.json https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/geoloc.example.json
   chmod 600 config/geoloc.json
   ```

2. Fill `.env`:

   ```bash
   GEOLOC_MAP_VERSION=2.0.0
   SERVER_NAME=carte.example.com
   APP_SECRET=the-64-characters-printed-by-openssl
   GEOLOC_CONFIG_STORAGE=json
   GEOLOC_OBJECTS=/etc/geoloc-map/geoloc.json
   ```

   `GEOLOC_OBJECTS` can also hold the JSON itself, on one line, between single quotes: `GEOLOC_OBJECTS='[{"mapName":"my_car","objects":[{"name":"My Car","enable_sandbox":true}]}]'`.

3. Start the containers with `docker compose up -d`, then open `https://carte.example.com/<name of the map>`.

The application reads `GEOLOC_OBJECTS` when it starts and keeps it in memory. After a change of `config/geoloc.json`, run `docker compose restart`. After a change in `.env`, run `docker compose up -d`.

To move an inline `GEOLOC_OBJECTS` to `config/geoloc.json`, write the value the container received to the file (`jq .` indents it; leave it out when `jq` is not installed):

```bash
(umask 077 && docker compose exec -T php printenv GEOLOC_OBJECTS | jq . > config/geoloc.json)
```

Keep a copy of the inline value outside `.env`, then replace it with `GEOLOC_OBJECTS=/etc/geoloc-map/geoloc.json` and run `docker compose up -d`. The variable holds either the JSON or the path of the file, never both: the inline value is no longer read. Delete the copy once the maps answer.

To move to the administration later, follow [Migrate a json deployment](#migrate-a-json-deployment): it keeps the maps.

## Environment variables

Every variable is set in `.env`, next to `compose.yaml`. Compose reads this file for the values of the Compose file (`GEOLOC_MAP_VERSION`, `COMPOSE_PROFILES`, the ports), and passes all its lines to the containers. The `scheduler` service reads the same file.

Every variable is read when the container starts: after a change in `.env`, recreate the containers with `docker compose up -d`. `docker compose restart` keeps the old environment. Put a value that holds a `$`, a space or a quote between single quotes (see [The "$" in the hash](#the--in-the-hash)).

| Variable | Default | Read by | Effect |
|----------|---------|---------|--------|
| `GEOLOC_MAP_VERSION` | none, required | Compose | Version of the image `nicolascodemate/geoloc-map`, such as `2.0.0`. See [Image version](#image-version). |
| `SERVER_NAME` | `localhost` | Caddy, and the e-mails of the backups | Domain name of the site, such as `carte.example.com` (`https://carte.example.com` works too). Caddy obtains the certificate of this name (see [HTTPS](#https)). With `:80` or an `http://` address, `/admin` answers 403. The backup e-mails name the instance after it, and the [setup address](#the-setup-address) is built from it. |
| `APP_SECRET` | none, required | Both modes | Secret of the application, such as the output of `openssl rand -hex 32`. Empty, the container starts, but every map page answers 500 and the logs show `A non-empty secret is required.` Without the line, the image uses a public value. |
| `GEOLOC_CONFIG_STORAGE` | `json` | Both modes | `json` or `database`. Any other value stops the container. See [Configuration storage mode](#configuration-storage-mode). |
| `GEOLOC_OBJECTS` | empty | `json`: every start. `database`: while the base holds no map | The maps, as inline JSON or the path of a `.json` file in the container, such as `/etc/geoloc-map/geoloc.json`. In `database` mode, the page `Cartes` of an empty base proposes to import them, and the variable is ignored once the base holds a map. See [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects), [`GEOLOC_OBJECTS` as inline JSON](#geoloc_objects-as-inline-json) and the [Configuration guide](configuration.md). |
| `GEOLOC_DATA_DIR` | `var/data` (`/app/var/data` in the image) | `database` only | Directory of the SQLite base, of `backups/` and of the key file `encryption.key`. A relative path starts from `/app`. Keep it unset: `compose.yaml` mounts the volume `geoloc_data` there. See [Data directory](#data-directory). |
| `GEOLOC_ENCRYPTION_KEY` | empty | `database` only | Key that encrypts the query parameters stored in the base. Empty: the key file `encryption.key` of the data directory is read instead (see [Key file](operations.md#key-file)). Without a key in either place, the container starts [not configured yet](#not-configured-yet) and serves no map, until the [setup page](#the-setup-address) writes the key file. A malformed key stops the container. See [Encryption key](operations.md#encryption-key). |
| `ADMIN_PASSWORD_HASH` | empty | `database` only | Hash of the administrator password. Empty: the hash stored in the base, which the [setup page](#the-setup-address) writes, is read instead (see [Startup in `database` mode](#startup-in-database-mode)). Without a hash in either place, every path under `/admin` answers 404, except the setup page. With the key in `GEOLOC_ENCRYPTION_KEY`, the setup page answers 404 too, and no setup address is written (see [Not configured yet](#not-configured-yet)). A malformed hash stops the container. See [Generate the password hash](#generate-the-password-hash). |
| `GEOLOC_BACKUP_RETENTION_COUNT` | `30` | `database` only | Number of backups kept in `backups/`, 2 at least. Another value stops the container. See [Retention](operations.md#retention). |
| `GEOLOC_BACKUP_SCHEDULE` | `0 3 * * *` | The `scheduler` service only | Cron expression, in Europe/Paris time, of the daily backup. A wrong value stops that service, never the website. See [Scheduled backups](operations.md#scheduled-backups). |
| `GEOLOC_BACKUP_DESTINATIONS` | empty | `database` only | SFTP or S3-compatible storages that receive each backup, as URLs separated by spaces. An entry that cannot be read stops the container. Wrap the value in single quotes. See [Copies outside the server](operations.md#copies-outside-the-server). |
| `GEOLOC_BACKUP_EMAIL_RECIPIENTS` | empty | `database` only | Addresses that receive each new backup by e-mail. Needs the next two variables. See [By e-mail](operations.md#by-e-mail). |
| `GEOLOC_BACKUP_EMAIL_SENDER` | empty | `database` only | Address the backup e-mails are sent from. Required when recipients are set. |
| `MAILER_DSN` | `null://null` | `database` only | Mail server of the backup e-mails. Required when recipients are set: the default sends nothing and is refused. Wrap the value in single quotes. |
| `TRUSTED_PROXIES` | empty, then `SYMFONY_TRUSTED_PROXIES` | Both modes | Address of the reverse proxy in front of the container, or `PRIVATE_SUBNETS`. See [Behind a reverse proxy](operations.md#behind-a-reverse-proxy). |
| `CADDY_SERVER_EXTRA_DIRECTIVES` | empty | Caddy | Extra directives of the site. Set it to `import /etc/geoloc-map/site.caddy` and write the directives in `config/site.caddy` (see [The `config` folder](#the-config-folder)). |
| `CADDY_GLOBAL_OPTIONS` | empty | Caddy | Global options of Caddy, such as the staging authority of Let's Encrypt (see [HTTPS](#https)). |
| `COMPOSE_PROFILES` | empty | Compose | `scheduler` starts the `scheduler` service. See [Scheduled backups service](#scheduled-backups-service). |
| `HTTP_PORT`, `HTTPS_PORT`, `HTTP3_PORT` | `80`, `443`, `443` | Compose | Ports of the server that reach the container. See [Other ports](#other-ports). |
| `DEFAULT_URI`, `LOCK_DSN` | `http://localhost`, `flock` | Both modes | Settings of the framework. Leave them unset. |

The application does not read `DATABASE_URL`: a `DATABASE_URL` line left from an older version has no effect, and you can remove it.

### The "$" in the hash

A hash holds several `$` characters. Docker Compose reads `$name` as a variable, in `.env` and in a Compose file: it replaces it with the value of that variable, empty in most cases, and the hash is cut.

Write the hash as follows, according to the place where you set the variable:

| Where the variable is set | How to write the hash |
|---------------------------|-----------------------|
| `.env` | Between single quotes: `ADMIN_PASSWORD_HASH='$2y$13$the-rest-of-the-printed-hash'`. Double quotes do not protect the `$`. |
| `Environment variables` of a Portainer stack, saved in `stack.env` | Between single quotes, as in `.env`: the value is `'$2y$13$the-rest-of-the-printed-hash'`. Docker Compose reads `stack.env` like `.env`. |
| `environment:` of a Compose file, the editor of a Portainer stack included | Each `$` written `$$`: `ADMIN_PASSWORD_HASH: '$$2y$$13$$the-rest-of-the-printed-hash'`. Quotes do not protect the `$` there. |
| A form that sets the variable of a container directly, such as `Add container` in Portainer or `Run` in Docker Desktop | The raw value as it is printed: no quotes, no `$$`. |

The same rows apply to any other value that holds a `$`. To read the value the container received, run `docker compose exec php printenv ADMIN_PASSWORD_HASH`: it must be the whole hash, starting with `$2y$`.

When a `$` is read as a variable, Docker Compose shows a warning like this one in the terminal where you run `docker compose`. The warning is not in the container logs:

```
The "eIp2Cc2gicFNvHkXzCFl8" variable is not set. Defaulting to a blank string.
```

In `database` mode, the container then refuses to start, and logs this message:

```
ADMIN_PASSWORD_HASH is not a password hash: PHP does not recognize its format. A "$" in the value was probably read as a variable: in a .env file, wrap the value in single quotes; in a Compose file, write each "$" as "$$". Generate a hash with "php bin/console security:hash-password" (see docs/installation.md, section "The "$" in the hash"). Leave ADMIN_PASSWORD_HASH empty to disable the administration.
```

### `GEOLOC_OBJECTS` as inline JSON

`GEOLOC_OBJECTS` holds the JSON itself when no file can be mounted, as in the Portainer stack of [With Portainer](#with-portainer), which has no `config` folder. Docker Compose reads the variables of `.env`, and of `stack.env` in Portainer, with the rules below. Write the value:

- On one line. A line break outside quotes makes Docker Compose refuse the whole file, and nothing starts: `failed to read …/stack.env: line 5: unexpected character "{" in variable name …`.
- Between single quotes: `GEOLOC_OBJECTS='[{"mapName":"my_car","objects":[{"name":"My Car","enable_sandbox":true}]}]'` in `.env`, and the same value with its single quotes under `Environment variables` in Portainer. Inside single quotes, every character is kept as written, `$` and `#` included.
- Never between double quotes: the first double quote of the JSON ends the value, and Docker Compose refuses the whole file (`unexpected character "\"" in variable name`).

Without quotes, Docker Compose changes the value before the container receives it, and the container still starts:

| Written without quotes | The container receives |
|------------------------|------------------------|
| `"token":"ab$cd"` or `"token":"ab${cd}"` | `"token":"ab"`: `$cd` is read as a variable, empty in most cases. Nothing in the preview of the import shows it, since it never shows the value of a query parameter. |
| `"token":"ab$$cd"` | `"token":"ab$cd"` |
| `"custom_message":"Call us #1"` | The value up to `Call us`: a `#` after a space starts a comment. The rest of the JSON is lost, so `GEOLOC_OBJECTS` cannot be read. |
| `"custom_message":"Call#1"`, `"custom_message":"It's closed"` | Unchanged. |

Docker Compose prints `The "cd" variable is not set. Defaulting to a blank string.` in the terminal where `docker compose` runs, never in the logs of the container. To read the value the container received, run `docker compose exec php printenv GEOLOC_OBJECTS`.

One variable holds 128 KiB at most, its name included (131072 bytes, a limit of Linux). A longer `GEOLOC_OBJECTS` stops the container at once, and its logs show `argument list too long`. Use a file instead: in `compose.yaml`, put it in `config/geoloc.json` (see [The `config` folder](#the-config-folder)); in a Portainer stack, add the line `- /path/on/the/server/geoloc.json:/etc/geoloc-map/geoloc.json:ro` to the `volumes` of the `php` service. Then set `GEOLOC_OBJECTS=/etc/geoloc-map/geoloc.json`.

## Generate the password hash

The administration is enabled in `database` mode when a key is usable and `ADMIN_PASSWORD_HASH` holds a hash, or, when the variable is empty, the base holds one (see [Access](administration.md#access)). The command asks for the password without showing it, and prints the hash on the `Password hash` line. Do not give the password as an argument of the command: it would stay in the shell history.

Generate the hash with this command, not with another tool (`htpasswd`, PHP `password_hash()`...): for a password longer than 72 bytes, the bcrypt hash of another tool is accepted at startup, then every login is refused.

When the container runs:

```bash
docker compose exec php bin/console security:hash-password
```

Before the first start, or when the container refuses to start with a malformed hash, run the command without the container entrypoint: the entrypoint checks the hash before any command, so it would stop the hash command too. `<version>` is the value of `GEOLOC_MAP_VERSION`:

```bash
docker run --rm -it --entrypoint php nicolascodemate/geoloc-map:<version> bin/console security:hash-password
```

Set the hash in `.env`, between single quotes, then recreate the container with `docker compose up -d`. A new password follows the same steps: a hash in `ADMIN_PASSWORD_HASH` is used instead of the hash stored in the base. When the hash is removed from `.env`, the hash stored in the base is used. Without one, `/admin` answers 404 again, also for an administrator who was logged in. When the key is in the key file, the next start writes a [setup address](#the-setup-address) that asks a new password. When the key is in `GEOLOC_ENCRYPTION_KEY`, no address is written and the administration stays disabled until a hash is set again (see [Not configured yet](#not-configured-yet)).

## The `config` folder

`compose.yaml` mounts the folder `config`, next to it, read-only on `/etc/geoloc-map`, in the `php` and `scheduler` services. It holds the optional files of the installation, each one named by a variable of `.env`:

| File | Use | Line of `.env` |
|------|-----|----------------|
| `config/geoloc.json` | The maps of the `json` mode (see [Without administration](#without-administration)), or the maps that the `database` mode proposes to import into an empty base (see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)). | `GEOLOC_OBJECTS=/etc/geoloc-map/geoloc.json` |
| `config/site.caddy` | Extra Caddy directives of the site: the restriction of `/admin` (see [Restrict /admin to an internal network](operations.md#restrict-admin-to-an-internal-network)), the `tls` line of your own certificate (see [Your own certificate](#your-own-certificate)), or both. | `CADDY_SERVER_EXTRA_DIRECTIVES=import /etc/geoloc-map/site.caddy` |
| `config/certs/` | Your own certificate and its key. | None: the `tls` line of `site.caddy` names them. |
| `config/sftp-key` | The private key of an SFTP destination of the backups (see [Password or private key](operations.md#password-or-private-key)). | `private_key=/etc/geoloc-map/sftp-key` in `GEOLOC_BACKUP_DESTINATIONS` |

- Create `site.caddy` before you set `CADDY_SERVER_EXTRA_DIRECTIVES`: Caddy does not start when the imported file is missing, and the logs show `File to import not found`.
- The files can hold API keys and private keys: keep them readable by you only (`chmod 600`). The containers run as `root` and read them anyway.
- After a change of a file of this folder, run `docker compose restart`: the application and Caddy read the files at startup.

## HTTPS

Caddy, in the container, serves the site over HTTPS and redirects HTTP to HTTPS. HTTPS is mandatory for `/admin`: a request that reaches the application over HTTP answers 403 (see [Login](administration.md#login)). Behind a reverse proxy that handles HTTPS, see [Behind a reverse proxy](operations.md#behind-a-reverse-proxy).

### Automatic certificate

With `SERVER_NAME` set to a domain name, Caddy obtains a certificate from Let's Encrypt at the first start, and renews it about 30 days before it expires, while the site runs. It needs the DNS record and the open ports of the [Requirements](#requirements). The logs of the `php` service tell when the certificate is obtained, or why it is not:

```bash
docker compose logs php | grep -i certificate
```

The volume `caddy_data` keeps the certificate across restarts and updates. Let's Encrypt issues 5 certificates per week for the same domain name: deleting the volume (`docker compose down -v`) again and again reaches that limit, and the site then has no valid certificate for up to one week.

To test an installation without using up the limit, ask the staging authority of Let's Encrypt, whose certificates browsers do not trust, with this line in `.env`. Remove the line once the test works, then run `docker compose up -d`: Caddy then obtains a real certificate.

```bash
CADDY_GLOBAL_OPTIONS=acme_ca https://acme-staging-v02.api.letsencrypt.org/directory
```

With `SERVER_NAME=localhost`, Caddy signs the certificate with its own authority, which browsers do not trust: use it for a test on your own machine only.

### Your own certificate

To serve a certificate you obtained elsewhere:

1. Copy the certificate, with its intermediate certificates, and its key into `config/certs/`, and keep the key readable by you only:

   ```bash
   mkdir -p config/certs
   cp fullchain.pem privkey.pem config/certs/
   chmod 600 config/certs/privkey.pem
   ```

2. Name them in `config/site.caddy` (create the file, or add the line at its top):

   ```
   tls /etc/geoloc-map/certs/fullchain.pem /etc/geoloc-map/certs/privkey.pem
   ```

3. Set the domain of the certificate and the import of the file in `.env`, then run `docker compose up -d`:

   ```bash
   SERVER_NAME=carte.example.com
   CADDY_SERVER_EXTRA_DIRECTIVES=import /etc/geoloc-map/site.caddy
   ```

Caddy does not renew this certificate. Before it expires, replace the two files, then run `docker compose restart php`.

### Other ports

`HTTP_PORT`, `HTTPS_PORT` and `HTTP3_PORT` in `.env` change the ports of the server that reach the container, for example when another web server already uses 80 and 443:

```bash
HTTP_PORT=8080
HTTPS_PORT=8443
HTTP3_PORT=8443
```

The site then answers at `https://carte.example.com:8443/`. Let's Encrypt only checks a domain on the ports 80 and 443: with other ports, use [your own certificate](#your-own-certificate), or a reverse proxy on 80 and 443 (see [Behind a reverse proxy](operations.md#behind-a-reverse-proxy)).

## Scheduled backups service

The application writes a backup of the configuration after each change. The optional `scheduler` service also writes one every day, at 03:00 by default, in `database` mode. Enable it with this line in `.env`, then run `docker compose up -d`:

```bash
COMPOSE_PROFILES=scheduler
```

`docker compose ps` then lists the `scheduler` service next to `php`. Run both services on the same server: the SQLite base and the lock file of the backups do not work on a network volume. The schedule, the logs and how to disable it are in [Scheduled backups](operations.md#scheduled-backups).

## Configuration storage mode

`GEOLOC_CONFIG_STORAGE` decides where the application reads the maps:

- `json`, the default: the maps of `GEOLOC_OBJECTS`, read at each start. The application runs no migration and creates no database file. See [Without administration](#without-administration).
- `database`: the maps of a SQLite base, edited under `/admin`. While the base holds no map, the administration proposes to import the maps of `GEOLOC_OBJECTS` (see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)). The base stores the query parameters of the objects encrypted with the encryption key.

Any other value stops the container at startup, with a message that lists the accepted values:

```
Invalid value "sqlite" for GEOLOC_CONFIG_STORAGE. Accepted values: json, database.
```

### Startup in `database` mode

The `database` mode needs the encryption key, and the hash of the administrator password for the administration. Each one is read from its variable first, then from the data volume:

| Value | Read from | When the variable is empty, read from |
|-------|-----------|---------------------------------------|
| Encryption key | `GEOLOC_ENCRYPTION_KEY` | The key file `encryption.key` of the data directory, `/app/var/data/encryption.key` in the image (see [Key file](operations.md#key-file)). |
| Password hash | `ADMIN_PASSWORD_HASH` | The table `administrator_password` of the base, written by the setup page (see [The setup address](#the-setup-address)). Nothing else writes this table. |

A variable that is not empty always wins: the file or the table is then not read. The `json` mode never reads the key file nor opens the base. The key file and the table are read again at each request, so a key or a hash written while the container runs is used without a restart. No export, import, restore or backup of the configuration holds the stored hash or changes it.

At each start, the container entrypoint runs these steps, the third and the fourth ones in the `php` service only:

1. `app:configuration:prepare-source` checks `GEOLOC_CONFIG_STORAGE`, then checks the encryption key (see [Encryption key](operations.md#encryption-key)), the password hash (see [Generate the password hash](#generate-the-password-hash)), `GEOLOC_BACKUP_RETENTION_COUNT` (see [Retention](operations.md#retention)) and `GEOLOC_BACKUP_DESTINATIONS` (see [Copies outside the server](operations.md#copies-outside-the-server)), `GEOLOC_BACKUP_EMAIL_RECIPIENTS`, `GEOLOC_BACKUP_EMAIL_SENDER` and `MAILER_DSN` (see [By e-mail](operations.md#by-e-mail)), and creates the data directory when it is missing. A malformed key, in the variable or in the key file, and a key file that cannot be read stop the container. A malformed hash, in the variable or in the base, stops the container too, and so does a base that cannot be read. A missing key or hash does not: the container starts [not configured yet](#not-configured-yet). A `GEOLOC_BACKUP_RETENTION_COUNT` that is not a whole number of 2 or more stops the container. A `GEOLOC_BACKUP_DESTINATIONS` entry that cannot be read stops the container, and so do invalid e-mail settings when `GEOLOC_BACKUP_EMAIL_RECIPIENTS` is set (see [By e-mail](operations.md#by-e-mail)). The message names the entry by its position and never quotes it:

   ```
   GEOLOC_BACKUP_DESTINATIONS entry 1: unknown scheme "ftp", accepted: sftp, s3. Expected formats: "sftp://user:password@host:22/path", "sftp://user@host/path?private_key=/absolute/path/to/key", "s3://access-key-id:secret@bucket/prefix?region=eu-west-3", or "s3://access-key-id:secret@bucket/prefix?endpoint=https://s3.example.com" for an S3-compatible storage. See docs/operations.md, section "Copies outside the server".
   ```

   This step never connects to a destination or to the mail server: a wrong password, a missing directory or an unreachable host shows after the first send, on the `Sauvegardes` page and in the logs. It never quotes the key or the hash either: its messages name the variable, the file or the table. It then logs a warning, and the start goes on, when the data directory is not a mount point (see [Data directory](#data-directory)) or when other users of the server can read the key file (see [Key file](operations.md#key-file)).
2. The Doctrine migrations create or update the tables of the base, in every state, with or without a key. The first start of a version with encryption also encrypts the query parameters already stored in clear. That needs the key: without one, the migration stops the container with `The query parameters stored before encryption cannot be encrypted: the encryption key is missing or invalid.` (see [Upgrade from a version without encryption](#upgrade-from-a-version-without-encryption)).
3. `app:setup:prepare-address`, while the installation is [not configured yet](#not-configured-yet), writes a new token and prints the [setup address](#the-setup-address). The data directory keeps only the SHA-256 of the token, in the file `setup-token.sha256`. Once configured, or with the key in `GEOLOC_ENCRYPTION_KEY` and no hash, the command deletes this file and prints nothing. When the base cannot be read or the file cannot be written, it logs a line that starts with `No setup address: `, and the start goes on without an address.
4. `app:configuration:describe-geoloc-objects` prints one line on `GEOLOC_OBJECTS`: whether its maps wait for their import into an empty base, and how to import them (see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)). It never imports and never stops the start.

No start imports `GEOLOC_OBJECTS`, writes a backup or sends one. Earlier versions ran `app:configuration:import-initial` after the migrations: it imported `GEOLOC_OBJECTS` into an empty base at the first start, and refused the whole file when one value broke the rules of the import.

Every `doctrine:migrations:*` command, at startup or run by hand, turns off the SQLite foreign keys while it runs. A migration that rebuilds a table then cannot delete the time rules and objects of the maps.

### Not configured yet

Without a key or without a hash, the container starts anyway, in the state called not configured yet (« à configurer »). `app:configuration:prepare-source` logs one line that says what is missing, and the `php` service then writes a [setup address](#the-setup-address) whose page sets it, except when only the hash is missing and the key is in `GEOLOC_ENCRYPTION_KEY`:

| Missing | Maps | `/admin` | Line of the logs |
|---------|------|----------|------------------|
| The hash, with the key in `GEOLOC_ENCRYPTION_KEY` | Served | 404, the setup page too | `Administration disabled: no password hash in ADMIN_PASSWORD_HASH nor in the "administrator_password" table of the base. The maps are served. With the key in GEOLOC_ENCRYPTION_KEY, no setup address is printed: to enable the administration, set ADMIN_PASSWORD_HASH (see docs/installation.md, section "Not configured yet").` |
| The hash, with the key in the key file | Served | 404, except the setup page | `Administration disabled: no password hash in ADMIN_PASSWORD_HASH nor in the "administrator_password" table of the base. The maps are served. To set the administrator password, open the "Setup address" printed in the logs of the web container (see docs/installation.md, section "Not configured yet").` |
| The key | None: every map answers 404 | 404, except the setup page | `Not configured yet: no encryption key in GEOLOC_ENCRYPTION_KEY nor in the key file "/app/var/data/encryption.key". No map is served. To set the key, open the "Setup address" printed in the logs of the web container (see docs/installation.md, section "Not configured yet").` |
| Both | None: every map answers 404 | 404, except the setup page | `Not configured yet: no encryption key in GEOLOC_ENCRYPTION_KEY nor in the key file "/app/var/data/encryption.key", and no password hash in ADMIN_PASSWORD_HASH nor in the "administrator_password" table of the base. No map is served. To set the key and the administrator password, open the "Setup address" printed in the logs of the web container (see docs/installation.md, section "Not configured yet").` |

A key without a hash is the `database` mode without administration: the maps are served, edited with `app:configuration:import` (see [From the console](administration.md#from-the-console)), and backed up. Without the page `Cartes`, the maps of `GEOLOC_OBJECTS` are imported from the console too (see [Import without administration](#import-without-administration)). Where the key comes from decides whether a setup address is written:

- A key in `GEOLOC_ENCRYPTION_KEY` with `ADMIN_PASSWORD_HASH` empty is the way to run without administration on purpose: no setup address is written, and `/admin/setup` answers 404 like every path under `/admin`. To enable the administration, set the hash in `ADMIN_PASSWORD_HASH` (see [Generate the password hash](#generate-the-password-hash)), or remove `GEOLOC_ENCRYPTION_KEY` and open the setup address of the next start: the page asks the key the stored data was encrypted with (it generates one when nothing is encrypted yet), writes it to the key file, and asks the password.
- A key in the key file without a hash is a setup interrupted between the key and the password. Each start writes a setup address whose page asks the password only: whoever reads the logs of the container can open it. Keep these logs private, or set the hash (see [Generate the password hash](#generate-the-password-hash)).

Without a key, nothing can be decrypted or encrypted:

- The migrations run and the base keeps its maps. The start line about `GEOLOC_OBJECTS` reads `GEOLOC_OBJECTS not checked: it is checked at the first start with a usable encryption key.`
- The `scheduler` service writes no backup: each run logs `Scheduled configuration backup skipped: ` followed by the reason, such as the message of a missing key (see [Generate a key](operations.md#generate-a-key)), and stores no result.
- `app:configuration:import` refuses to run, with the message of a missing key (see [Generate a key](operations.md#generate-a-key)).

To leave the state, either:

- Open the setup address of the last start (see [The setup address](#the-setup-address)). The page writes what is missing, and the application leaves the state at once, without a restart.
- Or set the key in `GEOLOC_ENCRYPTION_KEY`, or write it to the key file (see [Key file](operations.md#key-file)), and set the hash (see [Generate the password hash](#generate-the-password-hash)). A key file written while the container runs is used at once. A change of `.env` needs `docker compose up -d`.

Once the key and the hash are set, the page `Cartes` of an empty base proposes the import of `GEOLOC_OBJECTS` without a restart (see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)).

A key file that becomes malformed or unreadable while the container runs, or a stored hash that becomes malformed, counts as missing at once, as in the table above: the next start stops on it, with the message that names the file or the table.

### Import of `GEOLOC_OBJECTS`

No start imports `GEOLOC_OBJECTS`. While the base holds no map and `GEOLOC_OBJECTS` holds some, the page `Cartes` of the administration, opened after each login and after the setup page, proposes their import: `GEOLOC_OBJECTS contient 2 cartes : importez-les pour retrouver les cartes que le mode json servait.` `Voir l'aperçu de l'import` shows the maps and their warnings before anything is written, and its button `Importer les cartes` imports them. `Importer un autre fichier` and `Créer la première carte` start from another file or from an empty base instead: the proposal disappears with the first map stored. These pages are described in [Import of `GEOLOC_OBJECTS`](administration.md#import-of-geoloc_objects).

- The import reads `GEOLOC_OBJECTS` the way the `json` mode serves it, and stores exactly the maps that the `json` mode served: a value that the `json` mode replaced or skipped is stored replaced or skipped, a value it kept is stored as it is, and each of them is a warning with its place in the file (see [The import of `GEOLOC_OBJECTS` reproduces the `json` mode](configuration.md#the-import-of-geoloc_objects-reproduces-the-json-mode)). Only this import does so: the import of a file from the administration or the console still refuses these values, while a restore accepts them (see [the values a restore keeps](operations.md#values-a-restore-keeps)).
- A value stored as the `json` mode served it, such as a `refresh_interval` of `1500` or a map named `my car`, is refused by the import of a file. As long as the base holds it, every backup holds it too, the `Initial` backup written after the import included: a restore accepts these backups, with a warning for each value (see [the values a restore keeps](operations.md#values-a-restore-keeps)). Correct these values in the administration after the import.
- When the base holds at least one map, nothing is proposed and `GEOLOC_OBJECTS` is ignored. The changes made in the base are kept across restarts.
- `GEOLOC_OBJECTS` is read again at each display of the page. A mounted file corrected on the server is read at the next page. A value written in the variable itself is read again once the container is recreated: `docker compose up -d` after a change in `.env`, `Update the stack` in Portainer.
- When `GEOLOC_OBJECTS` cannot be read (missing file, invalid JSON, a value cut by Docker Compose, see [`GEOLOC_OBJECTS` as inline JSON](#geoloc_objects-as-inline-json)), the page says so and names the likely causes, and the logs hold a line that starts with `GEOLOC_OBJECTS cannot be read: `.
- The import writes no `Avant import` backup, since the base holds no map. After it, it writes an `Initial` backup of the imported maps, sent to the destinations like the backup of any import (see [Backups](operations.md#backups)). Each warning is shown again on the page `Cartes`, and logged once on its own line: `GEOLOC_OBJECTS imported with a warning: `, then the French message.

At each start, the `php` service prints one line about `GEOLOC_OBJECTS`:

| Line of the logs | Meaning |
|------------------|---------|
| `GEOLOC_OBJECTS holds 2 map(s) waiting for their import, with 3 warning(s): log in to /admin to preview and import them.` | The base is empty, and the administration is enabled. |
| `GEOLOC_OBJECTS holds 2 map(s) waiting for their import, with 0 warning(s): import them with app:configuration:import <file>, or set an administrator password through the setup address to preview and import them in /admin.` | The base is empty, no password hash is set (see [Import without administration](#import-without-administration)), and `app:configuration:import` accepts `GEOLOC_OBJECTS` as it is. Its warnings, such as an unknown key, are warnings of `app:configuration:import` too. |
| `GEOLOC_OBJECTS holds 2 map(s) waiting for their import, with 3 warning(s). app:configuration:import <file> refuses the values the json mode replaced, dropped or kept: set an administrator password through the setup address to import the maps in /admin as the json mode served them.` | The same, but `app:configuration:import` refuses at least one value of `GEOLOC_OBJECTS`: `app:configuration:import --dry-run` lists them. |
| The same two lines, with `set ADMIN_PASSWORD_HASH` instead of `set an administrator password through the setup address` | The key is in `GEOLOC_ENCRYPTION_KEY`, so no setup address is written (see [Not configured yet](#not-configured-yet)). |
| `GEOLOC_OBJECTS is ignored: the database already holds maps.` | Nothing to import. |
| `GEOLOC_OBJECTS holds no map to import.` | `GEOLOC_OBJECTS` is empty, missing, or holds an empty list. |
| `GEOLOC_OBJECTS holds no map that can be imported: the json mode served none of them.` | Every map is skipped, for example maps without `mapName`. The preview gives the reason of each. |
| `GEOLOC_OBJECTS cannot be read, so its maps cannot be imported. The error is logged.` | The line `GEOLOC_OBJECTS cannot be read: ` before it gives the error. |
| `GEOLOC_OBJECTS not checked: it is checked at the first start with a usable encryption key.` | No key (see [Not configured yet](#not-configured-yet)). Once the key is set, the page `Cartes` proposes the import without a restart. |
| `GEOLOC_OBJECTS not checked: the base cannot be read.` | The start goes on. |

Once the base holds maps, it is the reference: the application serves the maps of the base, and a change in the base is visible at the next request, without a restart. To load a new `GEOLOC_OBJECTS` file into the base, import it from the administration or the console (see [Export and import](administration.md#export-and-import)): the import replaces every map, and the base does not need to be deleted.

Earlier versions imported `GEOLOC_OBJECTS` at the first start, with the rules of the import of a file, and logged lines that start with `Initial import`: one refused value left the base empty. With this version, such a base gets the proposal at the next login.

#### Import without administration

An installation with a key and no hash (see [Not configured yet](#not-configured-yet)) has no page `Cartes`. Import the maps of `GEOLOC_OBJECTS` with `app:configuration:import`, which applies the rules of the import of a file: one value that the `json` mode replaced, skipped or kept refuses the whole file (see [A `GEOLOC_OBJECTS` that the `json` mode accepts can be refused](configuration.md#a-geoloc_objects-that-the-json-mode-accepts-can-be-refused)). Correct the file, or enable the administration to use the import of the page `Cartes`: set `ADMIN_PASSWORD_HASH`, or, with the key in the key file, set the password through the setup address of the logs. The command writes an `Import` backup.

With a mounted file:

```bash
docker compose exec php bin/console app:configuration:import /etc/geoloc-map/geoloc.json --dry-run
docker compose exec php bin/console app:configuration:import /etc/geoloc-map/geoloc.json
```

With the JSON in the variable, write it to a file of the container first, and delete the file after the import:

```bash
docker compose exec -T php sh -c 'umask 077 && printenv GEOLOC_OBJECTS > /tmp/geoloc-import.json'
docker compose exec php bin/console app:configuration:import /tmp/geoloc-import.json --dry-run
docker compose exec php bin/console app:configuration:import /tmp/geoloc-import.json
docker compose exec php rm /tmp/geoloc-import.json
```

### Start again from `GEOLOC_OBJECTS`

To load another file into a base that holds maps, import it from the administration or the console instead (see [Export and import](administration.md#export-and-import)): the import replaces every map, keeps the base, and shows a preview of the changes before anything is written. Start again from `GEOLOC_OBJECTS` only when the base itself must go, or to import `GEOLOC_OBJECTS` as the `json` mode serves it again.

Deleting the base loses every change made in it. Back it up first, or export the configuration (see [Back up the server files](operations.md#back-up-the-server-files)). To go back to an earlier configuration, restore one of its backups instead (see [Restore](operations.md#restore)).

The base also holds the password hash stored in the table `administrator_password`: deleting the base deletes it. With `ADMIN_PASSWORD_HASH` empty, `/admin` then answers 404. With the key in the key file, the next start writes a setup address that asks the password again; with the key in `GEOLOC_ENCRYPTION_KEY`, the administration stays disabled until `ADMIN_PASSWORD_HASH` is set (see [Not configured yet](#not-configured-yet)).

The volume also holds the backups of the configuration (`backups/`), the imports waiting for a confirmation (`pending-imports/`) and the key file `encryption.key` when you use it. Deleting the whole volume deletes them too. To keep them, delete only the three base files:

```bash
docker compose stop
docker compose run --rm --no-deps --entrypoint sh php -c 'rm -f /app/var/data/geoloc-map.sqlite /app/var/data/geoloc-map.sqlite-wal /app/var/data/geoloc-map.sqlite-shm'
docker compose up -d
```

The start finds an empty base: at the next login, the page `Cartes` proposes the import of `GEOLOC_OBJECTS` again.

### Data directory

- The base is `geoloc-map.sqlite` in `/app/var/data`, on the volume `geoloc_data` that `compose.yaml` mounts there. SQLite writes two files next to it, `geoloc-map.sqlite-wal` and `geoloc-map.sqlite-shm`. The base holds the maps, and the password hash when it is stored there (see [Startup in `database` mode](#startup-in-database-mode)). The directory also holds `backups/`, the encrypted backups of the configuration (see [Backups](operations.md#backups)), `pending-imports/`, the imports waiting for a confirmation (see [Import](administration.md#import)), the key file `encryption.key` when you use it (see [Key file](operations.md#key-file)), and `setup-token.sha256` while the installation is not configured yet (see [The setup address](#the-setup-address)). The whole directory must persist and stay writable, not only the `.sqlite` file.
- The volume survives `docker compose down`, `pull` and `up -d`. `docker compose down -v` deletes it, with the backups, the key file and the stored password hash.
- At each start in `database` mode, the application checks that the data directory is a mount point, a volume or a host directory mounted there. When it is not, the start goes on and logs this warning, because the next replacement of the container loses everything the directory holds:

  ```
  The data directory "/app/var/data" is not a mount point: replacing the container, as an update does, loses the base, the administrator password and the encryption key it holds. Mount a named volume or a host directory there (see docs/installation.md, section "Data directory").
  ```

  `compose.yaml` mounts the volume `geoloc_data` there. The warning shows when a stack or a `docker run` command left out this mount: add it back before the next update, and keep the base, the backups and the key file meanwhile (see [Back up the server files](operations.md#back-up-the-server-files)).
- Keep `GEOLOC_DATA_DIR` unset. A value outside `/app/var/data` leaves the base out of the volume: it is lost when the container is replaced. Never use `/data`: it is the Caddy volume that stores the certificates.

## Migrate a json deployment

This section moves a deployment that serves its maps from `GEOLOC_OBJECTS` (`json` mode) to the `database` mode, so that you edit them in `/admin`. `GEOLOC_OBJECTS` stays as it is: at the first login, the empty base proposes to import its maps exactly as the `json` mode served them, and ignores it once it holds them.

A deployment that still runs from a clone of the repository with `compose.prod.yaml` moves to `compose.yaml` first, in `json` mode: see [Move from `compose.prod.yaml`](#move-from-composeprodyaml).

Before you start, note what runs now, so that you can go back to it (see [Roll back](#roll-back)). A tag can move (`main` with each push to the `main` branch, `latest` with each release, `X.Y` and `X` with each release of their line, see [Image version](#image-version)), a digest does not, so the digest is what lets you pull the same image again:

```bash
docker image inspect --format '{{index .RepoDigests 0}}' "$(docker inspect --format '{{.Image}}' "$(docker compose ps -q php)")"
cp -p .env .env.before-database
```

A container created in Portainer with `Add container`, as the guide of the version 1.0.0 described, follows the same steps from the form of the container: see [Update a single container in Portainer](#update-a-single-container-in-portainer).

1. Update the version first, still in `json` mode. Set `GEOLOC_MAP_VERSION` to a version that proposes the import of `GEOLOC_OBJECTS` at the login (see [Image version](#image-version)), and follow [Update](#update). Check that the maps answer as before, then reload once each map left open on a screen or in a page that embeds it. From then on, these maps go through the next steps by themselves: they show `Aucune donnée de géolocalisation` while the base is empty, and their positions again after the import. A map still open with the version 1.0.0 can stay still instead.

2. Switch to the `database` mode at a quiet time: from this step to the import of step 4, the base is empty and every map answers 404. Set `GEOLOC_CONFIG_STORAGE=database` in `.env`, or under `Environment variables` in Portainer, and leave `GEOLOC_OBJECTS` as it is. Then recreate the container (`restart` keeps the old environment). In Portainer, update the stack.

   ```bash
   docker compose up -d
   ```

   The container starts [not configured yet](#not-configured-yet), and writes a setup address in its logs.

3. Configure: open the last setup address of the logs, copy the encryption key outside the server, and set the administrator password, as in step 4 of [With `docker compose`](#with-docker-compose). To keep the key and the hash in variables instead, generate them and add `GEOLOC_ENCRYPTION_KEY` and `ADMIN_PASSWORD_HASH` to `.env` at step 2 (see [With the key and the hash in variables](#with-the-key-and-the-hash-in-variables)): the container then starts configured, and you log in at `https://carte.example.com/admin/login`.

4. Import at the login: the page `Cartes` proposes the maps of `GEOLOC_OBJECTS`. Open `Voir l'aperçu de l'import`, read its warnings, then click `Importer les cartes`. Each map answers at once, at the same address as in `json` mode:

   ```bash
   curl -s -o /dev/null -w '%{http_code}\n' https://carte.example.com/my_car
   ```

   The warnings are shown again on the page `Cartes` after the import: correct the values they name in the administration (see [The import of `GEOLOC_OBJECTS` reproduces the `json` mode](configuration.md#the-import-of-geoloc_objects-reproduces-the-json-mode)).

The base is now the reference: the start logs `GEOLOC_OBJECTS is ignored: the database already holds maps.`, and a change of `geoloc.json` has no effect. Edit the maps in the administration, or import a file (see [Export and import](administration.md#export-and-import)). Once the maps are right, you can remove `GEOLOC_OBJECTS` from `.env` and keep `config/geoloc.json` as a copy.

### Roll back

Going back to the `json` mode means serving the maps from a file again. The changes made in the administration are in the base, not in your old `geoloc.json`: export them first.

Before the import of `GEOLOC_OBJECTS` (step 4 of the migration), the base holds no map and `GEOLOC_OBJECTS` still names the maps: skip steps 1 and 2.

1. Export the configuration to `config/geoloc.json`. The file holds the query parameters in clear: keep it readable by you only. The export is refused when an object cannot be decrypted (see [Wrong key](operations.md#wrong-key)):

   ```bash
   (umask 077 && docker compose exec -T php bin/console app:configuration:export > config/geoloc.json)
   chmod 600 config/geoloc.json
   ```

   The `umask` applies to a new file only: `chmod` also covers an existing `geoloc.json`, which the export overwrites.

2. Name the file in `.env`: `GEOLOC_OBJECTS=/etc/geoloc-map/geoloc.json`.

3. Choose the image, then recreate the container:

   - To keep the new image, set `GEOLOC_CONFIG_STORAGE=json` (or remove the line). `ADMIN_PASSWORD_HASH` is then ignored, the key file and the base are not read, and `/admin` answers 404.
   - To go back to the image noted before the migration, set its tag and digest in `GEOLOC_MAP_VERSION`, such as `GEOLOC_MAP_VERSION=1.0.0@sha256:...` with the digest printed then. The older image does not read the database variables, so it ignores them.

   ```bash
   docker compose up -d
   ```

4. Check that each map answers 200 and that `/admin/login` answers 404.

An image older than the `database` mode ignores `timeSlots`: it reads a rule that has them as open from `00:00` to `23:59` on its days. Before going back to such an image, replace the `timeSlots` of the exported file with one `startTime` and one `endTime`. A rule with a single slot is exported with `startTime` and `endTime`, so only the rules with several slots are concerned.

The volume keeps the base and the backups. If you go back to `database` later, the base still holds its maps and `GEOLOC_OBJECTS` is ignored: import the current file to bring the base up to date (see [Export and import](administration.md#export-and-import)). A base that held no map proposes the import of `GEOLOC_OBJECTS` again at the login.

## Update

1. In `database` mode, check that every value is readable with the running image, and export the configuration: the export is the way back if the new image cannot read the base (see [Check the encrypted values](operations.md#check-the-encrypted-values)).

   ```bash
   docker compose exec php bin/console app:encryption:verify
   (umask 077 && docker compose exec -T php bin/console app:configuration:export > geoloc-export-before-update.json)
   ```

2. Change `GEOLOC_MAP_VERSION` in `.env`, then download the image and recreate the containers. The volumes keep the base, the backups and the certificates:

   ```bash
   docker compose pull
   docker compose up -d
   ```

3. Run `app:encryption:verify` again. If the values are readable before the update and not after, go back to the previous version in `GEOLOC_MAP_VERSION`, or import the export of step 1. Then delete the export.

4. Leave the maps open, on a screen or in a page that embeds them: they come back by themselves.

   - During the interruption, a map keeps its last positions and tries again after 5 seconds, then less and less often, up to about 30 seconds apart. A request without any answer is given up after 30 seconds. After two failures, it shows `Connexion perdue`, with the time of the last update of the positions. The message goes away at the first successful refresh.
   - Once the new version answers, the map reloads its page once, with the same address. The zoom and the closed popups go back to their initial state. If the new page is refused again, the reloads are spaced out, up to 15 minutes apart, and the message stays.
   - A page that lost one of its files while it loaded, so that no map shows, reloads after a minute.
   - Going back to a previous version has the same effect. When the previous version accepts the requests of the open map, the map goes on without a reload.

   A map opened with a version older than this behavior, `1.0.0` included, still runs the JavaScript of that version. The new version sends it back to its page at its next refresh, but only if every refresh got an answer during the interruption, such as the 502 of a reverse proxy. Until then, such a map can show `Oops! An Error Occurred`: the window goes away with the reload. After a refresh without any answer, that JavaScript asks for nothing more: the map stays on its last positions, without a message. The first time you update from such a version, look at the maps left open and reload the ones that do not move.

From the version 1.0.0, also read [Changes since 1.0.0 in `json` mode](#changes-since-100-in-json-mode).

The version lives in `.env` only: `compose.yaml` stays the same from one version to the next.

### Update a single container in Portainer

The guide of the version 1.0.0 created the container with `Add container`, not with a stack. Such a container is updated from its own form, which keeps its ports, its volumes and its variables:

1. In `Containers`, open the container, then `Duplicate/Edit`. Note the value of `Image`, to go back to it if needed.

2. Change the tag of `Image` to the new version, such as `nicolascodemate/geoloc-map:<version>`, and leave `Always pull the image` on. Press `Deploy the container`, then `Replace`.

3. Read the logs of the container. Portainer gives the `/app/var` volume of the previous container to the new one, with the cache of the previous version: the first start logs `The cache comes from another image: compiling it again.`, then `PHP app ready!`. Check that the maps answer, and reload once each map left open since the version 1.0.0 (see step 4 of [Update](#update)).

The button `Recreate` of the container, with `Re-pull image`, does the same for a tag that moves, such as `latest`.

To move this container to the administration, once it runs the new version:

1. In `Volumes`, press `Add volume` and create `geoloc_data`.

2. Open the container, then `Duplicate/Edit`. Under `Advanced container settings`:

   - in `Volumes`, press `map additional volume`, type `/app/var/data` as the container path, and choose `geoloc_data`. Keep the other lines. This volume holds the base, the backups and the key file: without it, they are lost with the container;
   - in `Env`, press `Add an environment variable`, and add `GEOLOC_CONFIG_STORAGE` with the value `database`. Leave `GEOLOC_OBJECTS` as it is. In this form, a value is written without quotes, and its `$` are kept.

3. Press `Deploy the container`, then `Replace`, and go on from step 3 of [Migrate a json deployment](#migrate-a-json-deployment). Every map answers 404 until the import.

To go back to an image older than this check of the cache, `1.0.0` included, also delete the line `/app/var` in `Volumes` before `Deploy the container`: that image would start with the cache of the newer one, and stop. Keep the line `/app/var/data`.

### Changes since 1.0.0 in `json` mode

A map of the version 1.0.0 is still served, but some values that this version accepted are now replaced or skipped:

| In `GEOLOC_OBJECTS` | Result with the new version | What to do |
|---------------------|-----------------------------|------------|
| `default_zoom_level` above 19, such as `20` | The zoom level 19 is applied, the closest one the map tiles have | Write `19` |
| `refresh_interval` below `1000` | `5000` is applied | Write `1000` or more |
| `custom_message` longer than 500 characters | The default message is shown | Shorten the message |
| `enable_sandbox` that is not `true` or `false`, such as `1` or `"true"` | The object is skipped | Write `true` or `false` |
| An object without a name | The object is skipped | Name it |
| Two objects of a map whose names are the same, or differ only by case, such as `Truck` and `truck` | The second one is skipped | Rename one of them |

Each of these values logs a warning, the first time someone opens the map. After the update, open each map, then read the warnings:

```bash
docker compose logs php | grep "configuration warning"
```

The other deviations are listed in [Warnings of the `json` mode](configuration.md#warnings-of-the-json-mode).

Three changes need no value in `GEOLOC_OBJECTS`, and log no such warning:

- A source has 5 seconds to answer, and this limit cannot be changed. An object whose source always takes longer never shows, and the logs hold the error of the source. Check the response time of a slow source before the update.
- When a source fails, the marker stays at its last known position for 10 minutes instead of going away. `"last_known_position_max_age": 0` brings the previous behavior back.
- Outside its time rules, a map shows when it opens again, such as `Carte fermée, réouverture lundi à 8h`, before its custom message.

### Image version

`latest` names the last release, and moves with each new one. `main` is the development image: it moves with each push to the `main` branch and holds changes not released yet. With either, two servers started a month apart can run different code. For a deployment you keep, pin a version in `GEOLOC_MAP_VERSION`. The CI publishes `X.Y.Z`, `X.Y`, `X` and `latest` for each `v*` git tag. Read the available tags on [Docker Hub](https://hub.docker.com/r/nicolascodemate/geoloc-map/tags). `X.Y.Z` never changes. `X.Y` and `X` follow the latest tag of their line. To pin the exact image, add its digest after the tag: `GEOLOC_MAP_VERSION=2.0.0@sha256:...`.

To see which image each service runs:

```bash
docker compose ps --format '{{.Service}} {{.Image}}'
```

An image older than the `database` mode does not know `GEOLOC_CONFIG_STORAGE` and ignores it. Check that an image has the mode before you pin it: the command lists `app:configuration:export` and `app:configuration:import` for a version that has it, and answers `There are no commands defined` for an older one. It also lists `app:configuration:describe-geoloc-objects` for a version that proposes the import of `GEOLOC_OBJECTS` at the login, and `app:configuration:import-initial` for an earlier one, which imports `GEOLOC_OBJECTS` at the first start:

```bash
docker run --rm --entrypoint php nicolascodemate/geoloc-map:<version> bin/console list app:configuration
```

### Upgrade from a version without encryption

1. Generate a key (see [Generate a key](operations.md#generate-a-key)) and set it in `.env` before you pull the new image. In `database` mode, without a key, the migration that encrypts the stored query parameters stops the new image at its start (see [Startup in `database` mode](#startup-in-database-mode)).
2. Take a copy of the base (see [Back up the server files](operations.md#back-up-the-server-files)).
3. Pull the new image and start it. At the first start, a migration encrypts the query parameters already stored. SQLite overwrites the space freed by the values in clear, so the base file does not keep them.
4. Run `app:encryption:verify`.

The copies of the base taken before the upgrade still hold the query parameters in clear: delete them, or keep them in a place as safe as the key.

The previous image cannot read the encrypted values, and the migration cannot be reverted: decrypting would write the secrets back in clear. To go back to the previous image, stop the container, then either restore the copy taken in step 2 (see [Restore the server files](operations.md#restore-the-server-files)) and start the previous image, or delete the base and start the previous image, which imports `GEOLOC_OBJECTS` again at its first start (the changes made in the base are lost).

### Move from `compose.prod.yaml`

Earlier versions ran from a clone of the repository, with `compose.yaml`, `compose.prod.yaml` and `.env.prod.local`. The new `compose.yaml` replaces them. It reads every variable from `.env`: `SERVER_NAME` and `CADDY_SERVER_EXTRA_DIRECTIVES` written in `.env.prod.local` were ignored by `compose.prod.yaml`, they now apply.

1. Note the name of the old Compose project: `docker volume ls` shows the volume of the base as `<project>_geoloc_data`, where `<project>` is usually the name of the folder of the clone.
2. Create a new folder and download the two files, as in step 1 of [With `docker compose`](#with-docker-compose). The key and the hash already exist: keep them.
3. Fill `.env`:
   - Copy every line of `.env.prod.local`.
   - Add `GEOLOC_MAP_VERSION`, with the version the server runs or a newer one.
   - Write `SERVER_NAME` with the value the old containers really received, which `docker compose -f compose.yaml -f compose.prod.yaml exec php printenv SERVER_NAME` prints in the old folder. Replace a line `SERVER_NAME` copied from `.env.prod.local`: it had no effect. `CADDY_SERVER_EXTRA_DIRECTIVES` comes at step 4.
   - Add `COMPOSE_PROJECT_NAME=<project>`, so that Compose uses the volume of the base and of the backups of the old project.
   - With the `scheduler` service uncommented in `compose.prod.yaml`, add `COMPOSE_PROFILES=scheduler`.
4. Move the optional files into `config/` (see [The `config` folder](#the-config-folder)):
   - `geoloc.json` goes to `config/geoloc.json`, with `GEOLOC_OBJECTS=/etc/geoloc-map/geoloc.json`.
   - `restrict-admin.caddy` goes to `config/site.caddy`, with `CADDY_SERVER_EXTRA_DIRECTIVES=import /etc/geoloc-map/site.caddy`.
   - The certificates of `frankenphp/certs/` go to `config/certs/`: the `tls /etc/caddy/certs/...` directive becomes a `tls /etc/geoloc-map/certs/...` line of `config/site.caddy`.
   - The SFTP key `secrets/geoloc-sftp-key` goes to `config/sftp-key`, with `private_key=/etc/geoloc-map/sftp-key` in `GEOLOC_BACKUP_DESTINATIONS`.
5. Stop the old containers in the old folder, without `-v`, then start the new ones in the new folder:

   ```bash
   # In the folder of the clone
   docker compose -f compose.yaml -f compose.prod.yaml down

   # In the new folder
   docker compose up -d
   ```

6. Check the maps, and `/admin/login` in `database` mode. In `database` mode, the logs show `GEOLOC_OBJECTS is ignored: the database already holds maps.` when the base was found.

The old file kept the certificates in the volumes `caddy_data` and `caddy_config`, which the new file does not use: Caddy obtains a new certificate at the first start. Once the site works, delete them with `docker volume rm caddy_data caddy_config`, then delete the clone.

## Troubleshooting

| Symptom | Cause and fix |
|---------|---------------|
| `docker compose` stops with `Set GEOLOC_MAP_VERSION in .env` | `.env` is missing, is not next to `compose.yaml`, or has no `GEOLOC_MAP_VERSION` line. |
| `docker compose pull` answers `manifest unknown` or `not found` | The version of `GEOLOC_MAP_VERSION` is not published: check the tags on [Docker Hub](https://hub.docker.com/r/nicolascodemate/geoloc-map/tags). |
| The container stops at startup | `docker compose logs php` names the variable, the file or the table: a malformed key, a key file that cannot be read, a malformed hash, an invalid destination, or a base from a version without encryption started without a key. See [Startup in `database` mode](#startup-in-database-mode). |
| The logs show `Not configured yet` or `Administration disabled` | The key or the password hash is missing, in the variable and in the data volume. Open the last setup address of the logs (see [The setup address](#the-setup-address)), or set them in variables (see [Not configured yet](#not-configured-yet)). With the key in `GEOLOC_ENCRYPTION_KEY` and no hash, no address is written: set `ADMIN_PASSWORD_HASH`. |
| The logs show no `Setup address` line | The installation is configured, the mode is `json`, the key is in `GEOLOC_ENCRYPTION_KEY` and no hash is set (see [Not configured yet](#not-configured-yet)), or the line starts with `No setup address: ` and gives the reason. Search the logs of the `php` service, not of `scheduler`. See [The setup address](#the-setup-address). |
| The setup address answers 404 | The address of an earlier start (use the last line of the logs), a host or a port that reach another site, or the setup is already saved: log in at `/admin/login`. See [The setup address](#the-setup-address). |
| The setup address answers 403 with `Adresse de configuration désactivée` | The address reached the application over HTTP, so it is disabled: serve the site over HTTPS (behind a reverse proxy, set `TRUSTED_PROXIES`, see [Behind a reverse proxy](operations.md#behind-a-reverse-proxy)), then restart the container and use the new address. |
| The logs show `is not a mount point` | The data directory is not on a volume: an update would lose the base and the key file. See [Data directory](#data-directory). |
| Every map page answers 500 | `APP_SECRET` is empty: set it, then run `docker compose up -d`. |
| The container restarts in a loop with `There are no commands defined in the "app:configuration" namespace` | It runs with the cache of another version, kept in its `/app/var` volume. In Portainer, open `Duplicate/Edit`, delete the line `/app/var` in `Volumes`, keep the line `/app/var/data`, and deploy again (see [Update a single container in Portainer](#update-a-single-container-in-portainer)). |
| The browser warns about the certificate | The DNS record does not point to the server yet, the ports 80 and 443 are closed, or the limit of Let's Encrypt is reached: read `docker compose logs php \| grep -i certificate` (see [HTTPS](#https)). |
| `docker compose up` answers `port is already allocated` | Another web server uses the ports 80 or 443: stop it, or use [other ports](#other-ports). |
| A change of `.env` has no effect | `docker compose restart` keeps the old environment: run `docker compose up -d`. |
| A change of `config/geoloc.json` has no effect | In `json` mode, run `docker compose restart`. In `database` mode, the file is read only while the base holds no map, by the page `Cartes` (see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)): once the base holds maps, import the file instead (see [Export and import](administration.md#export-and-import)). |
| A map answers 404 | The name is case-sensitive. In `database` mode, the base may still be empty: log in to `/admin`, where the page `Cartes` proposes the import of `GEOLOC_OBJECTS` (see [Import of `GEOLOC_OBJECTS`](#import-of-geoloc_objects)). Without a key, every map answers 404 (see [Not configured yet](#not-configured-yet)). |
| The page `Cartes` says `GEOLOC_OBJECTS ne peut pas être lu` | The file named by `GEOLOC_OBJECTS` is missing, or the value is not valid JSON, for example cut by Docker Compose at a ` #` (see [`GEOLOC_OBJECTS` as inline JSON](#geoloc_objects-as-inline-json)). The logs give the error on a line that starts with `GEOLOC_OBJECTS cannot be read: `. |
| The container stops at once, and its logs show `argument list too long` | An inline `GEOLOC_OBJECTS` larger than 128 KiB: use a file (see [`GEOLOC_OBJECTS` as inline JSON](#geoloc_objects-as-inline-json)). |
| `/admin` answers 404 | The mode is `json`, no key is usable, or no hash is set, in `ADMIN_PASSWORD_HASH` or in the base. The start logs what is missing, and the setup address that sets it, except for a key in `GEOLOC_ENCRYPTION_KEY` without a hash (see [Not configured yet](#not-configured-yet)). |
| `/admin` answers 403 with `Connexion sécurisée requise` | The request reached the application over HTTP: behind a reverse proxy, set `TRUSTED_PROXIES` (see [Behind a reverse proxy](operations.md#behind-a-reverse-proxy)). |
