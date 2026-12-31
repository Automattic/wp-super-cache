# WP Super Cache

A very fast caching engine for WordPress that produces static HTML files.

[![WordPress Plugin](https://img.shields.io/wordpress/plugin/v/wp-super-cache)](https://wordpress.org/plugins/wp-super-cache/)
[![License: GPLv2+](https://img.shields.io/badge/License-GPLv2%2B-blue.svg)](./LICENSE.txt)
[![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-7A86B8.svg)](https://www.php.net/)
[![PHP Tests](https://github.com/Automattic/wp-super-cache/actions/workflows/php-tests.yml/badge.svg)](https://github.com/Automattic/wp-super-cache/actions/workflows/php-tests.yml)

This plugin generates static HTML files from your dynamic WordPress site. After a file is generated, the web server serves that file directly instead of processing WordPress PHP scripts, dramatically reducing load and response times.

For user-facing documentation, see the [WordPress.org plugin page](https://wordpress.org/plugins/wp-super-cache/). For extended documentation, see the [wiki](https://github.com/Automattic/wp-super-cache/wiki).

## Project structure

```
wp-cache.php              Main plugin entry point
wp-cache-phase1.php       Early-loading caching phase (runs before WordPress)
wp-cache-phase2.php       Main caching logic (runs during WordPress init)
advanced-cache.php        Drop-in loaded by WordPress when WP_CACHE is enabled
ossdl-cdn.php             CDN URL rewriting (OSSDL off-linker integration)

inc/                      Core includes (Boost integration, admin UI helpers)
rest/                     REST API endpoint classes for cache management
src/                      Source modules (device detection)
plugins/                  WP Super Cache's own plugin system (loaded early, before WP)
partials/                 Admin settings page tab templates

tests/php/                PHPUnit tests
tests/e2e/                End-to-end tests (Docker + Jest)

scripts/                  Release tooling (prepare-release, create-release, build, exclude list)
.phan/                    Phan static analysis configuration and stubs
```

## Development setup

### Prerequisites

- PHP 7.4+
- [Composer](https://getcomposer.org/)
- Node.js 20+ and Docker (only needed for the Makefile / wp-env workflow)

### Quick start with the Makefile

A `Makefile` is provided to spin up a disposable WordPress site in Docker (via [`@wordpress/env`](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/)) with the plugin pre-mounted. Run `make help` to see every target.

```bash
make install     # composer install + npm install
make up          # start WordPress at http://localhost:8888 (admin / password)
make seed        # create 100 random posts + 100 random pages for cache testing
# ... hack on the plugin; files are live-mounted into the container ...
make unseed      # delete only the content created by `make seed`
make down        # stop containers
make destroy     # remove both sites and their databases (asks first)
```

Other useful targets:

| Target | Purpose |
|--------|---------|
| `make cli` | Open a shell inside the `wp-cli` container |
| `make wp CMD="super-cache status"` | Run an arbitrary `wp-cli` command |
| `make logs` | Tail the WordPress container logs |
| `make status` | Show whether this checkout's development and test sites are running, their URLs, and the install path, whose name the containers start with |
| `make lint` / `make lint-fix` | Run / auto-fix PHPCS on changed PHP files |
| `make lint-all` | Run PHPCS on the full codebase |

Each checkout, such as a git worktree, gets its own containers. The development site uses port 8888 and the integration test site 8889. To run a second checkout at the same time, give it other ports in two gitignored files, which every `make` target then uses:

```bash
echo '{ "port": 8890 }' > .wp-env.override.json
echo '{ "port": 8891 }' > .wp-env.tests.override.json
```

For a one-off, `WP_ENV_PORT` and `WP_ENV_TESTS_PORT` override them, e.g. `WP_ENV_PORT=8892 make up`.

The seed script tags every item it creates with `_wpsc_seed=1` post meta, so `make unseed` only removes content it generated — it will not touch posts or pages you created by hand.

### Manual installation

```bash
composer install
```

### Running tests

```bash
# PHP unit tests
composer test-php

# With coverage
composer test-coverage
```

### Linting

```bash
# Changed PHP files only (matches CI)
make lint

# Full-tree PHPCS (WordPress/Jetpack coding standards)
make lint-all
```

### Static analysis

```bash
# Phan
vendor/bin/phan
```

### End-to-end tests

E2E tests use Docker and Jest. See `tests/e2e/` for setup details:

```bash
cd tests/e2e
pnpm install
docker compose up -d
pnpm test
```

## Release notes for your PR

Put the release note in your PR description, under a `### Release Notes` heading:

```markdown
### Release Notes

* Fix: the cache size on the Contents page now shows the total, not the last file.
```

The release script copies that section into the changelog. A PR without the heading is listed by its title. A PR with the heading but nothing under it is left out, which suits changes no site owner sees. There is no changelog file to add.

## Releases

Releases use a two-phase flow: you prepare a PR locally, edit the changelog in the PR, and merging it deploys automatically. The shipped plugin is built from an allow-list: `ship_paths` in `scripts/build-plugin.sh` is the single source of truth for which files are packaged, so a newly-added dev file can never leak into the release unless it is explicitly added there.

### 1. Prepare the release PR

```bash
make release VERSION=x.y.z
```

Run from `trunk`. This target (`scripts/prepare-release.mjs`):

1. Creates a `release/wp-super-cache-x.y.z` branch.
2. Bumps `Version:` in `wp-cache.php` and `Stable tag:` in `readme.txt`.
3. Assembles the changelog from the GitHub milestone `x.y.z` — every merged PR assigned to it, pulling each PR's `### Release Notes` section (falling back to the PR title).
4. Pushes the branch and opens a PR whose body holds the changelog, **editable between the two `---` lines**.

Create a GitHub milestone named exactly `x.y.z` and assign the release's PRs to it beforehand.

### 2. Edit and merge

Edit the changelog in the PR body, review, and merge into `trunk`. On merge, `.github/workflows/create-release.yml` runs `scripts/create-release.mjs`, which:

1. Writes the edited release notes into `readme.txt`'s `== Changelog ==` (newest 5 entries).
2. Tags the release and creates a GitHub release with `build/wp-super-cache.zip` attached.
3. Deploys to the WordPress.org SVN repository via the 10up deploy action, using the `WORDPRESSORG_SVN_USERNAME` / `WORDPRESSORG_SVN_PASSWORD` repository secrets.

`make build` builds `build/wp-super-cache/` and `build/wp-super-cache.zip` from the working tree; it runs in CI but is also useful locally to inspect the packaged plugin.

## Contributing

1. Branch from `trunk`.
2. Make your changes, and check that they work.
3. Push and open a **draft** pull request against `trunk`.
4. Run a simplify pass, then a code review, and push the fixes as separate commits. Say in the PR description what each one found, but leave out any security bug that was there before your change and [report it privately](#security) instead. See "Review before you ask for review" in [AGENTS.md](./AGENTS.md).
5. Test the change, then mark the pull request ready for review.

CI will automatically run:
- **PHP tests** across PHP 8.2, 8.3, 8.4, and 8.5
- **PHPCS linting** on changed lines

### Versioning new code

When you add a `@since`, `@deprecated`, or a WordPress `_deprecated_*()` call for code that will ship in the **next** release, use the `$$next-version$$` placeholder instead of guessing the version number, for example `@since $$next-version$$`.

At release time, `make release` replaces every placeholder with the version being shipped, so you never need to know the next version number while writing a PR. Markdown files, like this one, and the release tooling under `scripts/` and `.github/` are skipped, so they keep the placeholder. The `next-version-tags` check on each PR flags a hard-coded or misspelled version in a new `@since` or `@deprecated`.

### Translations

Help translate WP Super Cache on the [WordPress.org translation page](https://translate.wordpress.org/projects/wp-plugins/wp-super-cache).

## Security

To report a security vulnerability, visit [automattic.com/security](https://automattic.com/security/) or the [HackerOne bug bounty program](https://hackerone.com/automattic).

## License

WP Super Cache is licensed under the [GNU General Public License v2 (or later)](./LICENSE.txt).
