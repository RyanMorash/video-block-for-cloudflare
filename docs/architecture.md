# Video Block for Cloudflare Stream — Architecture & Implementation Spec

A GPL WordPress plugin that replicates the Jetpack **VideoPress** package
(`projects/packages/videopress`) feature-for-feature where practical, backed by
the **Cloudflare Stream** API and rendering with **video.js 8** (VHS/HLS built in).

Reference research (VideoPress source walkthroughs, Cloudflare API notes, video.js
notes, wp-codebox notes) lives in the scratchpad `research/*.md`; this document is
the binding contract. When this spec and the research disagree, this spec wins.

---

## 0. Naming conventions (binding)

| Thing | Value |
|---|---|
| Plugin slug / dir / text domain | `video-block-for-cloudflare` |
| Main file | `video-block-for-cloudflare.php` |
| Plugin display name | `Video Block for Cloudflare Stream` |
| PHP namespace | `VideoBlockForCloudflare` (sub-namespaces map to sub-dirs) |
| PHP constants | `VBFC_VERSION`, `VBFC_PLUGIN_FILE`, `VBFC_PLUGIN_DIR` (trailing slash), `VBFC_PLUGIN_URL` (trailing slash), `VBFC_MIME_TYPE` = `'video/cloudflare-stream'` |
| Optional wp-config constants | `VBFC_ACCOUNT_ID`, `VBFC_API_TOKEN` (override options when defined) |
| Function / hook / option prefix | `vbfc_` |
| Post meta prefix | `_vbfc_` |
| REST namespace | `vbfc/v1` |
| Block namespace | `vbfc` → `vbfc/video`, `vbfc/playlist`, `vbfc/latest-videos` |
| Shortcodes | `[vbfc]` and alias `[cloudflare_stream]` |
| Script/style handle prefix | `vbfc-` |
| CSS class prefix | `vbfc-` (block wrapper classes are WP-generated `wp-block-vbfc-video` etc.) |
| JS globals | `window.vbfcEditorState`, `window.vbfcAdmin`, `window.vbfcPlayerSettings`, `window.vbfcPlayers` |
| Stream UID format | `/^[a-f0-9]{32}$/` (always lower-cased before use) |
| Min requirements | WP 6.6+, PHP 7.4+ |

PHP coding: WordPress Coding Standards, tabs, `defined( 'ABSPATH' ) || exit;`
at top of each PHP file, every string translatable with text domain
`video-block-for-cloudflare`, escape on output, sanitize on input, nonces/caps on
every write. Class file naming: class `Foo_Bar` in namespace
`VideoBlockForCloudflare\Sub` lives at `includes/sub/class-foo-bar.php`;
the root namespace maps to `includes/`. Sub-namespace dirs are lower-case with
`_` → `-`.

JS coding: ES modules + JSX (no TypeScript), `@wordpress/*` packages imported
normally (wp-scripts externalises them), `__()` from `@wordpress/i18n` with the
text domain.

---

## 1. Scope

### Replicated from VideoPress (in scope)

| VideoPress feature | Our equivalent |
|---|---|
| Jetpack connection + module control | Settings: Account ID + API token (Stream:Edit) + customer subdomain code (auto-detected) + "Test connection"; `Status::is_configured()` |
| Site-wide settings (private-for-site, auto captions off, preload off, download off, share off) | Same options (§5.1) + allowed-origins restriction, delete-on-remote, auto-upload-media-library |
| `video/videopress` attachments with GUID meta | `video/cloudflare-stream` attachments with `_vbfc_uid` meta; local video attachments can be *promoted* in place |
| Media Library upload interception / "Upload to VideoPress" | Opt-in auto-promote of new video attachments + per-attachment "Upload to Cloudflare Stream" action (server `copy` or server-side tus) |
| Resumable tus uploads from the editor/dashboard | tus-js-client → same-origin REST proxy → Cloudflare direct creator tus upload |
| Upload/playback JWTs | Upload: proxy (no token exposed). Playback: locally self-signed RS256 JWT with a Stream signing key |
| Privacy: public / private / site default; access control per post | Same three-state model → `requireSignedURLs`; `Access_Control` checks viewer may read a post embedding the UID |
| XML-RPC callbacks from WPCOM on transcode done | Cloudflare webhook (`vbfc/v1/webhook`, HMAC verified) + Heartbeat/REST polling fallback |
| Delete sync | Deleting attachment deletes Stream video (setting, default on) |
| `videopress/video` block (all attributes, uploader, replace, poster picker, captions/tracks, chapters, playback panel, privacy, rating, colors, details, preview on hover) | `vbfc/video` (dynamic block, §7) |
| Transforms from files, core/video, core/embed, raw URL paste | Same |
| Caption manager modal (upload VTT/SRT, delete, auto-generate) | Cloudflare captions API proxied |
| Chapters from description (`MM:SS Title` lines) | Parsed in PHP & JS; served as WebVTT chapters track |
| Trim (`videopress/v1/edits`) | Cloudflare `POST /stream/clip` (creates new UID, keeps original for restore) |
| `[videopress]`/`[wpvideo]` shortcodes | `[vbfc]` / `[cloudflare_stream]` |
| oEmbed / inline player swap | `wp_embed_register_handler` for Stream URLs → same video.js markup |
| `[video]` shortcode override for VideoPress URLs | `wp_video_shortcode_override` for Stream URLs / promoted attachments |
| Default content prefill (`?videopress_guid=`) | `post-new.php?vbfc_uid=…&_wpnonce=…` |
| Playlist, latest-videos playlist blocks + playlist manager | `vbfc/playlist`, `vbfc/latest-videos`, playlist index option + REST CRUD |
| Admin dashboard: library grid/table (search, filter, sort, pagination), video details editor (title, description, poster, privacy, download, rating, captions, chapters, delete, add to post), upload dropzone + queue, settings, overview stats, playlists | React app under Media → Cloudflare Stream (§8) |
| Stats | Cloudflare GraphQL Analytics (cached) |
| Storage/quota display | `GET /stream/storage-usage` |
| Downloads toggle | `POST /stream/{uid}/downloads` + video.js download button |
| WP-CLI | `wp vbfc list|import|sync|status` |

### Explicitly skipped (with reason)

- Jetpack/WPCOM-specific: plans/pricing/upsells, Tracks analytics, JITM, Premium Analytics widgets, WPCOM v2/v3 wrappers, XML-RPC, promote-on-Simple.
- Divi integrations (third-party builder; out of scope for v1).
- Channel pages + `useQueriedVideo` + transcript search index (VideoPress-network features with no Stream analogue).
- In-browser video recording (low value; uploader accepts files).
- Multi-segment *cut* (Stream clip supports a single start/end trim only).
- All-playlists block (nice-to-have; deferred).
- Email renderers (WooCommerce email editor specific; deferred).

---

## 2. Directory layout & ownership units

```
video-block-for-cloudflare.php          U1
uninstall.php                           U1
readme.txt                              U8
includes/
  class-autoloader.php                  U1
  class-plugin.php                      U1   (bootstrap / service wiring)
  class-options.php                     U1
  class-status.php                      U1
  class-utils.php                       U1
  class-privacy.php                     U1   (constants + effective privacy)
  class-token-signer.php                U1   (RS256 JWT)
  class-activator.php                   U1
  api/class-client.php                  U1
  api/class-api-exception.php           U1
  rest/class-settings-controller.php    U1
  class-attachment.php                  U2   (meta registry, REST fields, query filters, helpers)
  class-attachment-sync.php             U2   (delete sync, auto-promote, heartbeat, cron)
  class-uploader.php                    U2   (server-side promote: copy / server tus)
  class-access-control.php              U2
  rest/class-videos-controller.php      U2
  rest/class-uploads-controller.php     U2
  rest/class-webhook-controller.php     U2
  rest/class-captions-controller.php    U2
  rest/class-token-controller.php       U2
  cli/class-command.php                 U2
  class-assets.php                      U3   (script/style registration, localized state)
  class-blocks.php                      U3   (register_block_type for build/blocks/*)
  class-player-renderer.php             U3   (THE markup builder used by block/shortcode/embed)
  class-chapters.php                    U3   (description → chapters, VTT gen)
  class-shortcodes.php                  U3
  class-embeds.php                      U3   (embed handler, [video] override, media-text, default content)
  class-playlists.php                   U3   (index storage + render helpers)
  class-stats.php                       U3   (GraphQL analytics + storage usage, cached)
  class-admin-page.php                  U3   (menu page, enqueue admin app, notices)
  rest/class-playlists-controller.php   U3
  rest/class-stats-controller.php       U3
src/
  shared/      U4  (api client wrappers, uid/url parsing, tus uploader, chapters parser, constants)
  player/      U4  (video.js bootstrap; entry src/player/index.js → build/player/index.js)
  blocks/video/          U5
  editor/      U5  (entry: editor-wide extensions — core/video "Move to Cloudflare Stream" button, embed variation)
  components/  U5  (caption manager modal, chapters modal, poster picker, timestamp control, trim modal, upload progress) — shared with U7
  blocks/playlist/       U6
  blocks/latest-videos/  U6
  admin/       U7
tests/                 U8
  phpunit/…
  codebox/…
  fixtures/cloudflare/*.json
phpunit.xml.dist       U8
phpcs.xml.dist         U8
.github/workflows/ci.yml  U8
```

Already present (written by the lead, do not rewrite, you MAY append scripts
to package.json only if absolutely required — prefer not to): `package.json`,
`webpack.config.js`, `composer.json`, `.gitignore`, `.distignore`,
`node_modules/`, `vendor/`.

Build: `npm run build` → `build/blocks/<name>/{block.json,index.js,view.js,render.php?,*.css,*.asset.php}`,
`build/player/index.{js,css,asset.php}`, `build/admin/index.{js,css,asset.php}`,
`build/editor/index.{js,asset.php}`. Blocks are discovered from
`src/blocks/*/block.json` automatically by wp-scripts.

---

## 3. PHP core (U1)

### 3.1 Main file `video-block-for-cloudflare.php`

Plugin header (Name, Description, Version 1.0.0, Requires at least 6.6,
Requires PHP 7.4, Author, License GPL-3.0-or-later, Text Domain). Defines
constants, requires `includes/class-autoloader.php`, calls
`VideoBlockForCloudflare\Autoloader::register()`, registers
activation/deactivation hooks (`Activator::activate`, `Activator::deactivate`),
and on `plugins_loaded` calls `VideoBlockForCloudflare\Plugin::instance()->init()`.

### 3.2 `Plugin` (singleton)

```php
final class Plugin {
  public static function instance(): Plugin;
  public function init(): void;  // idempotent; fires do_action( 'vbfc_init', $this )
  public function client(): Api\Client; // lazily built from Options
}
```
`init()` instantiates and calls `->register()` on, in order:
`Rest\Settings_Controller`, `Attachment`, `Attachment_Sync`, `Access_Control`,
`Rest\Videos_Controller`, `Rest\Uploads_Controller`, `Rest\Webhook_Controller`,
`Rest\Captions_Controller`, `Rest\Token_Controller`, `Assets`, `Blocks`,
`Shortcodes`, `Embeds`, `Playlists`, `Stats`, `Admin_Page`,
`Rest\Playlists_Controller`, `Rest\Stats_Controller`; and if `WP_CLI`,
`WP_CLI::add_command( 'vbfc', Cli\Command::class )`. Each of these classes
has a public no-arg constructor and `public function register(): void` that
only adds hooks (REST controllers hook `rest_api_init` → `register_routes()`).
Also `load_plugin_textdomain` on `init`.

### 3.3 `Options` (all static)

Single option array `vbfc_settings` (autoload yes) with defaults; secrets stored
in separate autoload=no options.

```php
final class Options {
  const OPTION = 'vbfc_settings';
  public static function defaults(): array;
  public static function all(): array;            // merged with defaults
  public static function get( string $key, $default = null );
  public static function update( array $values ): array; // sanitizes known keys only, returns new all()
  public static function get_account_id(): string; // VBFC_ACCOUNT_ID constant wins
  public static function get_api_token(): string;  // VBFC_API_TOKEN constant wins; option 'vbfc_api_token'
  public static function set_api_token( string $t ): void;
  public static function get_signing_key(): array; // ['id'=>string,'pem'=>string] from 'vbfc_signing_key' (pem stored base64 as returned by CF)
  public static function set_signing_key( string $id, string $pem ): void;
  public static function get_webhook_secret(): string; // 'vbfc_webhook_secret'
  public static function set_webhook_secret( string $s ): void;
  public static function get_customer_code(): string; // e.g. 'f33zs165nr7gyfy4' (without 'customer-' prefix)
}
```
`vbfc_settings` keys & defaults:
```
account_id            ''      string
customer_code         ''      string  ([a-z0-9]+)
private_for_site      false   bool    (site-default privacy is private)
auto_captions         false   bool    (generate AI captions when video becomes ready)
captions_language     ''      string  ('' = derive from get_locale(), e.g. 'en')
preload_disabled      false   bool    (force preload=none site-wide)
download_disabled     false   bool    (site kill switch for downloads)
restrict_origins      false   bool    (set allowedOrigins on uploads)
allowed_origins       []      string[] extra hostnames
delete_remote         true    bool    (delete Stream video when attachment deleted)
auto_upload           false   bool    (auto-promote new local video attachments)
token_ttl             3600    int     (seconds, 300..86400)
webhook_registered    false   bool
connection            ['ok'=>false,'checked_at'=>0,'error'=>''] array
db_version            1       int
```

### 3.4 `Status`
```php
final class Status {
  public static function has_credentials(): bool; // account id + token present
  public static function is_configured(): bool;   // has_credentials && customer_code && connection.ok
  public static function can_sign(): bool;        // signing key present & openssl available
  public static function verify_connection(): array; // calls Client::list_videos(['limit'=>1]); auto-detects customer_code from playback.hls of any result or from a GET /stream?limit=1 response; updates Options connection; returns connection array
}
```

### 3.5 `Privacy`
```php
final class Privacy {
  const PUBLIC = 0; const PRIVATE = 1; const SITE_DEFAULT = 2;
  public static function sanitize( $value ): int; // anything else → SITE_DEFAULT
  public static function is_private( int $setting ): bool; // resolves SITE_DEFAULT via Options private_for_site OR blog_public == -1
  public static function label( int $setting ): string;
}
```

### 3.6 `Utils` (static helpers, pure where possible)
```php
final class Utils {
  public static function is_valid_uid( $uid ): bool;
  public static function sanitize_uid( $uid ): string;  // '' if invalid
  public static function parse_uid_from_url( string $url ): string; // accepts bare uid, customer-<code>.cloudflarestream.com/<uid>/(watch|iframe|manifest/video.m3u8|manifest/video.mpd|thumbnails/...|downloads/...), watch.cloudflarestream.com/<uid>, iframe.videodelivery.net/<uid>, videodelivery.net/<uid>/..., cloudflarestream.com/<uid>/...
  public static function url_regex(): string;   // regex used by embed handler; group 1 = uid
  public static function customer_host(): string; // 'customer-<code>.cloudflarestream.com' or 'videodelivery.net' fallback when code empty
  public static function hls_url( string $uid_or_token ): string;    // https://{host}/{x}/manifest/video.m3u8
  public static function dash_url( string $uid_or_token ): string;
  public static function watch_url( string $uid ): string;          // https://{host}/{uid}/watch
  public static function iframe_url( string $uid_or_token ): string;
  public static function thumbnail_url( string $uid_or_token, array $args = [] ): string; // args: time (seconds float → '12.5s'), height, width, fit
  public static function download_url( string $uid_or_token ): string; // https://{host}/{x}/downloads/default.mp4
  public static function format_duration( float $seconds ): string; // H:MM:SS / M:SS
  public static function bool_attr( $v ): bool;
}
```

### 3.7 `Token_Signer`
```php
final class Token_Signer {
  public function __construct( ?array $key = null ); // defaults to Options::get_signing_key()
  public function can_sign(): bool;
  public function sign( string $uid, array $args = [] ): string; // args: ttl (int, default Options token_ttl), downloadable (bool), access_rules (array), nbf_skew (60)
  // header {alg:RS256,kid}, claims {sub,kid,exp,nbf,(downloadable),(accessRules)}; base64url; openssl_sign SHA256.
  // CF returns 'pem' as base64 of a PEM — decode with base64_decode if it doesn't start with '-----BEGIN'.
  public static function base64url( string $data ): string;
}
```
Filter `vbfc_token_claims` ( array $claims, string $uid ).

### 3.8 `Api\Client` and `Api\Api_Exception`

All HTTP via `wp_remote_request`. Base URL filterable:
`apply_filters( 'vbfc_api_base', 'https://api.cloudflare.com/client/v4' )`.
Every request sends `Authorization: Bearer <token>`, `Content-Type:
application/json` (unless multipart), timeout 30 (filter `vbfc_api_timeout`).
Response handling: decode JSON; if `success` false or HTTP ≥ 400 throw
`Api_Exception( $message, $http_status, $errors_array )`. 429 → exception with
code 429 and `retry_after`. Returns the `result` member (array) unless noted.

```php
class Api_Exception extends \Exception {
  public function __construct( string $message, int $status = 0, array $errors = [], int $retry_after = 0 );
  public function get_status(): int; public function get_errors(): array; public function get_retry_after(): int;
  public function to_wp_error(): \WP_Error; // code 'vbfc_api_error', data ['status'=> mapped (401/403/404/413/429/502)]
}
class Client {
  public function __construct( string $account_id, string $api_token );
  public static function from_options(): Client;
  public function request( string $method, string $path, array $args = [] ); // $path relative to /accounts/{id}; args: query, body (array→json), headers, raw_body, raw (bool → return full decoded envelope), expect_json (bool)
  public function verify_token(): array;                       // GET /user/tokens/verify (absolute, not account-scoped)
  public function list_videos( array $q = [] ): array;         // GET /stream  q: search, status, after, before, limit, asc, creator, include_counts; returns ['videos'=>[], 'total'=>int|null, 'range'=>int|null] (use raw envelope: result + total/range)
  public function get_video( string $uid ): array;             // GET /stream/{uid}
  public function update_video( string $uid, array $fields ): array; // POST /stream/{uid}  (meta, requireSignedURLs, allowedOrigins, thumbnailTimestampPct, scheduledDeletion, creator)
  public function delete_video( string $uid ): bool;           // DELETE; 404 → true
  public function create_direct_upload( array $args ): array;  // POST /stream/direct_upload → ['uploadURL','uid']
  public function create_tus_upload( int $length, string $metadata_header, array $extra_headers = [] ): array; // POST /stream?direct_user=true with Tus-Resumable: 1.0.0, Upload-Length, Upload-Metadata, (Upload-Creator); returns ['location'=>string,'uid'=>string] from Location + stream-media-id headers
  public function copy_from_url( string $url, array $args = [] ): array; // POST /stream/copy {url, meta, requireSignedURLs, allowedOrigins, thumbnailTimestampPct, creator}
  public function upload_file_basic( string $path, array $meta = [] ): array; // multipart POST /stream (≤200MB)
  public function tus_upload_file( string $path, array $meta = [], int $chunk = 52428800 ): string; // server-side tus: create then PATCH chunks to Location; returns uid
  public function list_captions( string $uid ): array;         // GET /stream/{uid}/captions
  public function upload_caption( string $uid, string $lang, string $vtt ): array; // PUT multipart field 'file'
  public function generate_caption( string $uid, string $lang ): array; // POST /captions/{lang}/generate
  public function delete_caption( string $uid, string $lang ): bool;
  public function get_caption_vtt( string $uid, string $lang ): string; // GET /captions/{lang}/vtt (text)
  public function create_clip( string $uid, float $start, float $end, array $args = [] ): array; // POST /stream/clip {clippedFromVideoUID,startTimeSeconds,endTimeSeconds,...}
  public function create_signing_key(): array;                 // POST /stream/keys → ['id','pem','jwk','created']
  public function list_signing_keys(): array;
  public function get_webhook(): array;                        // GET /stream/webhook
  public function set_webhook( string $url ): array;           // PUT /stream/webhook {notificationUrl} → includes 'secret'
  public function delete_webhook(): bool;
  public function create_downloads( string $uid ): array;      // POST /stream/{uid}/downloads
  public function get_downloads( string $uid ): array;
  public function delete_downloads( string $uid ): bool;
  public function storage_usage(): array;                      // GET /stream/storage-usage
  public function graphql( string $query, array $variables ): array; // POST {base}/graphql (absolute)
}
```

### 3.9 `Rest\Settings_Controller` — routes (U1)

| Route | Method | Perm | Notes |
|---|---|---|---|
| `/vbfc/v1/settings` | GET | `manage_options` | returns `Options::all()` minus secrets + `api_token_set` (bool), `api_token_from_constant`, `account_id_from_constant`, `signing_key_id`, `can_sign`, `webhook_url` (rest_url('vbfc/v1/webhook')), `is_configured` |
| `/vbfc/v1/settings` | POST | `manage_options` | accepts any settings keys + `api_token` (write-only; empty string = unchanged); after saving credentials calls `Status::verify_connection()`; returns same shape as GET |
| `/vbfc/v1/settings/verify` | POST | `manage_options` | `Status::verify_connection()` |
| `/vbfc/v1/settings/signing-key` | POST | `manage_options` | creates key via API, stores it; returns `{signing_key_id}` |
| `/vbfc/v1/settings/webhook` | POST | `manage_options` | `set_webhook( rest_url('vbfc/v1/webhook') )`, stores secret, `webhook_registered=true`; returns `{webhook_url}`; DELETE same route unregisters |
| `/vbfc/v1/settings/storage` | GET | `upload_files` | storage usage (cached 15 min transient `vbfc_storage_usage`) |

### 3.10 `Activator`
activate: add default options (no overwrite), schedule `vbfc_daily` (daily) cron;
deactivate: unschedule `vbfc_daily` and `vbfc_poll_processing`.
`uninstall.php`: delete options `vbfc_settings`, `vbfc_api_token`,
`vbfc_signing_key`, `vbfc_webhook_secret`, `vbfc_playlist_index`, transients
with `vbfc_` prefix; does NOT delete attachments or remote videos.

---

## 4. Media, sync, REST (U2)

### 4.1 Attachment data model (`Attachment`)

Stream-only attachments: `post_type=attachment`, `post_mime_type =
VBFC_MIME_TYPE`, `guid = Utils::watch_url( $uid )`, `post_title` = title,
`post_content` = description. Promoted local video attachments keep their
mime/file and simply gain `_vbfc_uid`.

Post meta (all registered with `register_post_meta( 'attachment', … )`,
`show_in_rest` false for secrets; the REST field below exposes them):

| Meta | Type | Meaning |
|---|---|---|
| `_vbfc_uid` | string | Stream UID |
| `_vbfc_status` | string | `pendingupload|downloading|queued|inprogress|ready|error` |
| `_vbfc_pct` | float | processing pct |
| `_vbfc_error` | string | error reason code/message |
| `_vbfc_ready` | bool | readyToStream |
| `_vbfc_duration` | float | seconds (-1 until known) |
| `_vbfc_width`, `_vbfc_height` | int | input dims |
| `_vbfc_size` | int | bytes |
| `_vbfc_thumbnail_pct` | float | thumbnailTimestampPct |
| `_vbfc_poster_id` | int | custom poster attachment id (0 = Stream frame) |
| `_vbfc_privacy` | int | Privacy::* (default SITE_DEFAULT) |
| `_vbfc_require_signed` | bool | last value pushed to Stream |
| `_vbfc_allowed_origins` | string[] | per-video override |
| `_vbfc_allow_download` | bool | |
| `_vbfc_download_url` | string | default.mp4 URL once ready |
| `_vbfc_display_embed` | bool | default true |
| `_vbfc_rating` | string | `G|PG-13|R-17|X-18` (VideoPress values) |
| `_vbfc_chapters_vtt` | string | generated chapters WebVTT |
| `_vbfc_original_uid` | string | pre-trim UID (for restore) |
| `_vbfc_captions` | array | cached captions list `[{language,label,generated,status}]` |
| `_vbfc_synced_at` | int | last GET sync timestamp |
| `_vbfc_upload_lock` | int | promote mutex timestamp |

```php
final class Attachment {
  public function register(): void; // meta, REST field, query filters, mime type registration (upload_mimes not needed; add 'video/cloudflare-stream' to wp_video_extensions? no — instead filter 'wp_mime_type_icon' and 'wp_prepare_attachment_for_js' to add vbfc data + thumbnail)
  public static function get_uid( int $attachment_id ): string;
  public static function find_by_uid( string $uid ): int; // 0 if none (meta query, cached in object cache group 'vbfc')
  public static function create_for_uid( string $uid, array $video = [], array $args = [] ): int; // creates Stream-only attachment; args: title, description, post_parent, privacy, author
  public static function apply_remote( int $attachment_id, array $video ): void; // maps CF video object → meta (status.state, pctComplete, errorReasonCode, readyToStream, duration, input.width/height, size, thumbnailTimestampPct, requireSignedURLs, meta.name→title only if title empty) and sets _vbfc_synced_at; updates _wp_attachment_metadata width/height/length/length_formatted
  public static function sync( int $attachment_id ): array|\WP_Error; // GET video and apply_remote
  public static function get_privacy( int $attachment_id ): int;
  public static function is_private( int $attachment_id ): bool;
  public static function to_rest( int $attachment_id ): array; // the 'vbfc' REST field shape (below)
}
```

REST field `vbfc` on `attachment` (read via `/wp/v2/media`), shape (also the
canonical "video" object returned by `vbfc/v1/videos/*`):
```json
{
  "id": 123, "uid": "…32hex…", "title": "…", "description": "…",
  "status": "ready", "pct": 100, "error": "", "ready": true,
  "duration": 12.3, "width": 1920, "height": 1080, "size": 12345,
  "privacy": 2, "is_private": false, "allow_download": false, "display_embed": true,
  "rating": "G", "poster": "https://…thumbnail.jpg?time=…", "poster_id": 0,
  "thumbnail_pct": 0.1, "hls": "https://…/manifest/video.m3u8 (or '' if private)",
  "watch_url": "…", "allowed_origins": [], "captions": [ … ], "chapters": [ {"start":0,"title":"Intro"} ],
  "original_uid": "", "created": "2026-…", "author": 1, "is_local": false
}
```
Query filters (on `rest_attachment_query` + `ajax_query_attachments_args`):
`vbfc_only=1` → meta `_vbfc_uid` EXISTS; `vbfc_local=1` → video mime, `_vbfc_uid`
NOT EXISTS; `vbfc_privacy=0|1|2` meta filter; `vbfc_status=ready|processing|error`.
Also in the admin media modal, Stream-only attachments must appear under the
"Video" type filter (filter `post_mime_types` is not needed; add
`posts_where`-free approach: in `ajax_query_attachments_args` when
`post_mime_type == 'video'` expand to `['video', VBFC_MIME_TYPE]`).

`wp_prepare_attachment_for_js`: add `vbfc` (to_rest subset), set `image`/`thumb`
src to Stream thumbnail, `type=video`, `subtype=cloudflare-stream`.

### 4.2 `Attachment_Sync`
- `delete_attachment` → if `delete_remote` and uid: `Client::delete_video` (and
  `_vbfc_original_uid` too). On API error other than 404: log and continue
  (filter `vbfc_block_delete_on_error` default false).
- `add_attachment` → if `auto_upload` and `wp_attachment_is('video')` and no
  uid: schedule single event `vbfc_promote_attachment` (id) → `Uploader::promote`.
- Heartbeat: `heartbeat_received` with `data['vbfc_processing'] = [ids]` →
  for each (max 20) sync if `_vbfc_synced_at` older than 10 s → respond
  `vbfc_processing => [id => to_rest subset {status,pct,ready,duration,poster,error}]`.
- Cron `vbfc_poll_processing` (single events, every 60 s while any attachment is
  non-final; scheduled by uploads) syncs up to 25 processing attachments.
- Cron `vbfc_daily`: `Status::verify_connection()`.
- `on_ready( int $id )` (called by webhook/sync when status first becomes
  `ready`): if `auto_captions` → `generate_caption( uid, lang )`; if
  `_vbfc_allow_download` → `create_downloads`; push privacy (requireSignedURLs)
  if mismatched; `do_action( 'vbfc_video_ready', $id, $uid )`.

### 4.3 `Uploader` (server-side promote)
```php
final class Uploader {
  public static function promote( int $attachment_id ): array|\WP_Error; // idempotent; mutex via _vbfc_upload_lock (10 min); if uid exists return to_rest. If attachment URL is publicly reachable (home_url not localhost/.local/.test and filter 'vbfc_use_copy_upload' true) → copy_from_url, else file ≤200MB → upload_file_basic, else tus_upload_file. Sets uid/meta, schedules polling. Applies upload args below.
  public static function upload_args( array $overrides = [] ): array; // requireSignedURLs (effective privacy), allowedOrigins (when restrict_origins: home host + admin host + allowed_origins), creator 'wp-{blog_id}-{user_id}', meta {name, wp_site: home_url()}
}
```

### 4.4 REST routes (U2)

All under `vbfc/v1`. Permission callbacks shown. `{id}` = attachment id,
`{uid}` = 32hex. All return the canonical video object unless noted.
Errors are `WP_Error` with proper `status`. Write routes require
`Status::has_credentials()` else 400 `vbfc_not_configured`.

| Route | Method | Perm | Behaviour |
|---|---|---|---|
| `/videos` | GET | `upload_files` | Remote listing (for "import existing" + media modal tab): proxies `list_videos` (search, status, after, limit≤100, asc); each item annotated with `attachment_id` if imported |
| `/videos/import` | POST | `upload_files` | body `{uid}` or `{url}` (Stream URL → uid; other http(s) URL → `copy_from_url`) → find or create attachment, sync, return video |
| `/videos/(?P<id>\d+)` | GET | `edit_post` on id | `Attachment::sync` if stale >30 s, return video |
| `/videos/(?P<id>\d+)` | POST | `edit_post` | body any of `title, description, privacy, allow_download, display_embed, rating, poster_id, thumbnail_time (seconds), allowed_origins`. Updates WP post + meta; pushes `meta.name`, `meta.description`, `requireSignedURLs` (effective), `thumbnailTimestampPct` (time/duration), `allowedOrigins` to Stream; regenerates chapters VTT from description (`Chapters::generate_vtt`); toggles downloads (create/delete) when allow_download changes and site switch allows |
| `/videos/(?P<id>\d+)` | DELETE | `delete_post` | `wp_delete_attachment( id, true )` (sync handles remote) → `{deleted:true}` |
| `/videos/(?P<id>\d+)/status` | GET | `edit_post` | force sync, return `{status,pct,ready,error,duration,poster}` |
| `/videos/(?P<id>\d+)/promote` | POST | `upload_files` + `edit_post` | `Uploader::promote` |
| `/videos/(?P<id>\d+)/clip` | POST | `edit_post` | body `{start,end}` seconds; `create_clip`; store old uid in `_vbfc_original_uid` (only if empty), set new uid, reset status → processing; returns video |
| `/videos/(?P<id>\d+)/restore` | POST | `edit_post` | swap back to `_vbfc_original_uid`, delete clip remote, clear original |
| `/videos/(?P<id>\d+)/download` | GET | `edit_post` | ensure downloads; returns `{status, url}` |
| `/uploads/direct` | POST | `upload_files` | body `{name, size, privacy?, post_id?}` → `create_direct_upload` (maxDurationSeconds 21600, upload args) → create attachment for uid (status pendingupload) → `{upload_url, uid, attachment_id}` |
| `/uploads/tus` | POST | `upload_files` | **tus creation proxy** for tus-js-client. Reads `Upload-Length`, `Upload-Metadata` (decode, keep `name`/`filename`/`filetype`; inject `requiresignedurls` if private, `maxdurationseconds 21600`, `allowedorigins` base64), optional query `privacy`, `post_id`. Calls `create_tus_upload`. Creates attachment (status pendingupload, title from filename). Responds **201** with headers `Location: <cloudflare upload url>`, `Tus-Resumable: 1.0.0`, `Access-Control-Expose-Headers: Location, Stream-Media-Id, X-VBFC-Attachment-Id`, `Stream-Media-Id: uid`, `X-VBFC-Attachment-Id: id`, body `{uid, attachment_id}`. Must also answer `OPTIONS`. Authentication: standard REST cookie + `X-WP-Nonce` header (tus-js-client sends custom headers we pass). Schedules polling |
| `/uploads/(?P<id>\d+)/complete` | POST | `edit_post` | client notifies upload finished → status `queued` if still pendingupload, schedule poll, return video |
| `/webhook` | POST | public | verify `Webhook-Signature: time=…,sig1=…` = hex HMAC-SHA256(secret, "{time}.{raw body}"), reject if missing/invalid (401) or time older than 300 s (filter `vbfc_webhook_tolerance`); find attachment by uid (create one if `meta.wp_site` equals home_url and none exists); `apply_remote`; on ready → `Attachment_Sync::on_ready`; 200 `{ok:true}` |
| `/videos/(?P<id>\d+)/captions` | GET | `edit_post` | `list_captions` (cache into `_vbfc_captions`) |
| `/videos/(?P<id>\d+)/captions/(?P<lang>[A-Za-z0-9-]+)` | POST | `edit_post` | multipart `file` (.vtt or .srt; SRT converted to VTT server-side) or JSON `{vtt}` → `upload_caption` |
| `/videos/(?P<id>\d+)/captions/(?P<lang>…)/generate` | POST | `edit_post` | `generate_caption` |
| `/videos/(?P<id>\d+)/captions/(?P<lang>…)` | DELETE | `edit_post` | `delete_caption` |
| `/captions/(?P<uid>[a-f0-9]{32})/(?P<lang>…)\.vtt` | GET | public* | Serves caption VTT (text/vtt) fetched server-side (cached 12 h transient). *If video private → `Access_Control::can_view_uid( uid, post_id param )` required |
| `/chapters/(?P<uid>[a-f0-9]{32})\.vtt` | GET | public* | Serves `_vbfc_chapters_vtt` (text/vtt) with same private check |
| `/token` | POST | public | body `{uid, post_id}` → if `Access_Control::can_view_uid` → `{token, expires, hls, poster, thumbnail}` (hls/poster built with token); else 403. Rate-limit via transient per IP (60/min) |

Raw (non-JSON) responses (`.vtt`) use `rest_pre_serve_request` to echo text with
the right content type.

### 4.5 `Access_Control`
Port of VideoPress `Access_Control`:
```php
final class Access_Control {
  public function register(): void; // save_post → clear transient vbfc_uids_{post_id}
  public static function get_post_uids( int $post_id ): array; // scans post_content for vbfc/* block attrs (uid, and playlist entries), [vbfc]/[cloudflare_stream] shortcodes, Stream URLs; resolves core/block refs one level; cached in transient 'vbfc_uids_{id}' (DAY)
  public static function can_view_uid( string $uid, int $post_id = 0 ): bool;
  // true if: video not private; OR current_user_can('upload_files'); OR (post_id given AND uid in get_post_uids(post_id) AND post is publicly viewable or current user can read_post AND !post_password_required(post)).
  // filter 'vbfc_can_view_video' ( bool $can, string $uid, int $post_id )
  public static function is_uid_private( string $uid ): bool; // via attachment privacy; unknown uid → site default
}
```

### 4.6 `Cli\Command` — `wp vbfc`
`status` (connection + counts), `list [--limit] [--search]` (remote), `import <uid|url>...`,
`import-all` (create attachments for every remote video), `sync [<id>...] [--all]`,
`promote <attachment_id>...`, `delete <attachment_id>`.

---

## 5. Rendering, blocks registration, shortcodes, embeds, playlists, stats, admin page (U3)

### 5.1 `Assets`
Registers (on `init`, priority 5):
- `vbfc-player` script = `build/player/index.js` (+asset deps) and style
  `vbfc-player` = `build/player/index.css` (also `build/player/style-index.css`
  if present — check both). Not enqueued by default.
- Localized via `wp_add_inline_script( 'vbfc-player', 'window.vbfcPlayerSettings = …', 'before' )`:
  `{ restUrl: rest_url('vbfc/v1/'), tokenEndpoint: rest_url('vbfc/v1/token'), customerHost, preloadDisabled, downloadDisabled, i18n: {…} }`.
  (no nonce required for token endpoint; include `nonce` for logged-in users so
  cookies auth works: `wp_create_nonce('wp_rest')`).
- Editor state for blocks (`enqueue_block_editor_assets`):
  `window.vbfcEditorState = { isConfigured, hasCredentials, canSign, customerHost, customerCode, settingsUrl (admin.php?page=vbfc-settings → use admin_url('upload.php?page=vbfc#/settings')), dashboardUrl, defaultPrivacy (bool private_for_site), preloadDisabled, downloadDisabled, autoCaptions, restNamespace:'vbfc/v1', allowedMimeTypes:[…], maxBasicUploadBytes: 209715200, siteLocale }`
  attached before the `vbfc-video-editor-script` handle (the block's editorScript
  handle as generated by `register_block_type` is `vbfc-video-editor-script`) —
  safest: add to a tiny registered handle `vbfc-editor-state` (empty src, inline
  script) that `build/editor/index.js` registration depends on, and also print
  it via `wp_add_inline_script` on `vbfc-editor` (the `build/editor/index.js`
  handle) which is enqueued on `enqueue_block_editor_assets`.
- `vbfc-editor` = `build/editor/index.js` enqueued on `enqueue_block_editor_assets`.

### 5.2 `Blocks`
`register_block_type( VBFC_PLUGIN_DIR . 'build/blocks/video', [ 'render_callback' => [ Player_Renderer::class, 'render_block' ] ] )`;
same for `playlist` (`Playlists::render_block`) and `latest-videos`
(`Playlists::render_latest_block`). Blocks with `render` in block.json are not
used — render callbacks are PHP-side. Registers block category? No — use
`media` category. Adds a block variation? No (JS side).

### 5.3 `Player_Renderer` — THE markup contract

```php
final class Player_Renderer {
  public static function render_block( array $attributes, string $content = '', $block = null ): string;
  public static function render( array $args ): string; // shared by shortcode/embed/core-video override
  public static function normalize_args( array $args ): array; // fills defaults, sanitizes
  public static function player_config( array $args ): array; // the JSON consumed by src/player
  public static function enqueue(): void; // wp_enqueue_script/style 'vbfc-player'
}
```
`$args` (= block attributes; shortcode/embed map onto these):
`uid, id (attachment), autoplay, controls (default true), loop, muted,
playsinline (default true), preload ('metadata'), poster (url), posterData
({type:'video-frame'|'media-library', atTime (ms), id, url, previewOnHover,
previewAtTime, previewLoopDuration}), startTime (seconds), caption (html),
align, maxWidth, videoRatio (float, height/width*100), seekbarColor,
seekbarLoadingColor, seekbarPlayedColor, tracks ([{src,kind,srcLang,label,default}]),
showCaptions (bool, default text track on), playbackRates (bool default true),
showTitle (bool), title, description, privacySetting (0|1|2, default 2 = inherit attachment),
allowDownload (null|bool), anchor, className, chapters (bool default true),
qualityMenu (bool default true), isExample`.

Output (single root):
```html
<figure class="wp-block-vbfc-video vbfc-player {align} {className}" id="{anchor}" style="--vbfc-seekbar:…;--vbfc-loaded:…;--vbfc-played:…;max-width:…">
  <div class="vbfc-player__wrapper" style="aspect-ratio: {w} / {h};">
    <div class="vbfc-player__facade" data-vbfc-player='{JSON player_config}'>
      <img class="vbfc-player__poster" src="{poster}" alt="" loading="lazy" decoding="async" />   (omitted if no poster)
      <button type="button" class="vbfc-player__play" aria-label="Play video: {title}"><svg…/></button>
      <noscript><a href="{watch_url}">{title or 'Watch video'}</a></noscript>
    </div>
  </div>
  <figcaption class="wp-element-caption">{caption}</figcaption>  (only if caption)
</figure>
```
Missing/invalid uid → empty string on the front end; in REST/editor context
(`wp_is_json_request()`/`REST_REQUEST`) return a small notice div.

`player_config` JSON (consumed by U4):
```json
{
  "uid": "…", "postId": 12, "needsToken": false,
  "sources": [{"src":"https://customer-x.cloudflarestream.com/<uid>/manifest/video.m3u8","type":"application/x-mpegURL"}],
  "poster": "…", "title": "…", "description": "…",
  "autoplay": false, "controls": true, "loop": false, "muted": false, "playsinline": true,
  "preload": "metadata", "startTime": 0,
  "tracks": [{"src":"…/vbfc/v1/captions/<uid>/en.vtt?post_id=12","kind":"captions","srclang":"en","label":"English","default":false}],
  "chapters": "…/vbfc/v1/chapters/<uid>.vtt?post_id=12" | null,
  "showCaptions": false, "playbackRates": [0.5,0.75,1,1.25,1.5,2] | [],
  "download": "…default.mp4" | null,
  "qualityMenu": true, "showTitle": false,
  "previewOnHover": null | {"atTime": 0, "duration": 4},
  "rating": "G",
  "i18n": {"privateError": "…"}
}
```
Rules:
- Private (effective privacy of attachment or `privacySetting`=1, or attachment
  `_vbfc_require_signed`): `needsToken=true`, `sources=[]`, poster: if
  `Access_Control::can_view_uid(uid, post)` at render time AND page is not
  cached for anonymous (we cannot know) — **always** fetch token client-side;
  server poster for private videos = custom media-library poster if set, else
  none (player shows a neutral placeholder). Tokens are never printed into
  HTML (page caches).
- Captions tracks come from `_vbfc_captions` (status ready) of the attachment,
  plus block `tracks`. Chapters URL only when `_vbfc_chapters_vtt` non-empty.
- `preload_disabled` → preload `none`; `download_disabled` → `download=null`.
- autoplay ⇒ muted+playsinline forced true (browser policy).
- Calls `self::enqueue()` whenever markup is produced.
- Adds `<link rel="preconnect" href="https://{customerHost}">` once via `wp_head`
  hook when any player rendered? (simple approach: `wp_resource_hints` filter
  adding customer host always on front end when configured.)

### 5.4 `Chapters`
```php
final class Chapters {
  public static function parse( string $description, float $duration = 0 ): array; // VideoPress rules: lines matching /^\s*(?:(\d{1,2}):)?(\d{1,2}):(\d{2})\s*[-–—:]?\s*(.+)$/; first must be 00:00; ≥3 chapters? (VideoPress requires first at 0 and min 2) — accept ≥2 chapters, strictly increasing, each ≥10 s apart is NOT required; returns [['start'=>sec,'title'=>str],...] or [] if invalid
  public static function generate_vtt( array $chapters, float $duration ): string; // "WEBVTT\n\n1\n00:00:00.000 --> 00:01:05.000\nTitle\n\n…" last cue ends at duration (or start+1h if unknown)
  public static function update_for_attachment( int $id ): void; // parse post_content → store _vbfc_chapters_vtt ('' if invalid)
}
```

### 5.5 `Shortcodes`
`[vbfc]` and `[cloudflare_stream]`: first positional attr or `uid`/`id` (uid or
Stream URL); attrs `w` (maxWidth px), `h` (ignored unless w), `at` (startTime
s), `loop`, `autoplay`, `muted`, `controls` (default true), `playsinline`
(default true), `preload`, `poster` (url), `cover` (ignored, compat),
`caption`. Booleans accept `1|true|yes`. → `Player_Renderer::render`.

### 5.6 `Embeds`
- `wp_embed_register_handler( 'vbfc', Utils::url_regex(), … )` → render.
- `embed_oembed_html`/`pre_oembed_result`: n/a.
- `wp_video_shortcode_override` ( $html, $attr ): if `src`/`mp4`/… is a Stream URL
  or the shortcode's attachment has `_vbfc_uid` → render.
- `render_block_core/video`: if block `id` attachment has `_vbfc_uid` and the
  local file is missing/`VBFC_MIME_TYPE` → replace with player render (mapping
  autoplay/loop/muted/controls/playsInline/preload/poster/caption).
- `render_block_core/embed`: if `url` matches → render.
- `default_content` + `default_title`: `post-new.php?vbfc_uid=<uid>&_wpnonce=<wp_create_nonce('vbfc-new-post')>` → `<!-- wp:vbfc/video {"uid":"…","id":N} /-->`.

### 5.7 `Playlists` (+ `Rest\Playlists_Controller`)
Storage: option `vbfc_playlist_index` (autoload no) =
`['playlists' => [ id(string, uniqid) => ['id','title','description','entries'=>[['uid','title'?]],'updated'] ] ]`.
```php
final class Playlists {
  public static function all(): array; public static function get( string $id ): ?array;
  public static function save( array $playlist ): array; // sanitize; creates id if missing
  public static function delete( string $id ): bool;
  public static function entry_data( string $uid ): array; // {uid,title,duration,poster,is_private} from attachment, fallback cached remote GET (transient vbfc_video_{uid}, 1h)
  public static function render_block( array $attrs, string $content = '', $block = null ): string;
  public static function render_latest_block( array $attrs, string $content = '', $block = null ): string;
}
```
REST `vbfc/v1/playlists` GET (`edit_posts`) list, POST create (`upload_files`);
`/playlists/(?P<id>[a-z0-9]+)` GET/POST/DELETE.

Playlist block render (`vbfc/playlist` attrs: `source` 'own'|'index',
`playlistId`, `entries` [{uid,title}], `title`, `showTitles` (true),
`showDurations` (true), `layout` 'list'|'grid', `autoplayNext` (true), `loop`
(false), `align`, `className`):
```html
<div class="wp-block-vbfc-playlist vbfc-playlist is-layout-{layout}" data-vbfc-playlist='{"autoplayNext":true,"loop":false}'>
  <h3 class="vbfc-playlist__title">…</h3>?
  <div class="vbfc-playlist__stage">{Player_Renderer::render( first entry )}</div>
  <ol class="vbfc-playlist__entries">
    <li class="vbfc-playlist__entry is-active" data-vbfc-entry='{player_config}'>
      <button type="button" class="vbfc-playlist__entry-button"><img …/><span class="vbfc-playlist__entry-title">…</span><span class="vbfc-playlist__entry-duration">1:23</span></button>
    </li>…
  </ol>
</div>
```
Latest-videos block (`vbfc/latest-videos` attrs: `count` (5, 1–20), `layout`,
`showTitles`, `showDurations`, `autoplayNext`, `align`, `className`) queries
newest ready, non-private-or-viewable attachments with `_vbfc_uid` and renders
the same playlist markup.

### 5.8 `Stats` (+ `Rest\Stats_Controller`)
GraphQL query against `viewer.accounts(filter:{accountTag})`:
`streamMinutesViewedAdaptiveGroups(limit, filter:{date_geq,date_leq,uid?}, orderBy:[sum_minutesViewed_DESC]) { sum { minutesViewed } dimensions { uid date } }`
and `videoPlaybackEventsAdaptiveGroups … { count dimensions { uid date } }`.
Cached 1 h transient per (range, uid). If query errors (permission), return
`{available:false, error}`.
REST: `GET /vbfc/v1/stats?period=7|30|90&uid=` (`upload_files`) →
`{available, period, totals:{minutes_viewed, views}, by_day:[{date,minutes,views}], top:[{uid,attachment_id,title,minutes,views}]}`.
Also a dashboard widget (`wp_add_dashboard_widget('vbfc_top_videos')`, cap
`upload_files`) listing top 5 videos last 7 days (server-rendered, cached).

### 5.9 `Admin_Page`
`add_media_page( 'Cloudflare Stream', 'Cloudflare Stream', 'upload_files', 'vbfc', render )`
rendering `<div id="vbfc-admin" class="vbfc-admin"></div>`; also a top-level
convenience `add_options_page( 'Cloudflare Stream', …, 'manage_options',
'vbfc-settings' )` that redirects to `upload.php?page=vbfc#/settings`.
Enqueue `build/admin/index.js` + css (`wp-components` style dependency) only on
that screen with inline `window.vbfcAdmin = { restNamespace, nonce:
wp_create_nonce('wp_rest'), contentNonce: wp_create_nonce('vbfc-new-post'),
siteId, userId, isConfigured, hasCredentials, canManageOptions, customerHost,
settings: Options-without-secrets, maxBasicUploadBytes, allowedMimeTypes,
newPostUrl: admin_url('post-new.php'), mediaUrl: admin_url('upload.php'),
locale }`. Also: admin notice on Plugins/Media screens when not configured
(dismissible per user via user meta `vbfc_notice_dismissed`), plugin action
link "Settings", and media row action "Upload to Cloudflare Stream" for local
videos (`admin-post.php?action=vbfc_promote&id=…&_wpnonce`), with handler
calling `Uploader::promote` and redirecting back.

---

## 6. Frontend player & shared JS (U4)

### 6.1 `src/shared/` (importable by U5, U6, U7 via relative paths)
- `src/shared/constants.js`: `UID_REGEX`, `REST_NAMESPACE='vbfc/v1'`,
  `PRIVACY = {PUBLIC:0, PRIVATE:1, SITE_DEFAULT:2}`, `RATINGS = ['G','PG-13','R-17','X-18']`,
  `MAX_BASIC_UPLOAD_BYTES = 200*1024*1024`, `ACCEPTED_VIDEO_TYPES` (mp4, mov, mkv,
  avi, flv, mpeg-ts, mxf, 3gp, webm, mpg, quicktime mimes + extensions list).
- `src/shared/url.js`: `isValidUid(s)`, `parseUidFromUrl(url)` (same patterns as
  PHP), `customerHost()` (from `window.vbfcEditorState?.customerHost ||
  window.vbfcAdmin?.customerHost || window.vbfcPlayerSettings?.customerHost ||
  'videodelivery.net'`), `hlsUrl(x)`, `thumbnailUrl(x, {time,height,width,fit})`,
  `watchUrl(uid)`, `iframeUrl(x)`.
- `src/shared/api.js` (uses `@wordpress/api-fetch`): `getVideo(id)`,
  `updateVideo(id, data)`, `deleteVideo(id)`, `getVideoStatus(id)`,
  `importVideo({uid|url})`, `promoteVideo(id)`, `listRemoteVideos(query)`,
  `clipVideo(id,{start,end})`, `restoreVideo(id)`, `listCaptions(id)`,
  `uploadCaption(id, lang, file|{vtt})`, `generateCaption(id, lang)`,
  `deleteCaption(id, lang)`, `getSettings()`, `saveSettings(data)`,
  `verifyConnection()`, `createSigningKey()`, `registerWebhook()`,
  `unregisterWebhook()`, `getStorage()`, `getStats(params)`, `listPlaylists()`,
  `getPlaylist(id)`, `savePlaylist(p)`, `deletePlaylist(id)`,
  `requestDirectUpload({name,size,privacy,postId})`, `completeUpload(id)`,
  `getPlaybackToken(uid, postId)`. Paths exactly per §3.9/§4.4/§5.7/§5.8.
- `src/shared/upload.js`: `uploadVideo(file, { privacy, postId, onProgress(pct, bytesUploaded, bytesTotal), onCreated({uid, attachmentId}), signal })`
  → returns `{ uid, attachmentId, pause(), resume(), abort(), promise }`.
  Uses tus-js-client `Upload` with `endpoint: wpApiSettings root + 'vbfc/v1/uploads/tus'`
  (compute root via `apiFetch`'s root: use `window.wpApiSettings?.root ||
  window.vbfcAdmin?.restRoot || '/wp-json/'`), `headers: {'X-WP-Nonce': nonce}`
  (nonce from `window.wpApiSettings?.nonce || window.vbfcAdmin?.nonce || window.vbfcEditorState?.nonce`),
  `chunkSize: 50*1024*1024`, `metadata: {name: file.name, filetype: file.type}`,
  `removeFingerprintOnSuccess: true`, `retryDelays: [0,1000,3000,5000,10000]`,
  `onAfterResponse` to capture `Stream-Media-Id` / `X-VBFC-Attachment-Id` from the
  creation response; IMPORTANT: tus-js-client must not send the WP nonce /
  cookies to the Cloudflare upload host — use `onBeforeRequest` to delete the
  `X-WP-Nonce` header when the request URL is not same-origin. On success
  calls `completeUpload(attachmentId)`.
- `src/shared/chapters.js`: `parseChapters(description)` → `[{start,title}]`
  (same rules as PHP), `validateChapters(description)` → `{valid, errors[]}`,
  `generateChaptersVtt(chapters, duration)`, `formatTimestamp(sec)`.
- `src/shared/format.js`: `formatDuration(sec)`, `formatBytes(n)`.
- `src/shared/srt.js`: `srtToVtt(text)`.

### 6.2 `src/player/` (entry `src/player/index.js` → `build/player/index.js`)
- Imports `video.js`, `video.js/dist/video-js.css`, `videojs-contrib-quality-menu`
  (+ its CSS `videojs-contrib-quality-menu/dist/videojs-contrib-quality-menu.css`
  if present), and `./style.scss`.
- Exports nothing; on DOMContentLoaded (and immediately if already loaded) calls
  `initAll(document)`; also exposes `window.vbfcPlayers = { init(el), initAll(root), get(id), registry: Map }`.
- `initAll` finds `[data-vbfc-player]` not yet initialised; uses
  IntersectionObserver (rootMargin 200px) to *upgrade* facades lazily; autoplay
  or `previewOnHover` players upgrade when visible; others also upgrade on facade
  click (click → upgrade + play). Fallback without IO: upgrade immediately.
- Upgrade: parse config; if `needsToken` → POST `tokenEndpoint` `{uid, post_id}`
  (with `X-WP-Nonce` if available, `credentials: 'same-origin'`) → use returned
  `hls`/`poster`; on 403 render `.vbfc-player__error` with `i18n.privateError`.
  Create `<video-js class="video-js vjs-vbfc vjs-big-play-centered" playsinline>`
  replacing facade content, `videojs(el, options)` where options =
  `{controls, autoplay: autoplay ? 'muted' : false, loop, muted, preload, poster,
  fluid: false, fill: true, playbackRates, sources, html5: {vhs: {overrideNative: !videojs.browser.IS_SAFARI}, nativeAudioTracks: false, nativeVideoTracks: false}, userActions: {hotkeys: true}, controlBar: {skipButtons: {forward: 10, backward: 10}, pictureInPictureToggle: true}, titleBar: showTitle}`.
  Add remote text tracks (captions, chapters with `kind:'chapters'`), enable
  `showCaptions` default track, `qualityMenu` plugin when `player.qualityMenu`
  exists (hide if < 2 levels), seek to `startTime` on `loadedmetadata`, download
  button (custom `vjs-vbfc-download` Button component linking `download`), rating
  overlay for `R-17`/`X-18` (click-through "This video is rated … Continue"),
  `previewOnHover`: muted, seek atTime, play on mouseenter / pause+reset on
  mouseleave, loop within duration until first real click.
  If a facade click triggered upgrade, call `player.play()`.
  Dispatch DOM CustomEvents on the figure: `vbfc:ready`, `vbfc:play`, `vbfc:pause`,
  `vbfc:ended` (detail `{player, uid}`).
- MutationObserver disposes players whose element is removed.
- Playlists (`[data-vbfc-playlist]`): on entry click, set active class, swap the
  stage player source: dispose current player and re-render facade with the
  entry's config, upgrade and play; `ended` → next entry when `autoplayNext`
  (wrap when `loop`). Keyboard accessible (buttons).
- `style.scss`: facade (poster cover, centered play button 64px, focus ring),
  aspect-ratio wrapper, `.vjs-vbfc` skin using CSS vars `--vbfc-seekbar`,
  `--vbfc-loaded`, `--vbfc-played` for `.vjs-progress-holder`,
  `.vjs-load-progress`, `.vjs-play-progress, .vjs-volume-level`; playlist
  layouts (list: stage + side list ≥ 782px, grid), error state, rating overlay.
- Also export (for editor use) from `src/player/create-player.js`:
  `createPlayer(containerEl, config, { doc })` returning the video.js player and
  `disposePlayer(player)`. U5 imports this for the editor preview
  (`import { createPlayer } from '../../player/create-player'`) — must work inside
  the editor iframe (use `containerEl.ownerDocument`).

---

## 7. Video block (U5) — `src/blocks/video/`

`block.json`: `apiVersion: 3`, `name: vbfc/video`, `title: "Cloudflare Stream Video"`,
`category: media`, `icon` set in JS, `description`, `keywords: [video, cloudflare,
stream, movie, hls]`, `textdomain`, `supports: { align: ['wide','full','left','right','center'], anchor: true, html: false, spacing: {margin: true}, reusable: true }`,
`editorScript: file:./index.js`, `editorStyle: file:./index.css`,
`style: ["file:./style-index.css", "vbfc-player"]`, **no** `viewScript`
(PHP render enqueues `vbfc-player`), `example: { attributes: { isExample: true } }`.

Attributes (all serialized in the comment delimiter; `save` returns `null`):
```
uid string · id number · src string (watch url) · title string · description string
autoplay bool=false · controls bool=true · loop bool=false · muted bool=false · playsinline bool=true
preload string='metadata' · poster string · posterData object={} · startTime number=0
caption string(rich-text html) · maxWidth string='100%' · videoRatio number (height/width*100)
seekbarColor string · seekbarLoadingColor string · seekbarPlayedColor string
tracks array=[] · showCaptions bool=false · playbackRates bool=true · qualityMenu bool=true · showTitle bool=false · chapters bool=true
privacySetting number=2 · allowDownload bool · displayEmbed bool=true · rating string
duration number · isPrivate bool · isExample bool=false
```

Editor UX (port of VideoPress `edit.tsx`):
- **Placeholder** (no uid): `MediaPlaceholder`-style UI with: "Upload" (file input,
  accepts video types) → `uploadVideo` (tus) with progress screen (progress
  bar %, bytes, pause/resume, cancel, editable title field saved via
  `updateVideo` once attachment exists, poster frame picker disabled until
  processing). "Media Library" (`MediaUpload` allowedTypes ['video']) → if
  attachment has `vbfc.uid` use it; else `promoteVideo(id)` with spinner.
  "Insert from URL" → `parseUidFromUrl` → `importVideo({uid})` or (non-Stream
  URL) `importVideo({url})`. When `!vbfcEditorState.isConfigured` show a notice
  + link to settings and disable upload.
- Lock post saving (`lockPostSaving('vbfc-upload-{clientId}')`) during uploads.
- **Processing state**: poll `getVideoStatus(id)` every 3 s (backoff to 10 s)
  until `ready`; show "Processing… N%"; error → notice with retry/replace.
- **Ready**: editor preview player via `createPlayer` (from U4) inside the
  block (non-interactive overlay until selected so the block can be selected;
  `useBlockProps`), keyed on uid/poster/tracks; for private videos fetch token
  via `getPlaybackToken(uid, postId)` (editors pass `upload_files` check).
  `RichText` caption (`figcaption`).
- **Toolbar**: Replace (same three sources), Poster image (Media library image
  or "Select frame" → `PosterPicker`), Manage captions (`CaptionsModal`),
  Chapters (`ChaptersModal`), Trim (`TrimModal`), caption toggle.
- **Inspector**: *Details* (title, description textarea with chapters validation
  hint; saved to server on post save via `useEffect` on
  `isSavingPost && !isAutosavingPost` diffing against last synced values →
  `updateVideo`), *Playback* (autoplay, loop, muted, controls, playsinline,
  preload select, start time `TimestampControl`, playback rates, quality menu,
  show title, captions on by default, chapters), *Poster & preview* (poster
  frame picker, preview on hover toggle with at-time + duration), *Privacy &
  rating* (privacy select Site default/Public/Private, allow download (hidden if
  site disabled), display embed, rating select), *Dimensions* (max width), and
  color settings panel (`PanelColorSettings`) for seekbar colours. Link
  "Edit in Cloudflare Stream library" → `vbfcAdmin` dashboard URL `#/video/{id}`.
- **Transforms** (`transforms.js`): from `files` (isMatch video mime & configured)
  → creates block then uploads; from `core/video` (maps attrs; if `id` →
  promote on mount via `src` flag `promoteFromId`), from `core/embed` (url
  matches Stream), `raw` paste of Stream URL / bare uid; to `core/embed` is not
  provided.
- `deprecated.js`: none (v1).
- Icon: an SVG camera/play icon in `icon.js`.

`src/components/` (U5; shared with U7 admin details screen; every component
takes plain props, no block-specific context):
- `PosterPicker({ uid, duration, value: {atTime}, onChange, token })` — scrub
  slider + live `thumbnailUrl(uid,{time})` preview image.
- `TimestampControl({ value (seconds), max, onChange, label })`.
- `CaptionsModal({ attachmentId, uid, onClose, onChange(tracks) })` — list
  (language, label, generated badge, status), upload (.vtt/.srt + language
  select from `src/components/captions-modal/languages.js`), generate (language
  select) with polling until ready, delete with confirm.
- `ChaptersModal({ description, duration, onSave(description), onClose })` —
  editable rows (time + title) ↔ description lines, validation via shared
  chapters.js.
- `TrimModal({ attachmentId, uid, duration, originalUid, onDone(video), onClose })`
  — range (start/end) with video preview (createPlayer) and `clipVideo` /
  `restoreVideo`.
- `UploadProgress({ file, progress, bytesUploaded, bytesTotal, paused, onPause, onResume, onCancel, title, onTitleChange })`.
- `PrivacySelect`, `RatingSelect`.
- `index.js` re-exports.

`src/editor/index.js` (U5): `editor.BlockEdit` filter adding a toolbar button
"Move to Cloudflare Stream" on `core/video` blocks that have an `id`
(when configured) → `replaceBlock` with `vbfc/video` transform result; register
a `core/embed` block variation "Cloudflare Stream" (patterns: Stream URL regex,
`attributes.providerNameSlug: 'cloudflare-stream'`) — PHP embed handler renders
it.

---

## 8. Admin dashboard (U7) — `src/admin/`

Entry `src/admin/index.js` renders `<App/>` into `#vbfc-admin` using
`createRoot` from `@wordpress/element`; imports `@wordpress/dataviews/build-style/style.css`
(if path exists; else `@wordpress/dataviews/build-style/style.css`) and
`./style.scss`. State: `@tanstack/react-query` `QueryClientProvider`, notices
via `core/notices` + `SnackbarList`. Hash router (`#/library`, `#/video/:id`,
`#/upload`, `#/playlists`, `#/playlists/:id`, `#/stats`, `#/settings`) with
`TabPanel`-like nav header (Library, Playlists, Stats, Settings) + "Add video"
primary button.
- **CredentialsGate**: when `!vbfcAdmin.isConfigured` and route ≠ settings →
  setup card (fields account id, API token, (customer code auto), Save & verify)
  — managers only; others see a message.
- **Library** (`DataViews`): data from `/wp/v2/media?vbfc_only=1&media_type`
  not needed (`vbfc_only=1`), `per_page`, `page`, `search`, `orderby`
  (date|title), `order`, `vbfc_privacy`, `vbfc_status`; total from
  `X-WP-Total` headers (`apiFetch({ parse:false })`). Fields: thumbnail (Stream
  thumbnail `?height=180`), title, duration, status badge (processing % live via
  polling `getVideoStatus` for non-ready rows every 5 s), privacy, upload date,
  size. Layouts table + grid; persisted view in localStorage key
  `vbfc-library-view-{siteId}-{userId}`. Actions: Edit details (→ `#/video/id`),
  Copy watch URL, Add to new post (`newPostUrl?vbfc_uid=…&_wpnonce=contentNonce`),
  Make public / Make private / Site default (bulk), Delete (bulk, confirm
  modal). Secondary tab "Local videos" (`/wp/v2/media?media_type=video&vbfc_local=1`)
  with "Upload to Cloudflare Stream" action (bulk; `promoteVideo`), and
  "Import from Cloudflare" panel listing remote videos (`listRemoteVideos`) not
  yet imported with Import action.
- **Upload** (also as a dropzone overlay on Library): `DropZone` + `FormFileUpload`,
  validates type/size, queue of `uploadVideo` jobs with `UploadProgress` rows,
  pause/resume/cancel, then link to details. Storage meter (`getStorage`).
- **Video details** (`#/video/:id`): preview (createPlayer with token if
  private), editable title/description (dirty state, Save button, unsaved-changes
  `beforeunload` guard), chapters validation hint + ChaptersModal, PosterPicker
  (frame) or media-library poster (`MediaUpload` requires `wp_enqueue_media` —
  U3 enqueues it on the admin page), privacy, allow download (+ download link),
  display embed, rating, allowed origins (token field), CaptionsModal launcher +
  inline list, TrimModal, info card (uid, status, duration, dimensions, size,
  created, watch URL, HLS URL copy, shortcode copy `[vbfc {uid}]`), Delete,
  Add to new post.
- **Playlists**: list (title, count, updated) + editor (title, description,
  ordered entries with add-from-library picker modal (searchable list of
  Stream attachments), reorder up/down, remove), save/delete.
- **Stats**: period select (7/30/90), totals cards, simple SVG bar chart of
  minutes per day (no chart lib), top videos table; graceful message when
  `available=false` (token lacks Analytics:Read).
- **Settings** (managers): Connection (account id, API token masked w/
  "token set" state, constants note, customer code (read-only, auto-detected,
  editable advanced), Test connection with status), Privacy & playback
  (private_for_site, token_ttl, preload_disabled, download_disabled),
  Embedding (restrict_origins + allowed_origins token field), Uploads
  (auto_upload, delete_remote), Captions (auto_captions, captions_language),
  Signing key (status + Create/rotate), Webhook (status, URL, Register /
  Unregister, warning that Cloudflare allows one webhook per account), storage
  meter.

---

## 9. Tests & tooling (U8)

- `phpunit.xml.dist`: bootstrap `tests/phpunit/bootstrap.php`, testsuite
  `tests/phpunit` suffix `Test.php`.
- `tests/phpunit/bootstrap.php`: works in two modes: (a) **wp-codebox**
  `wordpress.phpunit` (WordPress already loaded in Playground and plugin active;
  detect `defined('ABSPATH') && function_exists('add_action')`) and (b) classic
  WP test lib via `WP_TESTS_DIR` (load `functions.php`, `tests_add_filter(
  'muplugins_loaded', load plugin + mock )`, `bootstrap.php`). Loads
  `tests/phpunit/includes/class-cf-mock.php` and a base `TestCase` that extends
  `WP_UnitTestCase` when available else `Yoast\PHPUnitPolyfills\TestCases\TestCase`.
  Investigate what wp-codebox's `wordpress.phpunit` harness provides (read
  wp-codebox source in the scratchpad `ref/wp-codebox/packages/runtime-playground/src`
  for the phpunit handler) and make tests run there for real.
- `tests/phpunit/includes/class-cf-mock.php`: `CF_Mock` — hooks
  `pre_http_request`, routes `api.cloudflare.com/client/v4/accounts/{acct}/stream…`
  (and graphql, tokens/verify) to fixture JSON in `tests/fixtures/cloudflare/`,
  records requests (`CF_Mock::$requests`), allows per-test overrides
  (`CF_Mock::respond( $method, $path_regex, $status, $body, $headers )`), returns
  `Location` + `stream-media-id` headers for tus creation.
- Test classes (each `*Test.php`): Utils (uid parsing for every URL form,
  URLs), Token_Signer (generate an RSA key with openssl in the test, sign,
  verify signature with public key, claims), Options/Settings REST (caps,
  secrets never returned, constants override), Client (each method hits the
  right method/path/body; error mapping; 404 delete is success), Attachment
  (create_for_uid, apply_remote mapping, REST field, query filters), Uploads
  REST (direct upload & tus proxy headers/201/Location, attachment created, caps),
  Webhook (valid signature accepted & updates meta; bad/expired signature 401),
  Videos REST (update pushes to Stream, privacy → requireSignedURLs, delete,
  clip/restore, captions proxy), Access_Control + token endpoint (public vs
  private, post embedding, password-protected), Player_Renderer (markup contract:
  data-vbfc-player JSON fields, private → no sources & needsToken, autoplay
  forces muted, preload_disabled, caption, colors CSS vars), Chapters (parse +
  VTT), Shortcodes, Embeds (URL → player, [video] override, default content),
  Playlists (CRUD + render), Stats (GraphQL mock + caching), Attachment_Sync
  (delete sync, on_ready auto captions, heartbeat), CLI (skip if no WP_CLI).
- `tests/fixtures/cloudflare/*.json`: realistic CF envelopes: `video-ready.json`,
  `video-processing.json`, `videos-list.json`, `direct-upload.json`,
  `captions-list.json`, `signing-key.json`, `webhook.json`, `clip.json`,
  `downloads.json`, `storage-usage.json`, `graphql-stats.json`,
  `token-verify.json`, `error-auth.json`.
- `tests/codebox/`: mu-plugin `cf-api-mock/cf-api-mock.php` (Plugin Name header;
  reuses fixtures; enabled in recipes via `extra_plugins … loadAs: mu-plugin`),
  `seed.php` (configure settings, signing key from a generated test RSA key,
  create attachments + posts at fixed slugs with block/shortcode/embed content),
  recipes: `phpunit.recipe.json`, `smoke.recipe.json` (activate, seed, REST
  checks, block-render for each block, run-php assertions on rendered HTML),
  `editor.recipe.json` (editor-validate-blocks on `fixtures/blocks.html`,
  editor-actions insert vbfc/video & save), `frontend.recipe.json`
  (browser-probe the seeded post: `.vbfc-player` exists, video.js initialised
  after click, no page errors). `tests/codebox/run.mjs`: resolves the
  wp-codebox CLI (env `WP_CODEBOX_DIR` or `../wp-codebox`, else `npx
  wp-codebox`), runs `recipe validate` then each recipe, prints a summary and
  exits non-zero on failure. Use the scratchpad build of wp-codebox for local
  runs: `WP_CODEBOX_DIR=<scratchpad>/ref/wp-codebox`.
- `phpcs.xml.dist` (WordPress-Extra, text domain, prefixes `vbfc`,
  `VideoBlockForCloudflare`, PHPCompatibilityWP 7.4-), `readme.txt` (wp.org format:
  description, features list mirroring VideoPress, installation incl.
  API token permissions (Account › Stream › Edit; optional Account Analytics › Read),
  FAQ (privacy/signed URLs, CSP: `media-src blob: https://*.cloudflarestream.com`,
  `connect-src https://*.cloudflarestream.com https://upload.cloudflarestream.com https://upload.videodelivery.net`,
  `img-src https://*.cloudflarestream.com`), changelog), `README.md` dev docs,
  `.github/workflows/ci.yml` (npm ci, build, lint, composer install, phpcs,
  php -l, wp-codebox phpunit + smoke recipes).
