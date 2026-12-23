# WP Super Cache — Context

WP Super Cache is a procedural WordPress caching plugin. Most code is global
functions (no namespaces), and `inc/` holds the global-function include files.
The exceptions are `rest/`, which has the REST API controller classes, and
`src/`, which has a namespaced copy of Jetpack's device detection package. The
plugin doesn't load Composer's autoloader at runtime, so class files must be
required explicitly.

## Entry points

- **`wp-cache.php`** — the plugin main file, reduced to a thin loader: plugin
  header, constants, the `require_once` include list, `wpsc_init()` and its init
  wiring, the frontend `wp_die`/`set_home` hooks, the includes for the REST API
  (`rest/load.php`) and CDN support (`ossdl-cdn.php`), and the
  activation/deactivation/uninstall registrations (which must stay here so
  `__FILE__` resolves to the main plugin file).
- **`wp-cache-phase1.php`** — the start of the request hot path, included by
  `advanced-cache.php` before WordPress loads. It loads `wp-cache-phase2.php`,
  the config file, `wp-cache-base.php` and the cache plugins, decides whether
  the request may be cached, and serves a cached page if there is one (unless
  late init is on). Not part of the admin/lifecycle split.
- **`wp-cache-phase2.php`** — the caching engine: the functions that serve, write
  and clear cache files. Phase1 loads it before WordPress; `wp-cache.php` loads
  it if phase1 didn't. Not part of the admin/lifecycle split.

## `inc/` file map (admin & lifecycle clusters)

Each file owns one responsibility plus its own `add_action`/`add_filter`
registrations. Admin-only function clusters live in dedicated `inc/` files.

| File | Responsibility |
|------|----------------|
| `inc/boost.php` | Jetpack Boost migration notice/AJAX and the install banner |
| `inc/plugins-cookies.php` | WPSC plugin-list & extra-cookie management; clears cached feeds on `gc_cache` |
| `inc/cache-files.php` | Admin cache-file listing, stats, sizing, cleaning; per-post invalidation |
| `inc/htaccess.php` | `.htaccess` / mod_rewrite rule generation and management |
| `inc/settings-forms.php` | Settings-page form handlers and validators |
| `inc/preload.php` | The preload subsystem (status, cron worker, scheduling, UI, AJAX) |
| `inc/lifecycle.php` | Activation/deactivation/uninstall, enable/disable, advanced-cache + config/cache-dir management, GC defaults |
| `inc/admin-notices.php` | Admin notices, plugin-row UI, the front-page site check |
| `inc/admin-ui.php` | The settings screen: menus, enqueues, the renderer (incl. inline JS), tabs, render helpers |
| `inc/delete-cache-button.php`, `inc/preload-notification.php` | Pre-existing standalone admin features |
| `inc/wpml.php` | WPML support: when a post changes, clears the home page, posts page and archives in the post's language |

The `inc/` files are loaded by the `require_once` block at the top of
`wp-cache.php`, which runs before `wpsc_init()`, so relocated functions are
defined in time for their hooks.

### Relocated-code conventions

- Functions in the relocated clusters keep their original global names and
  signatures — themes/plugins calling them see no change.
- `__DIR__` / `__FILE__` inside relocated code resolves to the plugin root via
  `dirname( __DIR__ )` (the `inc/` files sit one level below root).
- The relocated procedural includes carry pre-existing WPCS debt verbatim and
  are excluded from PHPCS in `.phpcs.xml.dist`; modernizing them is a tracked
  follow-up, separate from the relocation. Newly authored `inc/` files remain
  fully linted.

## Tests

Two tiers of PHP tests (see `tests/php/README.md`), plus end-to-end tests:

- **CI smoke** — `composer test-php`, PHPUnit 9.6, no database; covers
  WordPress-free helpers, mostly in `wp-cache-phase2.php`.
- **Local integration** — `make test-integration`, `WP_UnitTestCase` + a real
  database in the wp-env Docker environment; the bootstrap loads `wp-cache.php`
  so the relocated procedural functions run under a real WP runtime.
- **e2e** — `composer test-e2e` (Docker/Jest), also run in CI; covers
  activation, the settings UI and how pages are cached and served, including
  behavior that depends on plugin-root path resolution.

See `docs/adr/` for the decisions behind this layout.
