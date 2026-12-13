# Executables (local)
DOCKER_COMP = docker compose

# Docker containers
PHP_CONT = $(DOCKER_COMP) exec php

# Executables
PHP      = $(PHP_CONT) php
COMPOSER = $(PHP_CONT) composer
SYMFONY  = $(PHP) bin/console

# Misc
.DEFAULT_GOAL = help
.PHONY        : help build build-prod up start down logs sh composer vendor sf cc test test-js test-backup-destinations

# CUSTOM
HTTP_PORT = 8080
HTTPS_PORT = 4443
HTTP3_PORT = 8443

# Test-only credentials of the sftp and s3 services of compose.override.yaml
TEST_SFTP_HOST_FINGERPRINT = SHA256:xa9SRlo3HbqwLLtU2iPA2Fu+ibn0hM21gdpvxflxbHM
TEST_SFTP_DSN = sftp://tester:tester-password@sftp:22/upload?host_fingerprint=$(TEST_SFTP_HOST_FINGERPRINT)
TEST_SFTP_KEY_DSN = sftp://tester@sftp:22/upload?private_key=/app/tests/Fixtures/backup_destinations/client_key&host_fingerprint=$(TEST_SFTP_HOST_FINGERPRINT)
TEST_S3_DSN = s3://geoloc-test-access-key:geoloc-test-secret-key@geoloc-backups/geoloc-map-tests?endpoint=http://s3:9090

## —— 🎵 🐳 The Symfony Docker Makefile 🐳 🎵 ——————————————————————————————————
help: ## Outputs this help screen
	@grep -E '(^[a-zA-Z0-9\./_-]+:.*?##.*$$)|(^##)' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}{printf "\033[32m%-30s\033[0m %s\n", $$1, $$2}' | sed -e 's/\[32m##/[33m/'

## —— Docker 🐳 ————————————————————————————————————————————————————————————————
build: ## Builds the Docker images
	@$(DOCKER_COMP) build --pull --no-cache

build-prod: v ?= $(shell sed -n 's/^GEOLOC_MAP_VERSION=//p' deploy/.env.example)
build-prod: ## Builds the production image under the published tag, pass the parameter "v=" to choose the version, example: make build-prod v=1.1.0
	@docker build --pull --target frankenphp_prod --build-arg VERSION=$(v) -t nicolascodemate/geoloc-map:$(v) .

up: ## Start the docker hub in detached mode (no logs)
	@HTTP_PORT=$(HTTP_PORT) HTTPS_PORT=$(HTTPS_PORT) HTTP3_PORT=$(HTTP3_PORT) $(DOCKER_COMP) up --detach

xon: ## Start the docker hub with Xdebug enabled
	@XDEBUG_MODE=debug HTTP_PORT=$(HTTP_PORT) HTTPS_PORT=$(HTTPS_PORT) HTTP3_PORT=$(HTTP3_PORT) $(DOCKER_COMP) up --detach

xoff: ## Start the docker hub with Xdebug disabled
	@XDEBUG_MODE=off HTTP_PORT=$(HTTP_PORT) HTTPS_PORT=$(HTTPS_PORT) HTTP3_PORT=$(HTTP3_PORT) $(DOCKER_COMP) up --detach

start: build up ## Build and start the containers

down: ## Stop the docker hub
	@$(DOCKER_COMP) down --remove-orphans

logs: ## Show live logs
	@$(DOCKER_COMP) logs --tail=0 --follow

sh: ## Connect to the FrankenPHP container
	@$(PHP_CONT) sh

bash: ## Connect to the FrankenPHP container via bash so up and down arrows go to previous commands
	@$(PHP_CONT) bash

test: ## Start tests with phpunit, pass the parameter "c=" to add options to phpunit, example: make test c="--group e2e --stop-on-failure"
	@$(eval c ?=)
	@$(DOCKER_COMP) exec -e APP_ENV=test php bin/phpunit $(c)

test-js: ## Run the JavaScript tests with the node of the host: the php image has no node
	@node --test tests/js/time_rule_summary.test.mjs

test-backup-destinations: ## Start the SFTP and S3 test servers, then run the tests of the group "backup-destinations" against them
	@$(eval c ?=)
	@$(DOCKER_COMP) --profile backup-destinations up --detach --wait sftp s3
	@$(DOCKER_COMP) exec -e APP_ENV=test \
		-e GEOLOC_TEST_SFTP_DSN='$(TEST_SFTP_DSN)' \
		-e GEOLOC_TEST_SFTP_KEY_DSN='$(TEST_SFTP_KEY_DSN)' \
		-e GEOLOC_TEST_S3_DSN='$(TEST_S3_DSN)' \
		php bin/phpunit --group backup-destinations $(c)


## —— Composer 🧙 ——————————————————————————————————————————————————————————————
composer: ## Run composer, pass the parameter "c=" to run a given command, example: make composer c='req symfony/orm-pack'
	@$(eval c ?=)
	@$(COMPOSER) $(c)

vendor: ## Install vendors according to the current composer.lock file
vendor: c=install --prefer-dist --no-dev --no-progress --no-scripts --no-interaction
vendor: composer

## —— Symfony 🎵 ———————————————————————————————————————————————————————————————
sf: ## List all Symfony commands or pass the parameter "c=" to run a given command, example: make sf c=about
	@$(eval c ?=)
	@$(SYMFONY) $(c)

cc: c=c:c ## Clear the cache
cc: sf
