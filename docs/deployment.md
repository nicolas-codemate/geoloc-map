# Deployment Guide

This guide explains how to deploy Geoloc-Map in production using the pre-built Docker image from DockerHub.

## Architecture Overview

```
GitHub Repository (main branch)
        ↓
    GitHub Actions (CI/CD)
        ↓
    Build & Push to DockerHub
        ↓
    nicolascodemate/geoloc-map:latest
        ↓
    Production Server (docker compose pull)
```

**Key Points:**
- ✅ Images are built automatically by GitHub Actions
- ✅ Production servers pull pre-built images (no build required)
- ✅ Faster deployments, guaranteed tested images
- ✅ Consistent across all environments

---

## Prerequisites

### On Production Server

- Docker Engine 20.10+ installed
- Docker Compose v2+ installed
- Domain name pointing to your server
- Ports 80 and 443 open
- Git installed (to clone compose files)

### Check Prerequisites

```bash
# Check Docker
docker --version

# Check Docker Compose
docker compose version

# Check ports are open
sudo netstat -tulpn | grep -E ':80|:443'
```

---

## Initial Deployment

### Step 1: Prepare the Server

```bash
# Create deployment directory
mkdir -p /opt/geoloc-map
cd /opt/geoloc-map

# Clone repository (for compose files and configs)
git clone https://github.com/nicolas-codemate/geoloc-map.git .

# Or download only necessary files
curl -O https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/compose.yaml
curl -O https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/compose.prod.yaml
curl -O https://raw.githubusercontent.com/nicolas-codemate/geoloc-map/main/geoloc.example.json
```

### Step 2: Create External Volumes

**Critical for Let's Encrypt certificate persistence:**

```bash
docker volume create caddy_data
docker volume create caddy_config
```

Verify volumes:
```bash
docker volume ls | grep caddy
```

### Step 3: Configure Environment

Create your production environment file:

```bash
nano .env.prod.local
```

**Minimal configuration:**
```bash
# Server configuration
SERVER_NAME=https://your-domain.example.com
APP_SECRET=$(openssl rand -hex 32)

# Geolocation configuration (path to external JSON file)
GEOLOC_OBJECTS=/app/geoloc.json

# Optional: import GEOLOC_OBJECTS once into a SQLite base and read the maps from it
# GEOLOC_CONFIG_SOURCE=database
# Required with GEOLOC_CONFIG_SOURCE=database: key that encrypts the query parameters stored in the base
# GEOLOC_ENCRYPTION_KEY=
# Optional with GEOLOC_CONFIG_SOURCE=database: hash of the administrator password, between single quotes
# ADMIN_PASSWORD_HASH='$2y$13$the-rest-of-the-printed-hash'
# Optional with GEOLOC_CONFIG_SOURCE=database: number of configuration snapshots kept (default 30, minimum 2)
# GEOLOC_BACKUP_RETENTION_COUNT=30
# Optional with the scheduler service: when the daily configuration snapshot is written (cron expression, Europe/Paris time)
# GEOLOC_BACKUP_SCHEDULE="0 3 * * *"
# Optional with GEOLOC_CONFIG_SOURCE=database: SFTP or S3-compatible destinations that receive a copy of each snapshot, separated by spaces, between single quotes
# GEOLOC_BACKUP_DESTINATIONS='sftp://geoloc:the-password@backup.example.com/backups/geoloc-map?host_fingerprint=SHA256:the-fingerprint'
# Optional with GEOLOC_CONFIG_SOURCE=database: addresses that receive each new snapshot by e-mail (the three lines go together), between single quotes
# GEOLOC_BACKUP_EMAIL_RECIPIENTS='admin@example.com backup@example.com'
# GEOLOC_BACKUP_EMAIL_SENDER='geoloc-map@example.com'
# MAILER_DSN='smtp://geoloc-map%40example.com:the-password@smtp.example.com:587'
# Only behind a reverse proxy: IP address of the proxy, or PRIVATE_SUBNETS (the proxy must also send X-Forwarded-Proto: https)
# TRUSTED_PROXIES=
```

With `GEOLOC_CONFIG_SOURCE=database`, see [Configuration stored in the database](#configuration-stored-in-the-database).

The administration pages under `/admin` need `ADMIN_PASSWORD_HASH`. Keep the single quotes around the hash: without them, every `$` in the hash is read as a variable. See [Administration](administration.md#administration).

### Step 4: Configure Geolocation Objects

Create your geolocation configuration:

```bash
cp geoloc.example.json geoloc.json
nano geoloc.json
```

**Example configuration:**
```json
[
  {
    "mapName": "fleet",
    "default_latitude": 48.8575,
    "default_longitude": 2.3514,
    "default_zoom_level": 12,
    "refresh_interval": 10000,
    "objects": [
      {
        "name": "Vehicle 1",
        "url": "https://your-gps-api.com/location",
        "query_params": {
          "vehicle_id": "001",
          "api_key": "your-api-key"
        },
        "latitude_json_path": "location.lat",
        "longitude_json_path": "location.lng"
      }
    ]
  }
]
```

See [Configuration Guide](configuration.md) for detailed examples.

### Step 5: Deploy

Choose the image first: as shipped, `compose.prod.yaml` builds the image from source and `pull` fails (see [Image version](administration.md#image-version) to run a DockerHub version instead).

```bash
# Pull the production image
docker compose -f compose.yaml -f compose.prod.yaml pull

# Start the application
docker compose -f compose.yaml -f compose.prod.yaml up -d
```

### Step 6: Verify Deployment

```bash
# Check container status
docker compose -f compose.yaml -f compose.prod.yaml ps

# Check logs
docker compose -f compose.yaml -f compose.prod.yaml logs -f php

# Test access
curl https://your-domain.example.com/fleet
```

---

## Updating to Latest Version

Change the version tag in `compose.prod.yaml` (see [Image version](administration.md#image-version)), then pull the image and recreate the container with the commands below.

### Simple Update

```bash
cd /opt/geoloc-map

# Pull the image of the tag in compose.prod.yaml and recreate the container
docker compose -f compose.yaml -f compose.prod.yaml pull
docker compose -f compose.yaml -f compose.prod.yaml up -d
```

### Update with Configuration Changes

```bash
cd /opt/geoloc-map

# Stop containers
docker compose -f compose.yaml -f compose.prod.yaml down

# Update compose files (if needed)
git pull

# Update configuration
nano geoloc.json

# Pull and restart
docker compose -f compose.yaml -f compose.prod.yaml pull
docker compose -f compose.yaml -f compose.prod.yaml up -d
```

---

## Configuration Management

### Modifying Geolocation Configuration

The `geoloc.json` file can be modified without rebuilding the image:

```bash
# Edit configuration
nano geoloc.json

# Restart the container: the process reads geoloc.json again
docker compose -f compose.yaml -f compose.prod.yaml restart
```

The change is visible once the container has restarted. `cache:clear` does not apply it.

### Configuration stored in the database

With `GEOLOC_CONFIG_SOURCE=database`, the first start imports `GEOLOC_OBJECTS` into the SQLite base `geoloc-map.sqlite`. After that, the maps are read from the base and a change to `geoloc.json` has no effect: import the file from the administration or with `app:configuration:import` instead. The [Administration Guide](administration.md#configuration-source) explains the import rules, and [Export and import](administration.md#export-and-import) how to load a new file.

`compose.prod.yaml` mounts the named volume `geoloc_data` on `/app/var/data`, the data directory. Compose creates this volume at the first `up` and adds the project name in front of it, for example `geoloc-map_geoloc_data` (`docker volume ls` shows it). You do not need to create it.

- `docker compose ... down`, `pull` and `up -d` keep the volume, the base and the snapshots of the configuration.
- `docker compose ... down -v` deletes the volume: the base and the snapshots of `backups/` with it. At the next start, the import runs again from `GEOLOC_OBJECTS`, and every change made in the base is lost. Copy the snapshots out of the server first (see [Automatic snapshots](#automatic-snapshots)).
- Keep `GEOLOC_DATA_DIR` unset: its default, `/app/var/data`, is where the volume is mounted.

The base stores the query parameters of the objects encrypted, so this mode needs `GEOLOC_ENCRYPTION_KEY` in `.env.prod.local`. Without a valid key, the container does not start. Generate the key before the first start:

```bash
docker compose -f compose.yaml -f compose.prod.yaml run --rm --no-deps --entrypoint php php bin/console app:encryption-key:generate
```

The [Administration Guide](administration.md#encryption-key) explains how to keep the key, what happens with a wrong key, and how to check the encrypted values.

### Environment Variables

If you need to change environment variables in `.env.prod.local`:

```bash
# Edit environment
nano .env.prod.local

# Recreate the container: restart keeps the old environment
docker compose -f compose.yaml -f compose.prod.yaml up -d
```

---

## Monitoring

### View Logs

```bash
# Follow logs in real-time
docker compose -f compose.yaml -f compose.prod.yaml logs -f php

# View last 100 lines
docker compose -f compose.yaml -f compose.prod.yaml logs --tail=100 php

# Check for errors
docker compose -f compose.yaml -f compose.prod.yaml logs php | grep -i error
```

### Check Certificate Status

```bash
# View certificates
docker run --rm -v caddy_data:/data alpine ls -la /data/caddy/certificates/

# Check expiration
docker compose -f compose.yaml -f compose.prod.yaml exec php \
  find /data/caddy/certificates -name "*.crt" -exec openssl x509 -noout -dates -in {} \;
```

### Health Checks

```bash
# Container status
docker compose -f compose.yaml -f compose.prod.yaml ps

# Resource usage
docker stats $(docker compose -f compose.yaml -f compose.prod.yaml ps -q)

# Test endpoints
curl -I https://your-domain.example.com/mapName
```

---

## Backup and Restore

### Backup

```bash
# Backup configuration
tar czf geoloc-map-backup-$(date +%Y%m%d).tar.gz \
  .env.prod.local \
  geoloc.json \
  compose.yaml \
  compose.prod.yaml

# Backup Let's Encrypt certificates
docker run --rm \
  -v caddy_data:/source \
  -v $(pwd):/backup \
  alpine tar czf /backup/caddy-certs-$(date +%Y%m%d).tar.gz -C /source .
```

With `GEOLOC_CONFIG_SOURCE=database`, also back up the SQLite base. A plain copy of `geoloc-map.sqlite` while the application runs can miss the changes that are still in `geoloc-map.sqlite-wal`. `VACUUM INTO` writes a complete copy while the application runs:

```bash
# Write a copy of the base in the data directory
docker compose -f compose.yaml -f compose.prod.yaml exec php \
  bin/console dbal:run-sql "VACUUM INTO '/app/var/data/geoloc-map-backup.sqlite'"

# Copy it to the host, then delete it from the data directory
docker compose -f compose.yaml -f compose.prod.yaml cp \
  php:/app/var/data/geoloc-map-backup.sqlite ./geoloc-map-$(date +%Y%m%d).sqlite
docker compose -f compose.yaml -f compose.prod.yaml exec php \
  rm /app/var/data/geoloc-map-backup.sqlite
```

`VACUUM INTO` fails when the target file already exists, so delete the copy after each backup.

The copy of the base holds the query parameters encrypted with `GEOLOC_ENCRYPTION_KEY`. The configuration archive above holds `.env.prod.local`, so it holds the key too. Store the copies of the base in another place than the configuration archive: a copy of the base stored next to its key is not protected. Keep the key itself outside the server as well (see [Encryption key](administration.md#encryption-key)).

A JSON export is a readable backup of the configuration: it can be read and edited, and imported again from the administration or the console, even with another key or another version of the image (see [Export and import](administration.md#export-and-import)). It holds the query parameters in clear, so keep it readable by you only, in a place as safe as the key:

```bash
(umask 077 && docker compose -f compose.yaml -f compose.prod.yaml exec -T php \
  bin/console app:configuration:export > geoloc-export-$(date +%Y%m%d).json)
```

The export is refused when an object cannot be decrypted: check the key with `app:encryption:verify` first.

### Automatic snapshots

With `GEOLOC_CONFIG_SOURCE=database`, the application writes an encrypted snapshot of the configuration after each change, in `/app/var/data/backups`, and keeps the 30 newest (`GEOLOC_BACKUP_RETENTION_COUNT`). The [Administration Guide](administration.md#backups) describes when they are written and how to restore one.

To also write a snapshot every day, uncomment the `scheduler` service in `compose.prod.yaml`, with the same image choice as the `php` service, then start it with the usual command. Every command of this guide then handles both services:

```bash
docker compose -f compose.yaml -f compose.prod.yaml up -d
```

The `Sauvegardes` page shows the date and the result of the last scheduled run. See [Scheduled backups](administration.md#scheduled-backups) for `GEOLOC_BACKUP_SCHEDULE`, the logs and how to disable it.

The snapshots are on the same volume as the base. They undo a wrong change, deletion or import, but they are lost with the volume or the server: `docker compose ... down -v`, `docker volume rm`, a failed disk.

To keep a copy outside the server, set `GEOLOC_BACKUP_DESTINATIONS` in `.env.prod.local`, between single quotes: one or more SFTP servers or S3-compatible storages, separated by spaces. The application then sends each snapshot to each destination after the response, and deletes there the snapshots beyond the retention. With a private key, uncomment the line that mounts it in `compose.prod.yaml`, in the `php` service and, when it runs, in the `scheduler` service. Then recreate the containers, and click `Tester la destination` on the `Sauvegardes` page:

```bash
docker compose -f compose.yaml -f compose.prod.yaml up -d
```

A destination that misses snapshots gets them at the next save, at the next scheduled run, or with `app:backup:send-to-destinations`, which a cron job on the host can run when the `scheduler` service is not used. See [Copies outside the server](administration.md#copies-outside-the-server) for the URL format, the fingerprint of an SFTP server, the S3 permissions and the causes of failure.

To receive each new snapshot by e-mail instead, or as well, set `GEOLOC_BACKUP_EMAIL_RECIPIENTS`, `GEOLOC_BACKUP_EMAIL_SENDER` and `MAILER_DSN` (the mail server) in `.env.prod.local`, between single quotes, recreate the containers with `up -d`, then click `Envoyer un e-mail de test` on the `Sauvegardes` page. Each e-mail holds the encrypted snapshot as an attachment. A `MAILER_DSN` left at `null://null` stops the container. See [By e-mail](administration.md#by-e-mail).

Without destination, copy the directory to another place by hand:

```bash
docker compose -f compose.yaml -f compose.prod.yaml cp \
  php:/app/var/data/backups ./geoloc-backups-$(date +%Y%m%d)
```

The copy holds the snapshots encrypted with `GEOLOC_ENCRYPTION_KEY`: store it apart from the configuration archive, which holds the key. It may also hold a lock file and `.tmp-` files, which you can ignore.

To restore a snapshot on another instance, for example after the loss of the server, the instance needs the same `GEOLOC_ENCRYPTION_KEY`. Download the `.json.enc` file from a destination with your own SFTP client or S3 tool, or take it from a copy, then upload it in the section `Restaurer depuis un fichier` of the `Sauvegardes` page, or copy it into the `backups/` directory of the instance without changing its name and run `app:backup:restore`:

```bash
docker compose -f compose.yaml -f compose.prod.yaml cp \
  ./geoloc-backups-YYYYMMDD/20261207T090000.123456Z-modification-2maps.json.enc php:/app/var/data/backups/
docker compose -f compose.yaml -f compose.prod.yaml exec php \
  bin/console app:backup:restore 20261207T090000.123456Z-modification-2maps
```

With another key, the snapshot cannot be decrypted: download it as JSON on the instance that wrote it, and import that file instead.

### Restore

```bash
# Restore configuration
tar xzf geoloc-map-backup-YYYYMMDD.tar.gz

# Restore certificates (if needed)
docker run --rm \
  -v caddy_data:/target \
  -v $(pwd):/backup \
  alpine tar xzf /backup/caddy-certs-YYYYMMDD.tar.gz -C /target
```

Restore the SQLite base with the application stopped. Delete the `-wal` and `-shm` files, which belong to the old base:

```bash
docker compose -f compose.yaml -f compose.prod.yaml down
docker run --rm \
  -v geoloc-map_geoloc_data:/target \
  -v $(pwd):/backup \
  alpine sh -c 'rm -f /target/geoloc-map.sqlite-wal /target/geoloc-map.sqlite-shm \
    && cp /backup/geoloc-map-YYYYMMDD.sqlite /target/geoloc-map.sqlite'
docker compose -f compose.yaml -f compose.prod.yaml up -d
```

The restored base needs the key it was encrypted with. A base that comes from another instance needs the `GEOLOC_ENCRYPTION_KEY` of that instance. After the restore, check that every value is readable:

```bash
docker compose -f compose.yaml -f compose.prod.yaml exec php bin/console app:encryption:verify
```

To restore from a JSON export instead, import it from the administration or with `app:configuration:import` while the application runs: it replaces every map (see [Export and import](administration.md#export-and-import)).

---

## Troubleshooting

### Container Won't Start

```bash
# Check logs
docker compose -f compose.yaml -f compose.prod.yaml logs php

# Verify volumes exist
docker volume ls | grep caddy

# Check .env.prod.local syntax
cat .env.prod.local

# Validate geoloc.json
cat geoloc.json | jq '.'
```

### Certificate Issues

```bash
# Check certificate storage
docker run --rm -v caddy_data:/data alpine ls -la /data/caddy/certificates/

# Force certificate renewal (only if needed)
docker compose -f compose.yaml -f compose.prod.yaml down
docker run --rm -v caddy_data:/data alpine rm -rf /data/caddy/certificates/
docker compose -f compose.yaml -f compose.prod.yaml up -d
```

See [Let's Encrypt Documentation](letsencrypt.md) for detailed certificate management.

### Configuration Not Applied

```bash
# Restart the container (a change of geoloc.json needs it)
docker compose -f compose.yaml -f compose.prod.yaml restart

# Verify mounted file
docker compose -f compose.yaml -f compose.prod.yaml exec php cat /app/geoloc.json

# Check file permissions
ls -la geoloc.json
```

### Port Already in Use

```bash
# Check what's using the ports
sudo netstat -tulpn | grep -E ':80|:443'

# Stop conflicting services
sudo systemctl stop apache2  # or nginx, etc.

# Or change ports in compose.yaml (dev only)
```

---

## Best Practices

### Security

1. **Protect sensitive files:**
   ```bash
   chmod 600 .env.prod.local
   chmod 600 geoloc.json  # May contain API keys
   ```

2. **Use strong secrets:**
   ```bash
   # Generate secure APP_SECRET
   openssl rand -hex 32
   ```

3. **Administration:** HTTPS is mandatory: `/admin` answers 403 over HTTP. Set `ADMIN_PASSWORD_HASH` only with a strong password, and `TRUSTED_PROXIES` only behind a reverse proxy. A proxy that handles TLS must send `X-Forwarded-Proto: https` and be listed in `TRUSTED_PROXIES`, otherwise `/admin` answers 403 (see [Behind a reverse proxy](administration.md#behind-a-reverse-proxy)).

4. **Regular updates:**
   ```bash
   # Schedule weekly updates
   0 3 * * 0 cd /opt/geoloc-map && docker compose -f compose.yaml -f compose.prod.yaml pull && docker compose -f compose.yaml -f compose.prod.yaml up -d
   ```

### Performance

1. **Monitor resource usage:**
   ```bash
   docker stats $(docker compose -f compose.yaml -f compose.prod.yaml ps -q)
   ```

2. **Optimize refresh intervals:**
   - Don't set `refresh_interval` too low (< 5000ms)
   - Balance between real-time data and API rate limits

3. **Clean up unused images:**
   ```bash
   docker image prune -a
   ```

### Reliability

1. **Enable automatic restart:**
   Already configured with `restart: unless-stopped`

2. **Monitor disk space:**
   ```bash
   df -h
   docker system df
   ```

3. **Regular backups:**
   - Schedule daily configuration backups
   - With `GEOLOC_CONFIG_SOURCE=database`: enable the `scheduler` service for a daily snapshot, and set `GEOLOC_BACKUP_DESTINATIONS` or `GEOLOC_BACKUP_EMAIL_RECIPIENTS` to keep a copy of the snapshots outside the server (see [Automatic snapshots](#automatic-snapshots))
   - Weekly certificate backups
   - Test restore procedures

---

## Production Deployment Checklist

- [ ] Domain DNS configured and propagated
- [ ] Ports 80 and 443 open and accessible
- [ ] Docker and Docker Compose installed
- [ ] External volumes created (`caddy_data`, `caddy_config`)
- [ ] `.env.prod.local` created with `SERVER_NAME` and `APP_SECRET`
- [ ] `geoloc.json` configured with your maps
- [ ] With `GEOLOC_CONFIG_SOURCE=database`: `GEOLOC_ENCRYPTION_KEY` generated, set in `.env.prod.local`, and a copy kept outside the server
- [ ] With `GEOLOC_CONFIG_SOURCE=database`: the import line in the logs says `Initial import done`, and a backup of the SQLite base is planned, stored apart from the key
- [ ] With `GEOLOC_CONFIG_SOURCE=database`: `app:encryption:verify` says `Every value is readable`
- [ ] With `GEOLOC_CONFIG_SOURCE=database`: `app:backup:list` shows at least one snapshot, the same identifiers after `docker compose -f compose.yaml -f compose.prod.yaml up -d --force-recreate`, and a copy of `backups/` outside the server is planned
- [ ] With `GEOLOC_BACKUP_DESTINATIONS`: `Tester la destination` succeeds for each destination on the `Sauvegardes` page, SFTP destinations have a `host_fingerprint`, and after a save each destination shows a `Dernier envoi réussi` date
- [ ] With `GEOLOC_BACKUP_EMAIL_RECIPIENTS`: `GEOLOC_BACKUP_EMAIL_SENDER` and `MAILER_DSN` set (`null://null` stops the container), `Envoyer un e-mail de test` reaches every recipient (spam folder included), and after a save the destination `E-mail` shows a `Dernier envoi réussi` date and a backup e-mail arrives
- [ ] With the `scheduler` service: `docker compose -f compose.yaml -f compose.prod.yaml logs scheduler` shows the `Scheduled backups` line, and the `Sauvegardes` page shows `Exécution planifiée : configurée` (then the last run after the first scheduled time)
- [ ] With the administration: `ADMIN_PASSWORD_HASH` set between single quotes, `/admin/login` accepts the password, and `TRUSTED_PROXIES` set when a reverse proxy is in front of the container (which then sends `X-Forwarded-Proto: https`)
- [ ] With the administration: `/admin/login` over HTTP never shows the login form: Caddy redirects to HTTPS, or the application answers 403
- [ ] Sensitive files have restricted permissions (600)
- [ ] Image pulled from DockerHub
- [ ] Containers started successfully
- [ ] Certificates obtained from Let's Encrypt
- [ ] Application accessible via HTTPS
- [ ] Maps displaying correctly
- [ ] Monitoring configured
- [ ] Backup strategy in place
- [ ] Update procedure documented for your team

---

## Advanced: Building Locally

If you need to build the production image locally (rarely needed):

```bash
# Uncomment build section in compose.prod.yaml
nano compose.prod.yaml

# Build
docker compose -f compose.yaml -f compose.prod.yaml build --pull --no-cache

# Deploy
docker compose -f compose.yaml -f compose.prod.yaml up -d
```

**Note:** This is not recommended as the CI/CD pipeline builds and tests images before publishing to DockerHub.

---

## CI/CD Pipeline

The project uses GitHub Actions to automatically:

1. **On push to `main`:**
   - Build production Docker image
   - Tag as `nicolascodemate/geoloc-map:latest`
   - Push to DockerHub
   - Multi-platform support (amd64, arm64)

2. **On tag push (v*):**
   - Build and tag with version (e.g., `v1.2.3`)
   - Create semantic version tags (e.g., `1`, `1.2`, `1.2.3`)
   - Push all tags to DockerHub

See `.github/workflows/dockerhub.yml` for pipeline details.

---

## Support

- **Documentation:** [README.md](../README.md)
- **Configuration:** [configuration.md](configuration.md)
- **Certificates:** [letsencrypt.md](letsencrypt.md)
- **Issues:** [GitHub Issues](https://github.com/nicolas-codemate/geoloc-map/issues)

---

## Quick Reference

### Common Commands

```bash
# Deploy/Update
docker compose -f compose.yaml -f compose.prod.yaml pull
docker compose -f compose.yaml -f compose.prod.yaml up -d

# Stop
docker compose -f compose.yaml -f compose.prod.yaml down

# Logs
docker compose -f compose.yaml -f compose.prod.yaml logs -f php

# Restart
docker compose -f compose.yaml -f compose.prod.yaml restart

# Shell access
docker compose -f compose.yaml -f compose.prod.yaml exec php sh
```

### File Locations

- Configuration: `/opt/geoloc-map/geoloc.json`
- Environment: `/opt/geoloc-map/.env.prod.local`
- Certificates: Docker volume `caddy_data`
- Logs: `docker compose logs`
