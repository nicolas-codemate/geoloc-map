# Installation and update

This guide installs geoloc-map on a server from the published Docker image, then keeps it up to date. Two files are enough: `compose.yaml` and `.env`, in a folder of the server. No clone of the repository and no build are needed.

- [Requirements](#requirements) and [Install](#install): a new installation with the administration under `/admin`, with `docker compose` or Portainer. The key and the password are set in the browser, from the [setup address](#the-setup-address) of the logs, or in variables.
- [Without administration](#without-administration): the maps served from a JSON file.
- [Environment variables](#environment-variables): every variable, in one table, and [the "$" in the hash](#the--in-the-hash).
- [The `config` folder](#the-config-folder), [HTTPS](#https) and the optional [scheduled backups service](#scheduled-backups-service).
- [Configuration storage mode](#configuration-storage-mode): what happens at each start in `database` mode, where the key and the hash are read, the state [not configured yet](#not-configured-yet), and the [initial import](#initial-import).
- [Migrate a json deployment](#migrate-a-json-deployment) and [Roll back](#roll-back).
- [Update](#update): change the version, and [move from `compose.prod.yaml`](#move-from-composeprodyaml).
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

2. Fill `.env`. `GEOLOC_MAP_VERSION` is the value of `.env.example`, such as `1.1.0`:

   ```bash
   GEOLOC_MAP_VERSION=1.1.0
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
   | `GEOLOC_MAP_VERSION` | The value of `GEOLOC_MAP_VERSION` in [`.env.example`](https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/deploy/.env.example), such as `1.1.0` |
   | `SERVER_NAME` | The domain name of the site, such as `carte.example.com` |
   | `APP_SECRET` | The random value |
   | `GEOLOC_CONFIG_STORAGE` | `database` |

   The other variables are optional, and described in [Environment variables](#environment-variables).

3. Press `Deploy the stack`. Then open the logs of the `php` container: in `Containers`, the container named after the stack, such as `geoloc-map-php-1`, then `Logs`. Type `Setup address` in the search field of the logs, and use the last line: each start writes a new address, and the previous ones stop working.

4. Open the address in a browser, and fill the page as in step 4 of [With `docker compose`](#with-docker-compose).

### With the key and the hash in variables

The key and the hash are generated before the first start and set in `.env`. The container starts configured, so it writes no setup address.

1. Create a folder, download the two files, and generate the three secrets. `<version>` is the value of `GEOLOC_MAP_VERSION` in `.env.example`, such as `1.1.0`:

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
   GEOLOC_MAP_VERSION=1.1.0
   SERVER_NAME=carte.example.com
   APP_SECRET=the-64-characters-printed-by-openssl
   GEOLOC_CONFIG_STORAGE=database
   GEOLOC_ENCRYPTION_KEY=the-43-characters-of-the-generated-key
   ADMIN_PASSWORD_HASH='$2y$13$the-rest-of-the-printed-hash'
   ```

   The other lines of `.env` are optional and commented out. Each one is described in [Environment variables](#environment-variables). The key can be written to a file of the data volume instead of `.env` (see [Key file](operations.md#key-file)).

3. Start the containers, then read the import line of the logs:

   ```bash
   docker compose up -d
   docker compose logs php | grep "Initial"
   ```

   Without `GEOLOC_OBJECTS`, the base starts empty and the logs show `Initial import skipped: GEOLOC_OBJECTS holds no map to import.` Caddy obtains the certificate of the domain at this first start (see [HTTPS](#https)).

   Open `https://carte.example.com/admin/login` and enter the password. The page `Cartes` offers to create the first map. A map answers at `https://carte.example.com/<name of the map>`.

### After the install

Restrict `/admin` to your network if it does not need to be public (see [Restrict /admin to an internal network](operations.md#restrict-admin-to-an-internal-network)), and send the backups out of the server (see [Copies outside the server](operations.md#copies-outside-the-server)).

To start from maps that already exist in a JSON file, put the file in `config/geoloc.json` and add `GEOLOC_OBJECTS=/etc/geoloc-map/geoloc.json` to `.env` before the first start (see [Initial import](#initial-import)). With the key and the hash in variables, the first start copies its maps into the base. With the setup page, the first start has no key yet and skips the copy, and the page does not run it: once the setup is saved, restart the container (`docker compose restart`, or `Restart` on the container in Portainer), and that start copies the maps.

`docker compose down` stops the containers and keeps the volumes. Never run `docker compose down -v` on a server you keep: it deletes the base, the backups, the key file and the certificates (see [Back up the server files](operations.md#back-up-the-server-files)).

### The setup address

In `database` mode, while the installation is [not configured yet](#not-configured-yet), each start of the `php` service ends its startup steps with two lines like these:

```
Setup address, valid until the next start: https://carte.example.com/admin/setup?token=3vJ1q0bS0kq3...
Open it in a browser: the setup page generates the encryption key and asks the administrator password.
```

The second line says what the page asks: the key and the password, the password only when a key is set, the key only when a hash is set. When the data volume already holds encrypted data, in the base or in `backups/`, the page asks the key this data was encrypted with instead of generating one (see [Setup page](administration.md#setup-page)). When the key file `encryption.key` exists but holds no usable key (it cannot be read, its content is not a key, or it is a link to a missing file), the line says so instead: the page never replaces this file and saves nothing until it is fixed or removed.

- The address works until the setup is saved, or until the next start. Each start writes a new address and the previous ones stop working: use the last line of the logs. The `scheduler` service and the one-off containers that run a console command never write one.
- The address takes the host and the port of the first address of `SERVER_NAME`. When the browser reaches the site at another address, change them in the address: with `HTTPS_PORT=8443`, add `:8443` after the host; behind a reverse proxy, use the public domain of the site. When `SERVER_NAME` names no host, such as `:80`, the address holds `YOUR-DOMAIN` and a third line asks to replace it.
- The page needs HTTPS. A valid address that reaches the application over HTTP answers 403 with the page `Adresse de configuration désactivée`, and stops working: the token travelled in clear. The page and its log line say to serve the site over HTTPS, and to set `TRUSTED_PROXIES` behind a reverse proxy that handles HTTPS (see [Behind a reverse proxy](operations.md#behind-a-reverse-proxy)), then restart the container to get a new address. Without `TRUSTED_PROXIES`, every new address is disabled the same way.
- Without the token, with the token of an earlier start, or once the setup is saved, `/admin/setup` answers 404 like an unknown page.
- The restriction of `/admin` to an internal network applies to `/admin/setup` too (see [Restrict /admin to an internal network](operations.md#restrict-admin-to-an-internal-network)): open the address from that network, or add the restriction after the setup.
- The token appears in the start line only: Caddy writes `token=REDACTED` in its access log, in the address of the request, in the address of its redirect to HTTPS and in the `Referer` header, and the page drops the token from the address bar as soon as it opens. The page `Adresse de configuration désactivée` sends no `Referer` at all. A reverse proxy in front of the container can log the whole address, though. Until the setup is saved, whoever reads these logs, or the logs of the container, can open the page: keep them private.
- The page writes the key to the key file `encryption.key` of the data volume (see [Key file](operations.md#key-file)), then the hash in the table `administrator_password` of the base. The application leaves the state not configured yet at once, without a restart, and logs `Administration configured.` in the channel `admin_authentication`. The page imports nothing: restart the container once to run the initial import of `GEOLOC_OBJECTS` skipped without a key (see [Initial import](#initial-import)).

## Without administration

In `json` mode, the application serves the maps of `GEOLOC_OBJECTS`, read at each start. It stores nothing, needs no key, and every path under `/admin` answers 404. The format of the maps is in the [Configuration guide](configuration.md).

1. Follow step 1 of [With `docker compose`](#with-docker-compose), then write the maps in `config/geoloc.json`, starting from the example of the repository. The file can hold API keys: keep it readable by you only.

   ```bash
   curl -fsSL -o config/geoloc.json https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/geoloc.example.json
   chmod 600 config/geoloc.json
   ```

2. Fill `.env`:

   ```bash
   GEOLOC_MAP_VERSION=1.1.0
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
| `GEOLOC_MAP_VERSION` | none, required | Compose | Version of the image `nicolascodemate/geoloc-map`, such as `1.1.0`. See [Image version](#image-version). |
| `SERVER_NAME` | `localhost` | Caddy, and the e-mails of the backups | Domain name of the site, such as `carte.example.com` (`https://carte.example.com` works too). Caddy obtains the certificate of this name (see [HTTPS](#https)). With `:80` or an `http://` address, `/admin` answers 403. The backup e-mails name the instance after it, and the [setup address](#the-setup-address) is built from it. |
| `APP_SECRET` | none, required | Both modes | Secret of the application, such as the output of `openssl rand -hex 32`. Empty, the container starts, but every map page answers 500 and the logs show `A non-empty secret is required.` Without the line, the image uses a public value. |
| `GEOLOC_CONFIG_STORAGE` | `json` | Both modes | `json` or `database`. Any other value stops the container. See [Configuration storage mode](#configuration-storage-mode). |
| `GEOLOC_OBJECTS` | empty | `json`: every start. `database`: the first start only | The maps, as inline JSON or the path of a `.json` file in the container, such as `/etc/geoloc-map/geoloc.json`. In `database` mode, it fills an empty base once and is ignored after. See [Initial import](#initial-import) and the [Configuration guide](configuration.md). |
| `GEOLOC_DATA_DIR` | `var/data` (`/app/var/data` in the image) | `database` only | Directory of the SQLite base, of `backups/` and of the key file `encryption.key`. A relative path starts from `/app`. Keep it unset: `compose.yaml` mounts the volume `geoloc_data` there. See [Data directory](#data-directory). |
| `GEOLOC_ENCRYPTION_KEY` | empty | `database` only | Key that encrypts the query parameters stored in the base. Empty: the key file `encryption.key` of the data directory is read instead (see [Key file](operations.md#key-file)). Without a key in either place, the container starts [not configured yet](#not-configured-yet) and serves no map, until the [setup page](#the-setup-address) writes the key file. A malformed key stops the container. See [Encryption key](operations.md#encryption-key). |
| `ADMIN_PASSWORD_HASH` | empty | `database` only | Hash of the administrator password. Empty: the hash stored in the base, which the [setup page](#the-setup-address) writes, is read instead (see [Startup in `database` mode](#startup-in-database-mode)). Without a hash in either place, every path under `/admin` answers 404, except the setup page. A malformed hash stops the container. See [Generate the password hash](#generate-the-password-hash). |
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

Set the hash in `.env`, between single quotes, then recreate the container with `docker compose up -d`. A new password follows the same steps: a hash in `ADMIN_PASSWORD_HASH` is used instead of the hash stored in the base. When the hash is removed from `.env`, the hash stored in the base is used. Without one, `/admin` answers 404 again, also for an administrator who was logged in, and the next start writes a [setup address](#the-setup-address) that asks a new password.

## The `config` folder

`compose.yaml` mounts the folder `config`, next to it, read-only on `/etc/geoloc-map`, in the `php` and `scheduler` services. It holds the optional files of the installation, each one named by a variable of `.env`:

| File | Use | Line of `.env` |
|------|-----|----------------|
| `config/geoloc.json` | The maps of the `json` mode, or of the initial import (see [Without administration](#without-administration)). | `GEOLOC_OBJECTS=/etc/geoloc-map/geoloc.json` |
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
- `database`: the maps of a SQLite base, filled from `GEOLOC_OBJECTS` once, then edited under `/admin`. The base stores the query parameters of the objects encrypted with the encryption key.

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

At each start, the container entrypoint runs these steps, the fourth one in the `php` service only:

1. `app:configuration:prepare-source` checks `GEOLOC_CONFIG_STORAGE`, then checks the encryption key (see [Encryption key](operations.md#encryption-key)), the password hash (see [Generate the password hash](#generate-the-password-hash)), `GEOLOC_BACKUP_RETENTION_COUNT` (see [Retention](operations.md#retention)) and `GEOLOC_BACKUP_DESTINATIONS` (see [Copies outside the server](operations.md#copies-outside-the-server)), `GEOLOC_BACKUP_EMAIL_RECIPIENTS`, `GEOLOC_BACKUP_EMAIL_SENDER` and `MAILER_DSN` (see [By e-mail](operations.md#by-e-mail)), and creates the data directory when it is missing. A malformed key, in the variable or in the key file, and a key file that cannot be read stop the container. A malformed hash, in the variable or in the base, stops the container too, and so does a base that cannot be read. A missing key or hash does not: the container starts [not configured yet](#not-configured-yet). A `GEOLOC_BACKUP_RETENTION_COUNT` that is not a whole number of 2 or more stops the container. A `GEOLOC_BACKUP_DESTINATIONS` entry that cannot be read stops the container, and so do invalid e-mail settings when `GEOLOC_BACKUP_EMAIL_RECIPIENTS` is set (see [By e-mail](operations.md#by-e-mail)). The message names the entry by its position and never quotes it:

   ```
   GEOLOC_BACKUP_DESTINATIONS entry 1: unknown scheme "ftp", accepted: sftp, s3. Expected formats: "sftp://user:password@host:22/path", "sftp://user@host/path?private_key=/absolute/path/to/key", "s3://access-key-id:secret@bucket/prefix?region=eu-west-3", or "s3://access-key-id:secret@bucket/prefix?endpoint=https://s3.example.com" for an S3-compatible storage. See docs/operations.md, section "Copies outside the server".
   ```

   This step never connects to a destination or to the mail server: a wrong password, a missing directory or an unreachable host shows after the first send, on the `Sauvegardes` page and in the logs. It never quotes the key or the hash either: its messages name the variable, the file or the table. It then logs a warning, and the start goes on, when the data directory is not a mount point (see [Data directory](#data-directory)) or when other users of the server can read the key file (see [Key file](operations.md#key-file)).
2. The Doctrine migrations create or update the tables of the base, in every state, with or without a key. The first start of a version with encryption also encrypts the query parameters already stored in clear. That needs the key: without one, the migration stops the container with `The query parameters stored before encryption cannot be encrypted: the encryption key is missing or invalid.` (see [Upgrade from a version without encryption](#upgrade-from-a-version-without-encryption)).
3. `app:configuration:import-initial` runs the initial import, which checks `GEOLOC_OBJECTS` with the rules of every import (see [Initial import](#initial-import)), then writes the first backup of the configuration (see [Backups](operations.md#backups)). With `GEOLOC_BACKUP_DESTINATIONS` or `GEOLOC_BACKUP_EMAIL_RECIPIENTS`, a start that writes this backup sends it before the website starts: an unreachable destination makes the start longer, and never stops it. Without a usable key, the import is skipped and the start goes on.
4. `app:setup:prepare-address`, while the installation is [not configured yet](#not-configured-yet), writes a new token and prints the [setup address](#the-setup-address). The data directory keeps only the SHA-256 of the token, in the file `setup-token.sha256`. Once configured, the command deletes this file and prints nothing. When the base cannot be read or the file cannot be written, it logs a line that starts with `No setup address: `, and the start goes on without an address.

Every `doctrine:migrations:*` command, at startup or run by hand, turns off the SQLite foreign keys while it runs. A migration that rebuilds a table then cannot delete the time rules and objects of the maps.

### Not configured yet

Without a key or without a hash, the container starts anyway, in the state called not configured yet (« à configurer »). `app:configuration:prepare-source` logs one line that says what is missing, and the `php` service then writes a [setup address](#the-setup-address) whose page sets it:

| Missing | Maps | `/admin` | Line of the logs |
|---------|------|----------|------------------|
| The hash | Served | 404, except the setup page | `Administration disabled: no password hash in ADMIN_PASSWORD_HASH nor in the "administrator_password" table of the base. The maps are served. To set the administrator password, open the "Setup address" printed in the logs of the web container (see docs/installation.md, section "Not configured yet").` |
| The key | None: every map answers 404 | 404, except the setup page | `Not configured yet: no encryption key in GEOLOC_ENCRYPTION_KEY nor in the key file "/app/var/data/encryption.key". No map is served. To set the key, open the "Setup address" printed in the logs of the web container (see docs/installation.md, section "Not configured yet").` |
| Both | None: every map answers 404 | 404, except the setup page | `Not configured yet: no encryption key in GEOLOC_ENCRYPTION_KEY nor in the key file "/app/var/data/encryption.key", and no password hash in ADMIN_PASSWORD_HASH nor in the "administrator_password" table of the base. No map is served. To set the key and the administrator password, open the "Setup address" printed in the logs of the web container (see docs/installation.md, section "Not configured yet").` |

A key without a hash is the `database` mode without administration: the maps are served, edited with `app:configuration:import` (see [From the console](administration.md#from-the-console)), and backed up. Each start of such an installation also writes a setup address that sets the administrator password: whoever reads the logs of the container can open it. Keep these logs private, or set the hash (see [Generate the password hash](#generate-the-password-hash)).

Without a key, nothing can be decrypted or encrypted:

- The migrations run, the initial import is skipped (see [Initial import](#initial-import)), and the base keeps its maps.
- The `scheduler` service writes no backup: each run logs `Scheduled configuration backup skipped: ` followed by the reason, such as the message of a missing key (see [Generate a key](operations.md#generate-a-key)), and stores no result.
- `app:configuration:import` refuses to run, with the message of a missing key (see [Generate a key](operations.md#generate-a-key)).

To leave the state, either:

- Open the setup address of the last start (see [The setup address](#the-setup-address)). The page writes what is missing, and the application leaves the state at once, without a restart.
- Or set the key in `GEOLOC_ENCRYPTION_KEY`, or write it to the key file (see [Key file](operations.md#key-file)), and set the hash (see [Generate the password hash](#generate-the-password-hash)). A key file written while the container runs is used at once. A change of `.env` needs `docker compose up -d`.

Without a key, the start skipped the initial import: once the key is set, restart the container (`docker compose restart`) so that a start runs it.

A key file that becomes malformed or unreadable while the container runs, or a stored hash that becomes malformed, counts as missing at once, as in the table above: the next start stops on it, with the message that names the file or the table.

### Initial import

The initial import copies the maps of `GEOLOC_OBJECTS` into the base, once:

- When the base already holds at least one map, the import does nothing and `GEOLOC_OBJECTS` is ignored. The changes made in the base are kept across restarts.
- When the base is empty, the import checks every value of `GEOLOC_OBJECTS` with the same rules as the import from the administration or the console (see [Values that refuse the import](configuration.md#values-that-refuse-the-import)). If one value is refused, no map is written and the base stays empty. Otherwise, all maps are written in one transaction.
- When `GEOLOC_OBJECTS` is empty or holds an empty list, the import does nothing and the base stays empty.
- When `GEOLOC_OBJECTS` cannot be read (variable missing, file missing, invalid JSON), no map is written and the base stays empty.
- The container starts in every case. A map that is not in the base answers 404. While the base is empty, every start runs the import again. To fill the base, correct `GEOLOC_OBJECTS` and recreate the container (`docker compose up -d` after a change in `.env`, `docker compose restart` after a change of `config/geoloc.json`), or import a corrected file from the administration or the console (see [Export and import](administration.md#export-and-import)).

The import writes one of these lines in the container logs. Before it, each warning and each error is logged on its own line: `Initial import: configuration warning: ` or `Initial import: configuration error: `, then the French message (see [Messages of the import](configuration.md#messages-of-the-import)).

| Log line | Base after the import |
|----------|-----------------------|
| `Initial import done: the maps of GEOLOC_OBJECTS are now stored in the database.` | Holds the maps of `GEOLOC_OBJECTS` |
| `Initial import skipped: the database already holds maps, GEOLOC_OBJECTS is ignored.` | Unchanged |
| `Initial import skipped: GEOLOC_OBJECTS holds no map to import.` | Empty |
| `Initial import aborted: GEOLOC_OBJECTS holds invalid values, no map was imported. The errors are logged above.` | Empty |
| `Initial import aborted: GEOLOC_OBJECTS cannot be read, no map was imported. The error is logged above.` | Empty |
| `Initial import skipped until a start with a usable encryption key: ` followed by the reason, such as the message of a missing key (see [Generate a key](operations.md#generate-a-key)) | Unchanged, until a start with a key (see [Not configured yet](#not-configured-yet)) |

After an import, and at a start where the base holds maps but `backups/` holds no backup (the first start of an installation upgraded from a version without backups), the command writes an `Initial` backup (see [Backups](operations.md#backups)) and logs one more line:

| Log line | Meaning |
|----------|---------|
| `Initial backup written: <backup id>.` | The backup is written. |
| `Initial backup skipped: the configuration is identical to backup <backup id>.` | The newest backup already holds this configuration, for example when the base file was deleted but `backups/` kept. |
| `Initial backup skipped: the configuration holds no map.` | Nothing to save. |
| `Initial backup failed: the error is logged.` | No backup. The maps are imported anyway and the container starts. |

Once the base holds maps, it is the reference: the application serves the maps of the base, and a change in the base is visible at the next request, without a restart. To load a new `GEOLOC_OBJECTS` file into the base, import it from the administration or the console (see [Export and import](administration.md#export-and-import)): the import replaces every map, and the base does not need to be deleted.

A `GEOLOC_OBJECTS` that works in `json` mode can be refused by the import, and the base then stays empty (see [A `GEOLOC_OBJECTS` that the `json` mode accepts can be refused](configuration.md#a-geoloc_objects-that-the-json-mode-accepts-can-be-refused)).

### Redo the initial import

To load another file into a base that holds maps, import it from the administration or the console instead (see [Export and import](administration.md#export-and-import)): the import replaces every map, keeps the base, and shows a preview of the changes before anything is written. Redo the initial import only when the base itself must go.

Deleting the base loses every change made in it. Back it up first, or export the configuration (see [Back up the server files](operations.md#back-up-the-server-files)). To go back to an earlier configuration, restore one of its backups instead (see [Restore](operations.md#restore)).

The base also holds the password hash stored in the table `administrator_password`: deleting the base deletes it. With `ADMIN_PASSWORD_HASH` empty, `/admin` then answers 404, and the next start writes a setup address that asks the password again (see [Not configured yet](#not-configured-yet)).

The volume also holds the backups of the configuration (`backups/`), the imports waiting for a confirmation (`pending-imports/`) and the key file `encryption.key` when you use it. Deleting the whole volume deletes them too. To keep them, delete only the three base files:

```bash
docker compose stop
docker compose run --rm --no-deps --entrypoint sh php -c 'rm -f /app/var/data/geoloc-map.sqlite /app/var/data/geoloc-map.sqlite-wal /app/var/data/geoloc-map.sqlite-shm'
docker compose up -d
```

The start finds an empty base, so the import runs again from `GEOLOC_OBJECTS`.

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

This section moves a deployment that serves its maps from `GEOLOC_OBJECTS` (`json` mode) to the `database` mode, so that you edit them in `/admin`. `GEOLOC_OBJECTS` is read once, to fill the base. It stays in place until the last step, so that going back stays possible (see [Roll back](#roll-back)).

A deployment that still runs from a clone of the repository with `compose.prod.yaml` moves to `compose.yaml` first, in `json` mode: see [Move from `compose.prod.yaml`](#move-from-composeprodyaml).

1. Note what runs now, and keep a copy of the settings. A tag can move (`main` with each push to the `main` branch, `latest` with each release, `X.Y` and `X` with each release of their line, see [Image version](#image-version)), a digest does not, so the digest is what lets you pull the same image again:

   ```bash
   docker image inspect --format '{{index .RepoDigests 0}}' "$(docker inspect --format '{{.Image}}' "$(docker compose ps -q php)")"
   cp -p .env .env.before-database
   cp -p config/geoloc.json config/geoloc.json.before-database
   ```

   Skip the `geoloc.json` copy when `GEOLOC_OBJECTS` holds the JSON itself.

2. Choose the new image: a version that has the `database` mode (see [Image version](#image-version)). Change `GEOLOC_MAP_VERSION` in `.env`, then download the image. The running container keeps its image until step 5:

   ```bash
   docker compose pull
   ```

3. Add the three variables of [With the key and the hash in variables](#with-the-key-and-the-hash-in-variables) to `.env`: `GEOLOC_CONFIG_STORAGE=database`, `GEOLOC_ENCRYPTION_KEY` and `ADMIN_PASSWORD_HASH`, generated with the same commands. Leave `GEOLOC_OBJECTS` as it is.

4. Check the maps before the switch (optional). A `GEOLOC_OBJECTS` that works in `json` mode can be refused by the import, and the base then stays empty: every map would answer 404 until you correct it (see [A `GEOLOC_OBJECTS` that the `json` mode accepts can be refused](configuration.md#a-geoloc_objects-that-the-json-mode-accepts-can-be-refused)). This one-off container runs the same import on a throwaway base in `/tmp` with the new image. The running container, the volume and the destinations of the backups are not touched:

   ```bash
   docker compose run --rm --no-deps -e GEOLOC_DATA_DIR=/tmp/geoloc-check -e GEOLOC_BACKUP_DESTINATIONS= -e GEOLOC_BACKUP_EMAIL_RECIPIENTS= --entrypoint sh php -c 'SHELL_VERBOSITY=0 bin/console app:configuration:prepare-source > /dev/null && bin/console doctrine:migrations:migrate --no-interaction > /dev/null && bin/console app:configuration:import-initial'
   ```

   Expect `Initial import done: the maps of GEOLOC_OBJECTS are now stored in the database.`, then `Initial backup written: ...`. An `Initial import aborted` line comes after the `Initial import: configuration error: ` lines that explain it: correct `GEOLOC_OBJECTS` first (see [Messages of the import](configuration.md#messages-of-the-import)). In `database` mode the command exits with code 0 whatever `GEOLOC_OBJECTS` holds: read its lines. In `json` mode it imports nothing and exits with code 1.

5. Start the new image. Recreate the container (`restart` keeps the old image and environment), then read the import lines:

   ```bash
   docker compose up -d
   docker compose logs php | grep "Initial"
   ```

   The first start imports the maps once and writes the first backup:

   ```
   Initial import done: the maps of GEOLOC_OBJECTS are now stored in the database.
   Initial backup written: 20261207T143450.335904Z-initial-2maps.
   ```

   Any other line is explained in [Initial import](#initial-import).

6. Check the public maps first, then the administration. Each map must answer 200 at its address, as before the switch:

   ```bash
   curl -s -o /dev/null -w '%{http_code}\n' https://carte.example.com/my_car
   ```

   Then open `https://carte.example.com/admin/login`: the page `Cartes` lists the same maps.

7. Once the maps are right, remove `GEOLOC_OBJECTS` from `.env`, keep `config/geoloc.json` as a copy, then recreate the container. The base is now the reference: the next starts log `Initial import skipped: the database already holds maps, GEOLOC_OBJECTS is ignored.` and the maps still answer 200.

   ```bash
   docker compose up -d
   ```

From now on, a change of `geoloc.json` has no effect: edit the maps in the administration, or import a file (see [Export and import](administration.md#export-and-import)).

### Roll back

Going back to the `json` mode means serving the maps from a file again. The changes made in the administration are in the base, not in your old `geoloc.json`: export them first.

1. Export the configuration to `config/geoloc.json`. The file holds the query parameters in clear: keep it readable by you only. The export is refused when an object cannot be decrypted (see [Wrong key](operations.md#wrong-key)):

   ```bash
   (umask 077 && docker compose exec -T php bin/console app:configuration:export > config/geoloc.json)
   chmod 600 config/geoloc.json
   ```

   The `umask` applies to a new file only: `chmod` also covers an existing `geoloc.json`, which the export overwrites.

2. Name the file in `.env`: `GEOLOC_OBJECTS=/etc/geoloc-map/geoloc.json`.

3. Choose the image, then recreate the container:

   - To keep the new image, set `GEOLOC_CONFIG_STORAGE=json` (or remove the line). `ADMIN_PASSWORD_HASH` is then ignored, the key file and the base are not read, and `/admin` answers 404.
   - To go back to the image noted in step 1 of the migration, set its tag and digest in `GEOLOC_MAP_VERSION`, such as `GEOLOC_MAP_VERSION=1.0.0@sha256:...` with the digest printed by that step. The older image does not read the database variables, so it ignores them.

   ```bash
   docker compose up -d
   ```

4. Check that each map answers 200 and that `/admin/login` answers 404.

An image older than the `database` mode ignores `timeSlots`: it reads a rule that has them as open from `00:00` to `23:59` on its days. Before going back to such an image, replace the `timeSlots` of the exported file with one `startTime` and one `endTime`. A rule with a single slot is exported with `startTime` and `endTime`, so only the rules with several slots are concerned.

The volume keeps the base and the backups. If you go back to `database` later, the base still holds its maps and `GEOLOC_OBJECTS` is ignored: import the current file to bring the base up to date (see [Export and import](administration.md#export-and-import)).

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

The version lives in `.env` only: `compose.yaml` stays the same from one version to the next.

### Image version

`latest` names the last release, and moves with each new one. `main` is the development image: it moves with each push to the `main` branch and holds changes not released yet. With either, two servers started a month apart can run different code. For a deployment you keep, pin a version in `GEOLOC_MAP_VERSION`. The CI publishes `X.Y.Z`, `X.Y`, `X` and `latest` for each `v*` git tag. Read the available tags on [Docker Hub](https://hub.docker.com/r/nicolascodemate/geoloc-map/tags). `X.Y.Z` never changes. `X.Y` and `X` follow the latest tag of their line. To pin the exact image, add its digest after the tag: `GEOLOC_MAP_VERSION=1.1.0@sha256:...`.

To see which image each service runs:

```bash
docker compose ps --format '{{.Service}} {{.Image}}'
```

An image older than the `database` mode does not know `GEOLOC_CONFIG_STORAGE` and ignores it. Check that an image has the mode before you pin it: the command lists `app:configuration:export`, `app:configuration:import` and `app:configuration:import-initial` for a version that has it, and answers `There are no commands defined` for an older one:

```bash
docker run --rm --entrypoint php nicolascodemate/geoloc-map:<version> bin/console list app:configuration
```

### Upgrade from a version without encryption

1. Generate a key (see [Generate a key](operations.md#generate-a-key)) and set it in `.env` before you pull the new image. In `database` mode, without a key, the migration that encrypts the stored query parameters stops the new image at its start (see [Startup in `database` mode](#startup-in-database-mode)).
2. Take a copy of the base (see [Back up the server files](operations.md#back-up-the-server-files)).
3. Pull the new image and start it. At the first start, a migration encrypts the query parameters already stored. SQLite overwrites the space freed by the values in clear, so the base file does not keep them.
4. Run `app:encryption:verify`.

The copies of the base taken before the upgrade still hold the query parameters in clear: delete them, or keep them in a place as safe as the key.

The previous image cannot read the encrypted values, and the migration cannot be reverted: decrypting would write the secrets back in clear. To go back to the previous image, stop the container, then either restore the copy taken in step 2 (see [Restore the server files](operations.md#restore-the-server-files)) and start the previous image, or delete the base and start the previous image, which runs the initial import from `GEOLOC_OBJECTS` again (the changes made in the base are lost).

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

6. Check the maps, and `/admin/login` in `database` mode. In `database` mode, the logs show `Initial import skipped: the database already holds maps, GEOLOC_OBJECTS is ignored.` when the base was found.

The old file kept the certificates in the volumes `caddy_data` and `caddy_config`, which the new file does not use: Caddy obtains a new certificate at the first start. Once the site works, delete them with `docker volume rm caddy_data caddy_config`, then delete the clone.

## Troubleshooting

| Symptom | Cause and fix |
|---------|---------------|
| `docker compose` stops with `Set GEOLOC_MAP_VERSION in .env` | `.env` is missing, is not next to `compose.yaml`, or has no `GEOLOC_MAP_VERSION` line. |
| `docker compose pull` answers `manifest unknown` or `not found` | The version of `GEOLOC_MAP_VERSION` is not published: check the tags on [Docker Hub](https://hub.docker.com/r/nicolascodemate/geoloc-map/tags). |
| The container stops at startup | `docker compose logs php` names the variable, the file or the table: a malformed key, a key file that cannot be read, a malformed hash, an invalid destination, or a base from a version without encryption started without a key. See [Startup in `database` mode](#startup-in-database-mode). |
| The logs show `Not configured yet` or `Administration disabled` | The key or the password hash is missing, in the variable and in the data volume. Open the last setup address of the logs (see [The setup address](#the-setup-address)), or set them in variables (see [Not configured yet](#not-configured-yet)). |
| The logs show no `Setup address` line | The installation is configured, the mode is `json`, or the line starts with `No setup address: ` and gives the reason. Search the logs of the `php` service, not of `scheduler`. See [The setup address](#the-setup-address). |
| The setup address answers 404 | The address of an earlier start (use the last line of the logs), a host or a port that reach another site, or the setup is already saved: log in at `/admin/login`. See [The setup address](#the-setup-address). |
| The setup address answers 403 with `Adresse de configuration désactivée` | The address reached the application over HTTP, so it is disabled: serve the site over HTTPS (behind a reverse proxy, set `TRUSTED_PROXIES`, see [Behind a reverse proxy](operations.md#behind-a-reverse-proxy)), then restart the container and use the new address. |
| The logs show `is not a mount point` | The data directory is not on a volume: an update would lose the base and the key file. See [Data directory](#data-directory). |
| Every map page answers 500 | `APP_SECRET` is empty: set it, then run `docker compose up -d`. |
| The browser warns about the certificate | The DNS record does not point to the server yet, the ports 80 and 443 are closed, or the limit of Let's Encrypt is reached: read `docker compose logs php \| grep -i certificate` (see [HTTPS](#https)). |
| `docker compose up` answers `port is already allocated` | Another web server uses the ports 80 or 443: stop it, or use [other ports](#other-ports). |
| A change of `.env` has no effect | `docker compose restart` keeps the old environment: run `docker compose up -d`. |
| A change of `config/geoloc.json` has no effect | In `json` mode, run `docker compose restart`. In `database` mode, the file is read once: import it instead (see [Export and import](administration.md#export-and-import)). |
| A map answers 404 | The name is case-sensitive. In `database` mode, the base may be empty after a refused import: read the `Initial import` lines of the logs (see [Initial import](#initial-import)). Without a key, every map answers 404 (see [Not configured yet](#not-configured-yet)). |
| `/admin` answers 404 | The mode is `json`, no key is usable, or no hash is set, in `ADMIN_PASSWORD_HASH` or in the base. The start logs what is missing, and the setup address that sets it (see [Not configured yet](#not-configured-yet)). |
| `/admin` answers 403 with `Connexion sécurisée requise` | The request reached the application over HTTP: behind a reverse proxy, set `TRUSTED_PROXIES` (see [Behind a reverse proxy](operations.md#behind-a-reverse-proxy)). |
