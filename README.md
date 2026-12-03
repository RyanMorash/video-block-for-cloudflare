# Video Block for Cloudflare Stream

A GPL WordPress plugin that brings a VideoPress-style video workflow (block, uploader, library, playlists, privacy, captions, chapters, stats) to WordPress, backed by **Cloudflare Stream** and played with **video.js 8**.

End-user documentation lives in [`readme.txt`](readme.txt). The binding architecture/contract is [`docs/architecture.md`](docs/architecture.md).

## Requirements

* WordPress 6.6+, PHP 7.4+ (tests run on PHP 8.3)
* Node 22+ and npm, Composer 2
* A Cloudflare account with Stream, and an API token with **Account › Stream › Edit** (optional **Account › Account Analytics › Read** for stats)

## Layout

| Path | What |
|---|---|
| `video-block-for-cloudflare.php`, `uninstall.php` | Plugin bootstrap / uninstall |
| `includes/` | PHP (namespace `VideoBlockForCloudflare`, class `Foo_Bar` in `includes/<sub>/class-foo-bar.php`) |
| `src/blocks/{video,playlist,latest-videos}` | Blocks (dynamic, rendered in PHP by `Player_Renderer` / `Playlists`) |
| `src/player/` | Front-end video.js player (facade upgrade, tokens, playlists) |
| `src/admin/` | Media › Cloudflare Stream dashboard (React, DataViews) |
| `src/editor/`, `src/components/`, `src/shared/` | Editor extensions, shared components and helpers |
| `tests/phpunit/` | PHPUnit suite (+ `includes/class-cf-mock.php`, `includes/class-testcase.php`) |
| `tests/fixtures/cloudflare/` | Cloudflare API fixtures shared by PHPUnit and wp-codebox |
| `tests/codebox/` | wp-codebox recipes, seed/assert scripts, the mock mu-plugin and the PHPUnit harness |

## Develop

```sh
npm ci
composer install
npm run build        # or: npm start
```

Mount the plugin into any WordPress (wp-env, Studio, Local, …) and activate it, or boot a disposable Playground with wp-codebox:

```sh
WP_CODEBOX=/path/to/wp-codebox/packages/cli/dist/index.js
node $WP_CODEBOX boot --mount "$PWD:/wordpress/wp-content/plugins/video-block-for-cloudflare" --preview-hold-seconds 30m
```

Credentials can be kept out of the database with `VBFC_ACCOUNT_ID` / `VBFC_API_TOKEN` constants in `wp-config.php`.

## Lint

```sh
npm run lint:js
npm run lint:css
vendor/bin/phpcs                # phpcs.xml.dist: WordPress-Extra + PHPCompatibilityWP 7.4+, prefixes vbfc / VideoBlockForCloudflare
find includes -name '*.php' -exec php -l {} \;
```

## Tests

### The Cloudflare mock

Nothing in the test suites talks to Cloudflare. `tests/phpunit/includes/class-cf-mock.php` (`CF_Mock`) hooks `pre_http_request` and answers every request to `api.cloudflare.com/client/v4/accounts/{account}/stream…`, `…/graphql`, `…/user/tokens/verify`, and the Stream upload/media hosts with the envelopes in `tests/fixtures/cloudflare/*.json`:

```php
CF_Mock::respond( 'POST', '#^/stream/copy$#', 500, CF_Mock::error_envelope( 10002, 'boom' ) ); // per-test override
CF_Mock::set_video( CF_Mock::UID_PROCESSING, 'ready' );                                       // GET /stream/{uid} state
$req = CF_Mock::last_request( 'POST', '#^/stream/[a-f0-9]{32}$#' );                           // recorded calls
$req['json']['requireSignedURLs'];  $req['headers']['authorization'];  $req['query'];
CF_Mock::webhook_signature( $raw_body );                                                       // valid Webhook-Signature
```

Paths are matched relative to `/accounts/{account_id}`; tus creation answers `201` with `Location` + `stream-media-id`; PATCH/HEAD on the upload host track `Upload-Offset`. Unmocked external hosts fail with `http_request_not_executed`.

The wp-codebox mu-plugin `tests/codebox/cf-api-mock/cf-api-mock.php` loads the same class in *persistence mode* (calls logged to the `vbfc_mock_calls` option, overrides/state in `vbfc_mock_overrides` / `vbfc_mock_videos`) so separate recipe steps can arrange and assert scenarios; recipes also define `WP_HTTP_BLOCK_EXTERNAL`.

### PHPUnit with wp-codebox (recommended, no Docker / MySQL)

```sh
WP_CODEBOX_DIR=/path/to/wp-codebox node tests/codebox/run.mjs phpunit
WP_CODEBOX_DIR=/path/to/wp-codebox node tests/codebox/run.mjs phpunit --filter TokenSignerTest
```

How it works: `tests/codebox/phpunit.recipe.json` runs `wordpress.phpunit` in **managed bootstrap mode**. wp-codebox boots WordPress Playground (PHP-WASM, SQLite `:memory:`), mounts the plugin at `wp-content/plugins/video-block-for-cloudflare` and the locked harness (`tests/codebox/harness`: phpunit 9.6.34, wp-phpunit 6.9.4, yoast/phpunit-polyfills 3.1.2, installed by `run.mjs` with Composer) at `/wp-codebox-vendor`, installs the WP test database, loads the plugin's main file on `muplugins_loaded`, activates it, replays `plugins_loaded`/`init`, loads the WP test fixtures (`WP_UnitTestCase`, factories, REST test cases) and then requires `tests/phpunit/bootstrap.php` (via `bootstrap-files-json`). The bootstrap detects that WordPress is already loaded and only installs the mock and the base `VBFC_TestCase`. Tests are discovered from `phpunit.xml.dist` (suite `unit`, `tests/phpunit/**/*Test.php`). Results land in the artifact bundle: `files/test-results.json`, `files/phpunit/.wp-codebox-junit.xml`, `files/phpunit/.pg-test-result.txt`.

### PHPUnit with the classic WordPress test library

```sh
# Install the WP test library + a test database first, e.g. with the install-wp-tests.sh
# script generated by `wp scaffold plugin-tests`, or reuse any existing WP_TESTS_DIR.
WP_TESTS_DIR=/tmp/wordpress-tests-lib vendor/bin/phpunit
WP_TESTS_DIR=/tmp/wordpress-tests-lib vendor/bin/phpunit --testsuite isolated   # wp-config constant overrides (separate processes)
```

The same bootstrap loads the test library's `functions.php`, hooks the plugin + mock on `muplugins_loaded`, then loads its `bootstrap.php`. Set `VBFC_TESTS_ALLOW_MISSING=1` to skip (instead of fail) tests whose plugin class is not implemented yet.

### Smoke, editor and frontend recipes

```sh
npm run build
WP_CODEBOX_DIR=/path/to/wp-codebox node tests/codebox/run.mjs smoke editor frontend admin
```

| Recipe | What it checks |
|---|---|
| `smoke.recipe.json` | Activation, `seed.php` (settings, signing key, Stream attachments, posts at `vbfc-smoke-*` slugs, a playlist), `assert-api.php` (routes, caps, secrets never returned, verify connection, import, direct + tus uploads, signed playback tokens, webhook signatures, HTTP isolation), `assert-render.php` (markup contract for every block, private videos, shortcodes, embeds, seeded posts), `block-render`, `rest-request`, `http-request` |
| `editor.recipe.json` | `editor-validate-blocks` on `tests/codebox/fixtures/blocks.html` and `editor-actions` (insert `vbfc/video`, update attributes, save, reload). `run.mjs` fails the run on invalid blocks, `core/missing`, or lost attributes. |
| `frontend.recipe.json` | `browser-probe` / `browser-actions` on the seeded posts: facade markup, video.js initialises once the facade is in view (public and private/token videos), playlist entry switching, no page errors, no browser calls to the Cloudflare API |
| `admin.recipe.json` | `browser-probe` (as administrator) of the Media → Cloudflare Stream dashboard routes (library, settings, playlists, stats, upload): the React app mounts and renders each route with no page errors |

Browser recipes need wp-codebox's Playwright Chromium: `node ./node_modules/playwright/cli.js install chromium` inside the wp-codebox checkout (`PLAYWRIGHT_BROWSERS_PATH` is respected).

`run.mjs` options: `--validate-only`, `--dry-run`, `--filter <pattern>`, `--artifacts <dir>` (default `artifacts/codebox/`), `--timeout 25m`, `--bail`, `--verbose`. CLI resolution: `WP_CODEBOX_BIN` → `WP_CODEBOX_DIR` → `../wp-codebox` → `npx wp-codebox`.

### CI

`.github/workflows/ci.yml` runs `npm ci`, JS/CSS lint and the build; `php -l` on PHP 7.4–8.4; PHPCS; then each wp-codebox recipe (phpunit, smoke, editor, frontend, admin) against a pinned wp-codebox release, uploading the artifact bundles.

## License

GPL-3.0-or-later. Portions of the block, dashboard and server code are adapted from Jetpack VideoPress (GPL-2.0-or-later).
