#!/bin/sh
set -e

# The web container runs the migrations: the scheduler only checks its settings, then waits for the next run
if [ "$1" = 'scheduler' ]; then
	php bin/console app:configuration:prepare-source > /dev/null
	php bin/console app:backup:check-schedule --record-worker-start
	exec php bin/console messenger:consume scheduler_configuration_backup --no-interaction
fi

if [ "$1" = 'frankenphp' ] || [ "$1" = 'php' ] || [ "$1" = 'bin/console' ]; then
	# Install the project the first time PHP is started
	# After the installation, the following block can be deleted
	if [ ! -f composer.json ]; then
		rm -Rf tmp/
		composer create-project "symfony/skeleton $SYMFONY_VERSION" tmp --stability="$STABILITY" --prefer-dist --no-progress --no-interaction --no-install

		cd tmp
		cp -Rp . ..
		cd -
		rm -Rf tmp/

		composer require "php:>=$PHP_VERSION" runtime/frankenphp-symfony
		composer config --json extra.symfony.docker 'true'

		if grep -q ^DATABASE_URL= .env; then
			echo 'To finish the installation please press Ctrl+C to stop Docker Compose and run: docker compose up --build --wait'
			sleep infinity
		fi
	fi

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
