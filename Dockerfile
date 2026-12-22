#syntax=docker/dockerfile:1

# Versions
FROM dunglas/frankenphp:1-php8.6 AS frankenphp_upstream

# The different stages of this Dockerfile are meant to be built into separate images
# https://docs.docker.com/develop/develop-images/multistage-build/#stop-at-a-specific-build-stage
# https://docs.docker.com/compose/compose-file/#target


# Base FrankenPHP image
FROM frankenphp_upstream AS frankenphp_base

WORKDIR /app

VOLUME /app/var/

# persistent / runtime deps
# hadolint ignore=DL3008
RUN apt-get update && apt-get install -y --no-install-recommends \
	acl \
	file \
	gettext \
	git \
	&& rm -rf /var/lib/apt/lists/*

RUN set -eux; \
	install-php-extensions \
		@composer \
		intl \
		mbstring \
		zip \
	;

# https://getcomposer.org/doc/03-cli.md#composer-allow-superuser
ENV COMPOSER_ALLOW_SUPERUSER=1

# Transport to use by Mercure (default to Bolt)
ENV MERCURE_TRANSPORT_URL=bolt:///data/mercure.db

ENV PHP_INI_SCAN_DIR=":$PHP_INI_DIR/app.conf.d"

###> recipes ###
###< recipes ###

COPY --link frankenphp/conf.d/10-app.ini $PHP_INI_DIR/app.conf.d/
COPY --link --chmod=755 frankenphp/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
COPY --link frankenphp/Caddyfile /etc/caddy/Caddyfile

ENTRYPOINT ["docker-entrypoint"]

HEALTHCHECK --start-period=60s CMD curl -f http://localhost:2019/metrics || exit 1
CMD [ "frankenphp", "run", "--config", "/etc/caddy/Caddyfile" ]

# Dev FrankenPHP image
FROM frankenphp_base AS frankenphp_dev

ENV APP_ENV=dev
ENV XDEBUG_MODE=off
ENV FRANKENPHP_WORKER_CONFIG=watch

RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

# Xdebug 3.5 (latest on PECL) refuses PHP 8.6. Set the default to 1 once Xdebug 3.6 is published on PECL.
ARG INSTALL_XDEBUG=0

RUN set -eux; \
	case "$INSTALL_XDEBUG" in \
		1) install-php-extensions xdebug ;; \
		0) ;; \
		*) echo "INSTALL_XDEBUG must be 0 or 1, got '$INSTALL_XDEBUG'" >&2; exit 1 ;; \
	esac

COPY --link frankenphp/conf.d/20-app.dev.ini $PHP_INI_DIR/app.conf.d/

CMD [ "frankenphp", "run", "--config", "/etc/caddy/Caddyfile", "--watch" ]

# Prod FrankenPHP image
FROM frankenphp_base AS frankenphp_prod

ARG BUILDTIME
ARG VERSION
ARG REVISION

LABEL org.opencontainers.image.title="Geoloc Map"
LABEL org.opencontainers.image.description="Symfony geolocation mapping application with FrankenPHP"
LABEL org.opencontainers.image.vendor="Nicolas Codemate"
LABEL org.opencontainers.image.created=${BUILDTIME}
LABEL org.opencontainers.image.version=${VERSION}
LABEL org.opencontainers.image.revision=${REVISION}
LABEL org.opencontainers.image.source="https://github.com/nicolas-codemate/geoloc-map"
LABEL org.opencontainers.image.documentation="https://github.com/nicolas-codemate/geoloc-map/blob/main/docs/installation.md"

ENV APP_ENV=prod

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --link frankenphp/conf.d/20-app.prod.ini $PHP_INI_DIR/app.conf.d/

# Trust extra intermediate CAs required by upstream geolocation APIs that serve
# an incomplete TLS chain (leaf only). See frankenphp/trusted-ca-certificates/README.md.
COPY --link frankenphp/trusted-ca-certificates/*.crt /usr/local/share/ca-certificates/
RUN update-ca-certificates

# prevent the reinstallation of vendors at every changes in the source code
COPY --link composer.* symfony.* ./
RUN set -eux; \
	composer install --no-cache --prefer-dist --no-dev --no-autoloader --no-scripts --no-progress

# copy sources
COPY --link . ./
RUN rm -Rf frankenphp/

RUN set -eux; \
	mkdir -p var/cache var/log; \
	composer dump-autoload --classmap-authoritative --no-dev; \
	composer dump-env prod; \
	composer run-script --no-dev post-install-cmd; \
	cat /proc/sys/kernel/random/uuid > image-build-id; \
	cp image-build-id var/cache/prod/; \
	chmod +x bin/console; sync;
