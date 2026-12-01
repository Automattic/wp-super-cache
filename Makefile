.DEFAULT_GOAL := help
SHELL := /bin/bash

PLUGIN_NAME := wp-super-cache
# Use the locally-installed @wordpress/env (a devDependency) rather than fetching
# it via `npx --yes` on every call, which needs registry access on each run.
# Run `make install` (npm install) once to populate it.
# wp-env names the containers after the checkout, so each worktree gets its own
# site and database. To run a second checkout at the same time, give it other
# ports: WP_ENV_PORT=8890 WP_ENV_TESTS_PORT=8891 make up
WP_ENV_BIN := node_modules/.bin/wp-env
WP_ENV := $(WP_ENV_BIN)

# Guard: any wp-env target depends on this. If the binary is missing the recipe
# below runs and exits with a helpful message; if it exists, it's up to date and
# the recipe is skipped.
$(WP_ENV_BIN):
	@echo "Error: wp-env is not installed. Run 'make install' first." >&2
	@exit 1

## Development environment
install: ## Install PHP (Composer) and JS (npm) dependencies
	composer install
	npm install

install-hooks: ## Install git hooks (fail-fast guard against direct pushes to the default branch)
	git config core.hooksPath .githooks
	@echo "Git hooks installed (core.hooksPath = .githooks)."

up: $(WP_ENV_BIN) ## Start WordPress in Docker (http://localhost:8888, admin/password)
	$(WP_ENV) start

down: $(WP_ENV_BIN) ## Stop the WordPress containers
	$(WP_ENV) stop

destroy: $(WP_ENV_BIN) ## Remove the WordPress containers and database
	$(WP_ENV) destroy

logs: $(WP_ENV_BIN) ## Tail the WordPress container logs
	$(WP_ENV) logs

cli: $(WP_ENV_BIN) ## Open a shell inside the cli container
	$(WP_ENV) run cli bash

wp: $(WP_ENV_BIN) ## Run an arbitrary wp-cli command, e.g. `make wp CMD="plugin list"`
	$(WP_ENV) run cli wp $(CMD)

## Test content
seed: $(WP_ENV_BIN) ## Create 100 randomly named posts and 100 pages for cache testing
	$(WP_ENV) run cli wp eval-file wp-content/plugins/wp-super-cache/tests/dev/seed.php

unseed: $(WP_ENV_BIN) ## Delete content created by `make seed`
	$(WP_ENV) run cli wp eval-file wp-content/plugins/wp-super-cache/tests/dev/unseed.php

## Test
PLUGIN_DIR_IN_CONTAINER := /var/www/html/wp-content/plugins/wp-super-cache
WPSC_TESTS_CONFIG := $(PLUGIN_DIR_IN_CONTAINER)/tests/php/wp-tests-config.php

test: ## Run the fast PHP smoke suite (no database, no Docker)
	composer test-php

test-release-scripts: ## Test the release script that fills in next-version tags
	bash scripts/test-next-version-tag.sh

test-integration: $(WP_ENV_BIN) ## Run the full WordPress integration suite in Docker (auto-starts wp-env)
	$(WP_ENV) start
	$(WP_ENV) run tests-cli --env-cwd=wp-content/plugins/wp-super-cache \
		env WP_PHPUNIT__TESTS_CONFIG=$(WPSC_TESTS_CONFIG) \
		vendor/bin/phpunit -c phpunit-integration.9.xml.dist --colors=always

## Lint
lint: ## Run PHP CodeSniffer
	composer lint

lint-all: ## Run PHP CodeSniffer on all files
	composer phpcs

lint-fix: ## Auto-fix PHP CodeSniffer issues
	composer lint-fix

## Release
release: ## Prepare a release PR. Usage: make release VERSION=x.y.z
	@test -n "$(VERSION)" || { echo "Usage: make release VERSION=x.y.z"; exit 1; }
	node scripts/prepare-release.mjs $(VERSION)

build: ## Build build/wp-super-cache.zip from the current working tree
	./scripts/build-plugin.sh

i18n: ## Regenerate translation files (no-op: WPSC translations come from translate.wordpress.org)
	@echo "No POT generation step for WP Super Cache."

## Help
help: ## Show this help
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | sort | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-22s\033[0m %s\n", $$1, $$2}'

.PHONY: install install-hooks up down destroy logs cli wp seed unseed test test-release-scripts test-integration lint lint-all lint-fix release build i18n help
