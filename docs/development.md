# Development

This guide runs the application from a clone of the repository, to change its code. To install it on a server, use the published image instead (see the [Installation guide](installation.md)).

- [Start the stack](#start-the-stack): the containers, the ports and the local settings.
- [Make targets](#make-targets) and [Tests](#tests).
- [E-mails](#e-mails) and [Xdebug](#xdebug).
- [Build the production image](#build-the-production-image) and test it like an operator.
- [CI pipeline](#ci-pipeline) and [Check the links](#check-the-links) of the documentation.

## Start the stack

Docker Engine with the Compose plugin and `make` are the only requirements: PHP runs in the containers.

```bash
git clone https://github.com/nicolas-codemate/geoloc-map.git
cd geoloc-map
make start
```

`make start` builds the development image, then starts it. `make up` starts it again without a build. The stack uses `compose.yaml` and `compose.override.yaml`: the clone is mounted on `/app`, and the FrankenPHP worker restarts when a file changes.

| Port of the host | Use |
|------------------|-----|
| `8080` | HTTP, redirected to HTTPS |
| `4443` | HTTPS: open `https://localhost:4443/` |
| `8443` (UDP) | HTTP/3 |

The ports are variables of the `Makefile`. When another project already uses one of them, give another value on the command line, such as `make up HTTP3_PORT=8444`.

The application reads the Symfony files `.env` and `.env.local` of the clone. `.env` is committed and holds the default values only: put your own values, such as `GEOLOC_OBJECTS` or the variables of the `database` mode, in `.env.local`, which git ignores. The variables are described in [Environment variables](installation.md#environment-variables). In `database` mode, the container starts without a key or a hash, but serves no map and answers 404 under `/admin` until both are set (see [Not configured yet](installation.md#not-configured-yet)). Set them from the setup address of `make logs`, with the port `4443` added after `localhost` (see [The setup address](installation.md#the-setup-address)), or generate them with the entrypoint turned off:

```bash
docker compose run --rm --no-deps --entrypoint php php bin/console app:encryption:generate-key
docker compose run --rm --no-deps --entrypoint php php bin/console security:hash-password
```

`/app/var` is an anonymous volume: the base survives `docker compose restart`, but not `docker compose down` followed by `up`. The data directory is therefore not a mount point, and each start in `database` mode logs `The data directory "/app/var/data" is not a mount point`: expected in development.

On Linux, the files created by the container belong to `root`. If you cannot edit some files of the clone after the first start, take them back:

```bash
docker compose run --rm php chown -R $(id -u):$(id -g) .
```

### Trust the local certificate

Caddy signs the certificate of `localhost` with its own authority, which the host does not trust. Add the authority to the trust store of the host:

```bash
# Mac
docker cp $(docker compose ps -q php):/data/caddy/pki/authorities/local/root.crt /tmp/root.crt && sudo security add-trusted-cert -d -r trustRoot -k /Library/Keychains/System.keychain /tmp/root.crt
# Linux
docker cp $(docker compose ps -q php):/data/caddy/pki/authorities/local/root.crt /usr/local/share/ca-certificates/root.crt && sudo update-ca-certificates
# Windows
docker compose cp php:/data/caddy/pki/authorities/local/root.crt %TEMP%/root.crt && certutil -addstore -f "ROOT" %TEMP%/root.crt
```

### HTTPS and `/admin`

The administration refuses HTTP: `/admin` answers 403 with `Connexion sécurisée requise` to a request that reaches the application over HTTP. The development stack also serves `http://php`, the address of the container on the Docker network: with the administration enabled, `/admin` answers 403 there. Use `https://localhost:4443`.

## Make targets

`make help` lists them. `c=` passes arguments to the command behind the target.

| Target | Effect |
|--------|--------|
| `make build` | Builds the development image, without the cache. |
| `make build-prod` | Builds the production image under the published tag (see [Build the production image](#build-the-production-image)). |
| `make up` | Starts the containers in the background. |
| `make start` | `make build`, then `make up`. |
| `make xon`, `make xoff` | Start the containers with Xdebug turned on or off (see [Xdebug](#xdebug)). |
| `make down` | Stops the containers and keeps the volumes. |
| `make logs` | Follows the logs. |
| `make sh`, `make bash` | Opens a shell in the `php` container. |
| `make test` | Runs PHPUnit, such as `make test c="--group slow --stop-on-failure"`. |
| `make test-backup-destinations` | Starts the SFTP and S3 test servers, then runs the tests of the group `backup-destinations` against them. |
| `make composer` | Runs Composer, such as `make composer c="req symfony/orm-pack"`. |
| `make vendor` | Installs the packages of `composer.lock`, without the development packages. |
| `make sf` | Runs a console command, such as `make sf c=about`. |
| `make cc` | Clears the cache. |

## Tests

`make test` runs PHPUnit in the `php` container, with `APP_ENV=test`. The tests get their encryption key from `phpunit.dist.xml`. The tests of the group `backup-destinations` need real servers: `make test` marks them as skipped.

The tests that start a real process (a fake SMTP server, a process that holds a lock, a console command) are in the group `slow`. `make test c="--exclude-group slow"` skips them for a quick run. The CI runs every group.

`make test-backup-destinations` starts two test servers of `compose.override.yaml`, under the profile `backup-destinations`: `sftp` (`atmoz/sftp`) and `s3` (`adobe/s3mock`). Then it runs the tests of that group against them. The keys under `tests/Fixtures/backup_destinations/` are for these containers only: never use them elsewhere.

`tests/Unit/FrenchTypographyTest.php` scans the French texts of `templates/`, `src/` and `assets/admin/`. In a French text, a narrow no-break space (U+202F) goes before `:`, `;`, `?` and `!` and inside `«` and `»`, and `…` replaces three dots. Type the character itself: a regular space fails the test.

## E-mails

`compose.override.yaml` starts a Mailpit service, `mailer`, that catches the e-mails instead of sending them. To test the backups by e-mail, set these lines in `.env.local`, then read the e-mails in the web interface of Mailpit (`docker compose port mailer 8025` gives its address):

```bash
MAILER_DSN=smtp://mailer:1025
GEOLOC_BACKUP_EMAIL_RECIPIENTS=admin@example.com
GEOLOC_BACKUP_EMAIL_SENDER=geoloc-map@example.com
```

## Xdebug

[Xdebug](https://xdebug.org/) is a debugger and profiler for PHP.

The development image currently ships without Xdebug: the latest release on PECL (3.5) refuses PHP 8.6, and Xdebug 3.6 is announced but not published yet. The `XDEBUG_MODE` setting and the steps below have no effect until Xdebug is installed again.

To install Xdebug in the development image, build it with the `INSTALL_XDEBUG` build argument:

```bash
docker compose build --build-arg INSTALL_XDEBUG=1 php
```

Once Xdebug 3.6 is published on PECL, change the default of `ARG INSTALL_XDEBUG` to `1` in the `Dockerfile` and delete the two paragraphs above.

Because it slows every request, the step-by-step debugger is off by default. `make xon` starts the containers with `XDEBUG_MODE=debug`, and `make xoff` turns it off again. Without `make`:

```bash
# Linux and Mac
XDEBUG_MODE=debug HTTP_PORT=8080 HTTPS_PORT=4443 HTTP3_PORT=8443 docker compose up --wait
# Windows
set XDEBUG_MODE=debug&& docker compose up --wait&set XDEBUG_MODE=
```

### PhpStorm

First, [create a PHP debug server configuration](https://www.jetbrains.com/help/phpstorm/creating-a-php-debug-server-configuration.html):

1. In the `Settings/Preferences` dialog, go to `PHP | Servers`.
2. Create a server:
   - Name: `php`, the name that `PHP_IDE_CONFIG` gives by default in `compose.override.yaml`.
   - Host: `localhost`.
   - Port: `4443`.
   - Debugger: `Xdebug`.
   - Check `Use path mappings`, with `/app` as the absolute path on the server.

Then:

1. In PhpStorm, open the `Run` menu and click `Start Listening for PHP Debug Connections`.
2. Add the `XDEBUG_SESSION=PHPSTORM` query parameter to the URL of the page to debug, or use [another trigger](https://xdebug.org/docs/step_debug#activate_debugger), such as [the Xdebug extension](https://xdebug.org/docs/step_debug#browser-extensions) of your browser.
3. For a console command, tell PhpStorm which [path mapping](https://www.jetbrains.com/help/phpstorm/zero-configuration-debugging-cli.html#configure-path-mappings) to use with `PHP_IDE_CONFIG`:

   ```bash
   XDEBUG_SESSION=1 PHP_IDE_CONFIG="serverName=php" php bin/console ...
   ```

### VS Code

1. Install the [PHP extension for VS Code](https://marketplace.visualstudio.com/items?itemName=DEVSENSE.phptools-vscode).
2. Add a [debug configuration](https://code.visualstudio.com/docs/debugtest/debugging-configuration#_launch-configurations) to `.vscode/launch.json`:

   ```json
   {
       "version": "0.2.0",
       "configurations": [
           {
               "name": "Listen for Xdebug",
               "type": "php",
               "request": "launch",
               "port": 9003,
               "pathMappings": {
                   "/app": "${workspaceFolder}"
               }
           }
       ]
   }
   ```

3. Use [Run and Debug](https://code.visualstudio.com/docs/debugtest/debugging#_start-a-debugging-session) and run `Listen for Xdebug`, with [the Xdebug extension](https://xdebug.org/docs/step_debug#browser-extensions) of your browser turned on.

### Check the installation

The version of Xdebug shows in the output of `php --version`:

```console
$ docker compose exec php php --version

PHP ...
    with Xdebug v3.x.x ...
```

## Build the production image

`make build-prod` builds the `frankenphp_prod` target of the `Dockerfile` under the tag of the published image, `nicolascodemate/geoloc-map:<version>`. The version is the value of `GEOLOC_MAP_VERSION` in `deploy/.env.example`; `v=` chooses another one:

```bash
make build-prod v=2.0.0
```

The tag differs from the tag of the development image, `geoloc-map:latest`, so the two images never replace each other.

To test the image as an operator runs it, use `deploy/compose.yaml` in a folder outside the clone. Compose names the volumes after the folder: a folder named `geoloc-map`, like the clone, would share the volumes of the development stack.

```bash
mkdir /tmp/geoloc-map-prod-test && cd /tmp/geoloc-map-prod-test
cp ~/geoloc-map/deploy/compose.yaml ~/geoloc-map/deploy/.env.example .
cp .env.example .env
mkdir config
```

Fill `.env` as in [Install](installation.md#install), with the version you built in `GEOLOC_MAP_VERSION` and `SERVER_NAME=localhost`. When the development stack runs, give other ports, such as `HTTP_PORT=8081`, `HTTPS_PORT=4444` and `HTTP3_PORT=4444`. Then start it without pulling:

```bash
docker compose up -d --pull never
curl -k https://localhost:4444/<name of a map>
```

Do not run `docker compose pull` in that folder: a version that is not published fails with `manifest unknown`, and a published one replaces your build. `docker compose down -v` removes the test volumes at the end.

## CI pipeline

Two GitHub Actions workflows run on the repository:

- `.github/workflows/ci.yml`, on each push and pull request to `main`: PHPStan (level 8), PHPUnit and `lint:container` on PHP 8.6, and the coverage on PHP 8.5, sent to Codecov.
- `.github/workflows/dockerhub.yml` builds the `frankenphp_prod` target for `linux/amd64` and `linux/arm64`, and pushes it to Docker Hub as `nicolascodemate/geoloc-map`. A push to `main` publishes the tag `main` only. A git tag `vX.Y.Z` publishes `X.Y.Z`, `X.Y`, `X` and `latest`; a tag with a suffix, such as `v2.0.0-rc1`, does not move `latest`.
- `.github/workflows/dockerhub-latest.yml`, started by hand from the Actions tab: points `latest` back at the image of the highest `vX.Y.Z` tag, without building anything. Use it when `latest` names another image. See [Image version](installation.md#image-version).

## Check the links

[lychee](https://lychee.cli.rs/) checks every link of the documentation, the anchors included, without network access:

```bash
docker run --rm -v "$PWD":/input:ro -w /input lycheeverse/lychee:latest \
  --offline --include-fragments --root-dir /input --no-progress README.md docs/*.md
```

Run it after you move or rename a section: the messages of some exceptions quote a guide and a section title, such as `docs/operations.md, section "Copies outside the server"`.
