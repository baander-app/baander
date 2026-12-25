.DEFAULT_GOAL := help
DEV_ENVIRONMENT := php scripts/dev-environment.php
TOOLING_EXEC := php "$(dir $(abspath $(lastword $(MAKEFILE_LIST))))scripts/exec-command.php"
DEV_TARGET = $(if $(INSTANCE),--instance $(INSTANCE),)
DEV_MEDIA = $(if $(MEDIA),--media "$(MEDIA)",)
STATIC_CHECK := php scripts/check-backend-container.php
STATIC_IMAGE = $(if $(BAANDER_TEST_IMAGE),--image "$(BAANDER_TEST_IMAGE)",)
override cmd := $(value cmd)
export cmd
INSIDE_DOCKER_CONTAINER ?= 0
ERROR_ONLY_FOR_HOST = @echo "Run this command on the host."

help: ## List available commands
	@awk 'BEGIN {FS = ":.*?## "} /^[a-zA-Z_-]+:.*?## / {printf "%-25s %s\n", $$1, $$2}' Makefile

dev-host-setup: ## Write one-time DNS/trust instructions; OPTIONS=--install-trust installs certificates
	@$(DEV_ENVIRONMENT) host-setup $(OPTIONS)

dev-up: ## Start or resume baander.test and enable automatic master updates
	@$(DEV_ENVIRONMENT) up --instance persistent $(DEV_MEDIA) $(OPTIONS)

dev-down: ## Disable automatic updates and stop baander.test, retaining data
	@$(DEV_ENVIRONMENT) down --instance persistent $(OPTIONS)

dev-reset: ## Delete the data of baander.test after OPTIONS=--delete-data; dev-up then starts it empty
	@$(DEV_ENVIRONMENT) reset --instance persistent $(OPTIONS)

dev-status: ## Show persistent instance revision, readiness and update state
	@$(DEV_ENVIRONMENT) status --instance persistent $(OPTIONS)

dev-update: ## Check remote master now; OPTIONS=--retry retries a failed build
	@$(DEV_ENVIRONMENT) update --instance persistent $(OPTIONS)

dev-recover: ## Reconcile a blocked attempt after database history has been checked
	@$(DEV_ENVIRONMENT) recover --instance persistent $(OPTIONS)

preview-up: ## Start this worktree's preview and refresh its worker snapshot
	@$(DEV_ENVIRONMENT) up $(DEV_MEDIA) $(OPTIONS)

preview-down: ## Stop this worktree's preview, retaining its data
	@$(DEV_ENVIRONMENT) down $(OPTIONS)

preview-remove: ## Remove this worktree's preview and its data
	@$(DEV_ENVIRONMENT) remove

preview-status: ## Show this worktree's preview and worker snapshot
	@$(DEV_ENVIRONMENT) status $(OPTIONS)

preview-url: ## Print the ready isolated URL for browser verification
	@$(DEV_ENVIRONMENT) url

build build-dev build-clean build-all start: preview-up
stop down: preview-down
restart restart-app: ## Refresh this preview; INSTANCE=persistent targets baander.test explicitly
	@$(DEV_ENVIRONMENT) restart $(DEV_TARGET)

ssh: ## Open a shell in this preview (INSTANCE=persistent selects baander.test)
	@$(DEV_ENVIRONMENT) exec $(DEV_TARGET) -- bash

ssh-root: ## Open a root shell in the selected instance
	@$(DEV_ENVIRONMENT) exec $(DEV_TARGET) --user root -- bash

ssh-nginx: ## Open a shell in the selected instance frontend
	@$(DEV_ENVIRONMENT) exec $(DEV_TARGET) --service nginx -- /bin/sh

exec: ## Run cmd in this preview; INSTANCE=persistent is required for baander.test
ifeq ($(INSIDE_DOCKER_CONTAINER), 1)
	@$(TOOLING_EXEC)
else
	@$(DEV_ENVIRONMENT) exec $(DEV_TARGET) --command-env cmd
endif

exec-bash:
ifeq ($(INSIDE_DOCKER_CONTAINER), 1)
	@bash -c "$$cmd"
else
	@$(DEV_ENVIRONMENT) exec $(DEV_TARGET) --shell-command-env cmd
endif

exec-by-root:
	@$(DEV_ENVIRONMENT) exec $(DEV_TARGET) --user root --command-env cmd

logs: ## Follow logs for the selected instance
	@$(DEV_ENVIRONMENT) logs $(DEV_TARGET) --follow

logs-nginx: ## Follow frontend logs for the selected instance
	@$(DEV_ENVIRONMENT) logs $(DEV_TARGET) --service nginx --follow

migrate migrate-dev migrate-no-test: ## Migrate the selected preview database
	@$(MAKE) exec cmd="php bin/console doctrine:migrations:migrate --no-interaction"

# The development containers mount the checkout read-only, so these run on the host. Its PHP may
# lack the application's extensions, which the scripts need too: they boot the application.
COMPOSER_ON_HOST = composer $(1) --no-interaction --no-scripts --optimize-autoloader --ignore-platform-req='ext-*' $(COMPOSER_OPTIONS)

composer-install: ## Installs vendor/ on the host as composer.lock names it
	@$(call COMPOSER_ON_HOST,install)

composer-install-no-dev: ## Installs vendor/ without the development packages, which the test runners refuse
	@$(call COMPOSER_ON_HOST,install --no-dev)

composer-update: ## Updates composer.lock and vendor/ on the host; COMPOSER_OPTIONS=--dry-run only reports, and fails when a bound in composer.json would rise
	@$(call COMPOSER_ON_HOST,update)

info:
	@$(MAKE) exec cmd="php bin/console about"

config-check:
	@$(MAKE) exec cmd="php bin/console app:config:validate"

TEST := php scripts/test.php

test: ## Run one catalog suite: SUITE=<id> ARGS=<arguments>; make test-list shows the suites
	@if [ -z "$(SUITE)" ]; then echo 'Name a suite: make test SUITE=<id> [ARGS=<arguments>]; make test-list shows them.' >&2; exit 2; fi
	@$(TEST) run $(SUITE) $(ARGS)

test-list: ## List the test suites with their host requirements, images, budgets and artifacts
	@$(TEST) list

PHPUNIT = BAANDER_TEST_TIMEOUT=$${BAANDER_TEST_TIMEOUT:-5400} $(TEST) run backend $(PHPUNIT_OPTIONS) --coverage-text=coverage/report.txt --coverage-clover=coverage/clover.xml

phpunit: ## Runs isolated backend tests with coverage (default budget 5400 s)
	@$(PHPUNIT)

paratest: ## Runs isolated backend tests with ParaTest
	@$(TEST) run backend $(PARATEST_OPTIONS)

# The instance mounts the checkout read-only and only var/ is writable, so a target that
# writes a tracked file writes it there first.
copy_from_var = $(DEV_ENVIRONMENT) exec $(DEV_TARGET) -- tar -cC var $(1) | tar -x

PHPSTAN = php ./vendor/bin/phpstan analyse --memory-limit=2G $(PHPSTAN_OPTIONS)

phpstan: ## Runs PHPStan static analysis
	@$(STATIC_CHECK) $(STATIC_IMAGE) -- $(PHPSTAN)

phpstan-baseline: ## Generates PHPStan baseline for existing errors
	@$(MAKE) exec-bash cmd="XDEBUG_MODE=off $(PHPSTAN) --generate-baseline var/phpstan-baseline.neon && sed -i 's#path: \.\./#path: #' var/phpstan-baseline.neon"
	@$(call copy_from_var,phpstan-baseline.neon)

composer-normalize: ## Normalizes composer.json file content; a changed file needs composer update --lock
	@$(MAKE) exec-bash cmd="cp composer.json var/ && composer normalize var/composer.json"
	@$(call copy_from_var,composer.json)

composer-validate: ## Validates composer.json file content
	@make exec cmd="composer validate --no-check-version"

composer-require-checker: ## Checks the defined dependencies against your code
	@make exec-bash cmd="XDEBUG_MODE=off php ./vendor/bin/composer-require-checker"

composer-unused: ## Shows unused packages by scanning and comparing package namespaces against your code
	@make exec-bash cmd="XDEBUG_MODE=off php ./vendor/bin/composer-unused"

source-docs:
	./phpDocumentor.phar

docs: ## Generate the documentation site from source code and docs-book/ in this preview, into docs/html/
	@make exec-bash cmd="php bin/console app:generate-docs --output-dir=var/docs-html"
	@mkdir -p docs/html
	@$(DEV_ENVIRONMENT) exec $(DEV_TARGET) -- tar -cC var/docs-html . | tar -xC docs/html

WEBSITE_PORT ?= 4177

website-build: ## Build the public site and searchable manual
	@php scripts/build-website.php

website-preview: ## Serve the built public site locally (WEBSITE_PORT=4177)
	@php -S 127.0.0.1:$(WEBSITE_PORT) -t var/website scripts/website-router.php

.PHONY: website-build website-preview

CI_STATIC_CHECKS = \
	--command 'composer validate --no-check-version' \
	--command 'composer normalize --dry-run' \
	--command '$(PHPSTAN)' \
	--command 'vendor/bin/deptrac analyse --no-cache --no-progress' \
	--command 'composer check:imports' \
	--command 'composer check:tooling-architecture' \
	--command 'composer check:tooling-format' \
	--command 'php vendor/bin/phpstan analyse --configuration phpstan-tooling.neon --memory-limit=1G --no-progress'

# The static checks share one container and one image, and the backend suite reuses that
# image. The suite runs in this shell rather than through $(MAKE), so that after Ctrl-C the
# shell outlives it and still removes the image.
ci: ## Run static and backend checks in disposable CI containers
	@if [ -n "$${BAANDER_TEST_LANES:-}" ]; then echo 'make ci runs every backend lane; unset BAANDER_TEST_LANES' >&2; exit 2; fi
	@kept="$$(mktemp -d)" || exit 1; \
	$(STATIC_CHECK) $(STATIC_IMAGE) --keep-image "$$kept" $(CI_STATIC_CHECKS) \
		&& BAANDER_TEST_IMAGE="$$(cat "$$kept/image")" $(PHPUNIT); \
	status=$$?; \
	$(STATIC_CHECK) --remove-image "$$kept" || { [ $$status -ne 0 ] || status=1; }; \
	exit $$status

.PHONY: help dev-host-setup dev-up dev-down dev-reset dev-status dev-update dev-recover preview-up preview-down preview-remove preview-status preview-url start stop down restart restart-app exec exec-bash exec-by-root ssh ssh-root ssh-nginx logs logs-nginx migrate migrate-dev migrate-no-test test test-list phpunit paratest phpstan ci
.PHONY: build build-dev build-clean build-all composer-install composer-install-no-dev composer-update info config-check phpstan-baseline composer-normalize composer-validate composer-require-checker composer-unused source-docs docs
