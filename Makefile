.DEFAULT_GOAL := help
SHELL := /bin/bash

PLUGIN_NAME := wp-super-cache
# Use the locally-installed @wordpress/env (a devDependency) rather than fetching
# it via `npx --yes` on every call, which needs registry access on each run.
# Run `make install` (npm install) once to populate it.
# wp-env names the containers after the checkout, so each worktree gets its own
# site and database. The development site uses 8888 and the test site 8889,
# from .wp-env.json and .wp-env.tests.json. A second checkout running at the
# same time needs other ports: put them in .wp-env.override.json and
# .wp-env.tests.override.json (both gitignored), e.g. { "port": 8890 } and
# { "port": 8891 }, and every make target uses them. For a one-off,
# WP_ENV_PORT and WP_ENV_TESTS_PORT override the files, from the environment or
# as make arguments. They're namespaced so a generic PORT in the shell is ignored.
WP_ENV_BIN := node_modules/.bin/wp-env
# Only pass WP_ENV_PORT when it's set, so the config files decide otherwise.
WP_ENV := $(if $(WP_ENV_PORT),WP_ENV_PORT=$(WP_ENV_PORT) )$(WP_ENV_BIN)
# The integration tests run in their own site from .wp-env.tests.json, with its
# own database, so they never touch the development site. wp-env has deprecated
# its built-in tests containers in favour of a separate config like this.
# wp-env reads WP_ENV_PORT for any config, so drop an exported one here or the
# test site would take the development site's port.
WP_ENV_TESTS := $(if $(WP_ENV_TESTS_PORT),WP_ENV_PORT=$(WP_ENV_TESTS_PORT),env -u WP_ENV_PORT) $(WP_ENV_BIN) --config=.wp-env.tests.json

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
	@tools/check-port.sh .wp-env.json .wp-env.override.json $(WP_ENV_PORT)
	$(WP_ENV) start

down: $(WP_ENV_BIN) ## Stop the development and test containers
	@# Either site may never have been started (the test site only exists after
	@# `make test-integration`). wp-env exits 1 when asked to stop a site it never
	@# created, so don't fail on it: stopping nothing is still success.
	-$(WP_ENV) stop
	-$(WP_ENV_TESTS) stop

destroy: $(WP_ENV_BIN) ## Remove the development and test containers and their databases
	@# Ask once for both sites. wp-env's own prompt doesn't say which site it means,
	@# so two in a row made it easy to keep one while thinking both were kept.
	@read -r -p "Remove this checkout's development and test sites, with their databases? [y/N] " answer; \
		case "$$answer" in [yY]*) ;; *) echo "Nothing removed."; exit 1 ;; esac
	@# As with `make down`, either site may never have been started, and wp-env
	@# exits 1 for one it never created. Carry on so the other is still removed.
	-$(WP_ENV) destroy --force
	-$(WP_ENV_TESTS) destroy --force

status: $(WP_ENV_BIN) ## Show this checkout's sites: URLs, ports, and the install path named after its containers
	@echo "Development site:"
	-@$(WP_ENV) status
	@echo "Test site:"
	-@$(WP_ENV_TESTS) status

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
test: ## Run the fast PHP smoke suite (no database, no Docker)
	composer test-php

test-release-scripts: ## Test the release script that fills in next-version tags
	bash scripts/test-next-version-tag.sh

# wp-env sets WP_TESTS_DIR in its cli container to a WordPress test library that
# matches the WordPress it runs, with its own database settings, and
# tests/php/bootstrap-integration.php uses it ahead of wp-phpunit. That library's
# config is a copy of the test site's wp-config.php, and the suite drops and
# reinstalls its tables on every run. WORDPRESS_TABLE_PREFIX gives the suite its
# own tables, so the test site at port 8889 keeps its wp_ tables and content.
test-integration: $(WP_ENV_BIN) ## Run the full WordPress integration suite in Docker (starts the test site on port 8889)
	@tools/check-port.sh .wp-env.tests.json .wp-env.tests.override.json $(WP_ENV_TESTS_PORT)
	$(WP_ENV_TESTS) start
	$(WP_ENV_TESTS) run cli --env-cwd=wp-content/plugins/wp-super-cache \
		env WORDPRESS_TABLE_PREFIX=wptests_ \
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

.PHONY: install install-hooks up down destroy status logs cli wp seed unseed test test-release-scripts test-integration lint lint-all lint-fix release build i18n help
