=== Video Block for Cloudflare ===
Contributors: ryanmorash
Tags: video, cloudflare, stream, video player, hls
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Host videos on Cloudflare Stream and play them with a fast video.js player: a VideoPress-style block, library and uploader for WordPress.

== Description ==

Video Block for Cloudflare Stream brings a VideoPress-like video experience to any WordPress site, backed by your own [Cloudflare Stream](https://www.cloudflare.com/products/cloudflare-stream/) account. Videos are uploaded straight from WordPress to Cloudflare (resumable, so large files survive flaky connections), encoded for adaptive streaming and played with [video.js](https://videojs.com/) 8 with HLS built in.

Your videos stay in the WordPress Media Library as attachments, so they work with the tools you already know, while Cloudflare handles storage, encoding and global delivery.

= Features =

* **Cloudflare Stream Video block** – upload a file, pick from the Media Library or paste a Stream URL. Shows upload progress (pause, resume, cancel), processing status and an in-editor preview.
* **Resumable uploads** – files of any size are uploaded with the tus protocol through a same-origin proxy; your API token is never exposed to the browser.
* **Fast, lazy player** – a lightweight poster "facade" is rendered by PHP and upgraded to video.js only when needed, with HLS adaptive streaming, a quality menu, playback speeds, picture-in-picture, keyboard shortcuts and skip buttons.
* **Privacy** – public, private or "site default" per video. Private videos use Cloudflare signed URLs; short-lived tokens are signed locally and only issued to visitors who may read the post that embeds the video (password-protected and unpublished posts are respected).
* **Captions & subtitles** – upload WebVTT or SRT files, or let Cloudflare generate captions automatically (optionally for every new video).
* **Chapters** – write `00:00 Intro` style timestamps in the description and viewers get a chapters menu.
* **Poster & preview** – choose any frame or a Media Library image as the poster, and optionally preview the video on hover.
* **Trim** – create a trimmed version of a video and restore the original at any time.
* **Downloads** – allow viewers to download an MP4 per video, with a site-wide kill switch.
* **Ratings, titles, colours** – content ratings with a click-through warning, optional title bar and seek bar colours that match your theme.
* **Library dashboard** (Media › Cloudflare Stream) – search, filter and sort your videos in a table or grid, edit details, bulk change privacy, import existing Cloudflare videos, upload with drag and drop, and see storage usage.
* **Playlists** – build playlists in the dashboard and show them with the Playlist block, or show your newest uploads with the Latest Videos block.
* **Stats** – minutes viewed and views per day plus your top videos (Cloudflare Analytics), and a "Top videos" dashboard widget.
* **Move existing videos** – send local Media Library videos to Cloudflare Stream individually, in bulk, or automatically on upload; convert core Video blocks with one click.
* **Embeds & shortcodes** – paste a Stream URL on its own line, or use `[vbfc <uid>]` / `[cloudflare_stream <url>]`. Core Video blocks and `[video]` shortcodes pointing at Stream videos use the same player.
* **Webhooks with a fallback** – processing updates arrive through a verified Cloudflare webhook, with polling as a fallback for sites Cloudflare cannot reach.
* **WP-CLI** – `wp vbfc status|list|import|import-all|sync|promote|delete`.
* **Delete sync** – deleting a video attachment also deletes it from Cloudflare (can be turned off).

= Privacy and external services =

This plugin connects to Cloudflare to store, encode and deliver your videos. It sends:

* video files you upload, and their file names, titles and descriptions, to the Cloudflare Stream API (`api.cloudflare.com`) and upload endpoints (`upload.cloudflarestream.com`, `upload.videodelivery.net`);
* API requests (listing, updating and deleting videos, captions, analytics) authenticated with the API token you provide.

Visitors' browsers load the player media (HLS manifests, video segments, thumbnails, captions) from your Cloudflare Stream customer domain (`customer-<code>.cloudflarestream.com`). Cloudflare's [Terms of Service](https://www.cloudflare.com/terms/) and [Privacy Policy](https://www.cloudflare.com/privacypolicy/) apply.

= Source code and build =

The JavaScript and CSS in the `build/` folder are compiled and minified. The human-readable source (`src/`), the build configuration (`package.json`, `webpack.config.js`) and the tests are public at [github.com/RyanMorash/video-block-for-cloudflare](https://github.com/RyanMorash/video-block-for-cloudflare).

To rebuild the assets from source you need Node.js 22 and npm. In the plugin's source folder, run:

`npm ci`
`npm run build`

The build uses [@wordpress/scripts](https://www.npmjs.com/package/@wordpress/scripts) (webpack) and writes the compiled files to `build/`. The PHP code in `includes/` is shipped uncompiled.

== Installation ==

1. Install and activate the plugin.
2. In Cloudflare, open **My Profile › API Tokens › Create Token › Create Custom Token** and grant:
   * **Account › Stream › Edit** (required), and
   * **Account › Account Analytics › Read** (optional, for the Stats screen).
   Limit the token to the account that holds your videos.
3. Go to **Media › Cloudflare Stream › Settings** (or **Settings › Cloudflare Stream**), enter your **Account ID** (shown on the Stream overview page in the Cloudflare dashboard) and the **API token**, then click **Save & verify**. Your customer subdomain is detected automatically.
4. Optional but recommended:
   * **Create a signing key** to enable private videos.
   * **Register the webhook** so processing updates arrive instantly. Cloudflare allows one Stream webhook per account; registering it here replaces any existing one. Sites that Cloudflare cannot reach (for example local development) automatically fall back to polling.
5. Add a **Cloudflare Stream Video** block to a post and upload your first video.

You can also keep the credentials out of the database by defining them in `wp-config.php`:

`define( 'VBFC_ACCOUNT_ID', 'your-account-id' );`
`define( 'VBFC_API_TOKEN', 'your-api-token' );`

== Frequently Asked Questions ==

= Do I need a Cloudflare account? =

Yes. Cloudflare Stream is a paid Cloudflare product billed by minutes stored and minutes delivered. Your site does not need to use Cloudflare's CDN or DNS.

= How do private videos work? =

Private videos are stored with Cloudflare's "require signed URLs" option. When a visitor presses play, the player asks your site for a short-lived token; WordPress only signs one if the visitor may read a published, non-password-protected post that embeds the video (editors and authors can always preview their videos). Tokens are signed locally with your Stream signing key, never printed into page HTML, and expire after the lifetime set in the settings (one hour by default). "Site default" follows the plugin's private-by-default setting and becomes private automatically if your site discourages search engines with the "private site" option.

= My site uses a Content Security Policy. What do I need to allow? =

Add the Cloudflare Stream hosts to your policy, for example:

`media-src 'self' blob: https://*.cloudflarestream.com;`
`connect-src 'self' https://*.cloudflarestream.com https://upload.cloudflarestream.com https://upload.videodelivery.net;`
`img-src 'self' data: https://*.cloudflarestream.com;`

`blob:` is required for adaptive (HLS) playback; the upload hosts are only needed on admin and editor screens.

= Can I restrict where my videos are embedded? =

Yes. Enable **Restrict embedding to allowed origins** in the settings. New uploads are limited to your site's domain plus any extra hostnames you list; per-video origins can be edited in the library.

= Large uploads fail or stop part way. =

Uploads are resumable: if the connection drops the uploader retries automatically, and you can pause and resume while the page stays open. Cloudflare limits a single video to 30 GB and six hours. Make sure your server allows the small REST requests the uploader makes (the video itself goes straight to Cloudflare).

= Videos stay "processing". =

Encoding usually takes a few seconds to a few minutes. If your site cannot receive Cloudflare's webhook, the plugin polls Cloudflare every minute while videos are processing and whenever the editor or library is open. You can also run `wp vbfc sync --all`.

= Can I move my existing videos? =

Yes. Use **Upload to Cloudflare Stream** on a video in the Media Library (or the bulk action on the dashboard's *Local videos* tab), enable *Automatically upload new videos*, or click **Move to Cloudflare Stream** on a core Video block. Videos you already have in Cloudflare can be imported from the dashboard or with `wp vbfc import-all`.

= Does it replace VideoPress? =

It is modelled on the VideoPress block and dashboard so the workflow feels familiar, but it uses your own Cloudflare Stream account. It does not import VideoPress videos automatically; download them and upload them again, or import them into Cloudflare Stream from a URL.

= What happens when I delete a video or uninstall the plugin? =

Deleting a Stream video attachment also deletes the video in Cloudflare (turn off *Delete from Cloudflare when an attachment is deleted* to keep it). Uninstalling the plugin removes its settings, secrets and caches but leaves your attachments and your Cloudflare videos untouched.

== Screenshots ==

1. The Cloudflare Stream Video block with upload progress.
2. Block settings: playback, poster and preview, privacy and rating.
3. The video library dashboard.
4. Video details: captions, chapters, trimming and privacy.
5. A playlist on the front end.
6. Settings: connection, signing key and webhook.

== Changelog ==

= 1.0.0 =
* Initial release: Cloudflare Stream Video, Playlist and Latest Videos blocks; resumable uploads; private videos with signed URLs; captions, chapters, posters, preview on hover, trimming and downloads; library dashboard, playlists and stats; embeds, shortcodes and core Video integration; webhooks with polling fallback; WP-CLI commands.

== Upgrade Notice ==

= 1.0.0 =
First release.
