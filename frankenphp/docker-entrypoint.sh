#!/bin/sh
set -e

# Portainer gives the /app/var volume of a container to the one that replaces it: the cache compiled by the previous image would then run with the code of this one
if [ -f image-build-id ] && ! cmp -s image-build-id var/cache/prod/image-build-id; then
	echo 'The cache comes from another image: compiling it again.' >&2
	rm -rf var/cache/prod
	# The warmup reads this path in both storage modes, and an empty value would stop the start. The compiled cache does not hold it.
	GEOLOC_DATA_DIR=var/data php bin/console cache:warmup > /dev/null
	cp image-build-id var/cache/prod/
fi

# The web container runs the migrations: the scheduler only checks its settings, then waits for the next run
if [ "$1" = 'scheduler' ]; then
	php bin/console app:configuration:prepare-source > /dev/null
	php bin/console app:backup:check-schedule --record-worker-start
	exec php bin/console messenger:consume scheduler_configuration_backup --no-interaction
fi

if [ "$1" = 'frankenphp' ] || [ "$1" = 'php' ] || [ "$1" = 'bin/console' ]; then
	if [ -z "$(ls -A 'vendor/' 2>/dev/null)" ]; then
		composer install --prefer-dist --no-progress --no-interaction
	fi

	# Display information about the current project
	# Or about an error in project initialization
	php bin/console -V

	# The storage mode is read from stdout: a quiet SHELL_VERBOSITY would empty it and a displayed PHP error would pollute it
	CONFIGURATION_STORAGE_MODE=$(SHELL_VERBOSITY=0 php -d display_errors=stderr bin/console app:configuration:prepare-source)
	case "$CONFIGURATION_STORAGE_MODE" in
		database)
			php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing
			# Only the web server prints the setup address and the state of GEOLOC_OBJECTS: a one-off console container would replace the token of the running site.
			# A failure does not stop the start, like a missing key or password hash: the maps of a key without hash stay served.
			if [ "$1" = 'frankenphp' ]; then
				SHELL_VERBOSITY=0 php bin/console app:setup:prepare-address || true
				php bin/console app:configuration:describe-geoloc-objects || true
			fi
			;;
		json)
			;;
		*)
			echo "Unexpected configuration storage mode \"$CONFIGURATION_STORAGE_MODE\"" >&2
			exit 1
			;;
	esac

	if [ "${APP_ENV:-prod}" = "prod" ]; then
		php bin/console asset-map:compile
	fi

	if [ "${DISABLE_SETFACL:-0}" != "1" ]; then
		setfacl -R -m u:www-data:rwX -m u:"$(whoami)":rwX var
		setfacl -dR -m u:www-data:rwX -m u:"$(whoami)":rwX var
	fi

	echo 'PHP app ready!'
fi

exec docker-php-entrypoint "$@"
