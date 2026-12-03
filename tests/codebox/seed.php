<?php
/**
 * Seed a wp-codebox runtime for the smoke / editor / frontend recipes.
 *
 * Run with `wordpress.run-php code-file=./tests/codebox/seed.php` (path is
 * resolved against the CLI's cwd = plugin root; tests/codebox/run.mjs takes
 * care of that). Idempotent: running it twice updates the same objects.
 *
 * Creates:
 *   - plugin settings (account id, customer code, ok connection), API token,
 *     a freshly generated RSA signing key and the webhook secret;
 *   - Stream attachments: public ready (CF_Mock::UID_READY), private ready
 *     (CF_Mock::UID_PRIVATE), processing (CF_Mock::UID_PROCESSING);
 *   - published posts at fixed slugs:
 *       vbfc-smoke-block      vbfc/video block (public)
 *       vbfc-smoke-private    vbfc/video block (private video)
 *       vbfc-smoke-shortcode  [vbfc] + [cloudflare_stream] shortcodes
 *       vbfc-smoke-embed      bare Stream URL (oEmbed-style handler)
 *       vbfc-smoke-playlist   vbfc/playlist + vbfc/latest-videos
 *   - a playlist in the index.
 *
 * Prints a JSON summary; exits 1 on failure.
 *
 * @package VideoBlockForCloudflare\Tests
 */

// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions, WordPress.WP.AlternativeFunctions

defined( 'ABSPATH' ) || exit( 1 );

$vbfc_seed_errors = array();
$vbfc_plugin_dir  = WP_CONTENT_DIR . '/plugins/video-block-for-cloudflare';

if ( ! class_exists( 'CF_Mock' ) ) {
	$vbfc_seed_errors[] = 'CF_Mock not loaded: is tests/codebox/cf-api-mock mounted as an mu-plugin?';
}
if ( ! function_exists( 'is_plugin_active' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
if ( ! is_plugin_active( 'video-block-for-cloudflare/video-block-for-cloudflare.php' ) ) {
	$activated = activate_plugin( 'video-block-for-cloudflare/video-block-for-cloudflare.php' );
	if ( is_wp_error( $activated ) ) {
		$vbfc_seed_errors[] = 'Activation failed: ' . $activated->get_error_message();
	}
}
if ( ! class_exists( 'VideoBlockForCloudflare\Plugin' ) ) {
	$vbfc_seed_errors[] = 'VideoBlockForCloudflare\Plugin is not loaded.';
}
if ( $vbfc_seed_errors ) {
	echo wp_json_encode(
		array(
			'ok'     => false,
			'errors' => $vbfc_seed_errors,
		),
		JSON_PRETTY_PRINT
	) . "\n";
	exit( 1 );
}

wp_set_current_user( 1 );
CF_Mock::reset();

/* ---------- settings & secrets ---------- */

$vbfc_settings = array(
	'account_id'    => CF_Mock::ACCOUNT_ID,
	'customer_code' => CF_Mock::CUSTOMER_CODE,
	'connection'    => array(
		'ok'         => true,
		'checked_at' => time(),
		'error'      => '',
	),
);
if ( is_callable( array( 'VideoBlockForCloudflare\Options', 'update' ) ) ) {
	VideoBlockForCloudflare\Options::update( $vbfc_settings );
}
// Write the raw option too, so `connection` is set even if update() treats it as read-only.
update_option( 'vbfc_settings', array_merge( (array) get_option( 'vbfc_settings', array() ), $vbfc_settings ) );

if ( is_callable( array( 'VideoBlockForCloudflare\Options', 'set_api_token' ) ) ) {
	VideoBlockForCloudflare\Options::set_api_token( CF_Mock::API_TOKEN );
} else {
	update_option( 'vbfc_api_token', CF_Mock::API_TOKEN, false );
}

// Signing key: generate a throwaway RSA key in the sandbox (falls back to the fixture key).
$vbfc_key_id  = CF_Mock::SIGNING_KEY_ID;
$vbfc_key_pem = '';
if ( function_exists( 'openssl_pkey_new' ) ) {
	$vbfc_key = openssl_pkey_new(
		array(
			'private_key_bits' => 2048,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		)
	);
	if ( $vbfc_key && openssl_pkey_export( $vbfc_key, $vbfc_private ) ) {
		$vbfc_key_pem = base64_encode( $vbfc_private );
		// Cloudflare returns base64(PEM).
		$vbfc_public = openssl_pkey_get_details( $vbfc_key )['key'];
		update_option( 'vbfc_codebox_public_key', $vbfc_public, false );
	}
}
if ( '' === $vbfc_key_pem ) {
	$vbfc_fixture = CF_Mock::fixture( 'signing-key' );
	$vbfc_key_pem = $vbfc_fixture['result']['pem'];
	$vbfc_details = openssl_pkey_get_details( openssl_pkey_get_private( base64_decode( $vbfc_key_pem ) ) );
	update_option( 'vbfc_codebox_public_key', $vbfc_details['key'], false );
}
if ( is_callable( array( 'VideoBlockForCloudflare\Options', 'set_signing_key' ) ) ) {
	VideoBlockForCloudflare\Options::set_signing_key( $vbfc_key_id, $vbfc_key_pem );
}
if ( is_callable( array( 'VideoBlockForCloudflare\Options', 'set_webhook_secret' ) ) ) {
	VideoBlockForCloudflare\Options::set_webhook_secret( CF_Mock::WEBHOOK_SECRET );
}

/* ---------- attachments ---------- */

/**
 * Find or create a Stream attachment.
 *
 * @param string $uid     Uid.
 * @param string $state   CF_Mock video state.
 * @param int    $privacy Privacy.
 * @param string $title   Title.
 * @return int
 */
function vbfc_seed_attachment( $uid, $state, $privacy, $title ) {
	$attachment = 'VideoBlockForCloudflare\Attachment';
	$id         = is_callable( array( $attachment, 'find_by_uid' ) ) ? (int) $attachment::find_by_uid( $uid ) : 0;
	$video      = CF_Mock::video( $uid, $state );
	if ( 'private' === $state ) {
		$video['requireSignedURLs'] = true;
	}
	CF_Mock::set_video( $uid, $state );
	if ( ! $id && is_callable( array( $attachment, 'create_for_uid' ) ) ) {
		$id = (int) $attachment::create_for_uid(
			$uid,
			$video,
			array(
				'title'       => $title,
				'description' => "00:00 Intro\n00:30 The climb\n01:30 Summit",
				'privacy'     => $privacy,
				'author'      => 1,
			)
		);
	}
	if ( $id ) {
		update_post_meta( $id, '_vbfc_privacy', $privacy );
		if ( is_callable( array( $attachment, 'apply_remote' ) ) ) {
			$attachment::apply_remote( $id, $video );
		}
		update_post_meta(
			$id,
			'_vbfc_captions',
			array(
				array(
					'language'  => 'en',
					'label'     => 'English',
					'generated' => false,
					'status'    => 'ready',
				),
			)
		);
		if ( is_callable( array( 'VideoBlockForCloudflare\Chapters', 'update_for_attachment' ) ) ) {
			VideoBlockForCloudflare\Chapters::update_for_attachment( $id );
		}
	}//end if
	return $id;
}

$vbfc_public_id     = vbfc_seed_attachment( CF_Mock::UID_READY, 'ready', 0, 'Mountain sunrise timelapse' );
$vbfc_private_id    = vbfc_seed_attachment( CF_Mock::UID_PRIVATE, 'private', 1, 'Private board update' );
$vbfc_processing_id = vbfc_seed_attachment( CF_Mock::UID_PROCESSING, 'processing', 2, 'Product demo' );
foreach ( array(
	'public'     => $vbfc_public_id,
	'private'    => $vbfc_private_id,
	'processing' => $vbfc_processing_id,
) as $vbfc_label => $vbfc_id ) {
	if ( ! $vbfc_id ) {
		$vbfc_seed_errors[] = "Could not create the $vbfc_label Stream attachment.";
	}
}

/* ---------- playlist ---------- */

$vbfc_playlist_id = '';
if ( is_callable( array( 'VideoBlockForCloudflare\Playlists', 'save' ) ) ) {
	$vbfc_existing    = get_option( 'vbfc_codebox_playlist_id', '' );
	$vbfc_playlist    = VideoBlockForCloudflare\Playlists::save(
		array_filter(
			array(
				'id'          => $vbfc_existing,
				'title'       => 'Smoke playlist',
				'description' => 'Seeded by tests/codebox/seed.php',
				'entries'     => array(
					array( 'uid' => CF_Mock::UID_READY ),
					array(
						'uid'   => CF_Mock::UID_PRIVATE,
						'title' => 'Private board update',
					),
				),
			)
		)
	);
	$vbfc_playlist_id = isset( $vbfc_playlist['id'] ) ? $vbfc_playlist['id'] : '';
	update_option( 'vbfc_codebox_playlist_id', $vbfc_playlist_id, false );
}//end if

/* ---------- posts ---------- */

$vbfc_watch = 'https://customer-' . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com/' . CF_Mock::UID_READY . '/watch';
$vbfc_posts = array(
	'vbfc-smoke-block'     => array(
		'title'   => 'VBFC smoke: block',
		'content' => '<!-- wp:paragraph --><p>Public Cloudflare Stream video:</p><!-- /wp:paragraph -->'
			. "\n\n" . '<!-- wp:vbfc/video ' . wp_json_encode(
				array(
					'uid'          => CF_Mock::UID_READY,
					'id'           => $vbfc_public_id,
					'title'        => 'Mountain sunrise timelapse',
					'caption'      => 'Sunrise over the ridge',
					'seekbarColor' => '#ff5a00',
					'align'        => 'wide',
				)
			) . ' /-->',
	),
	'vbfc-smoke-private'   => array(
		'title'   => 'VBFC smoke: private',
		'content' => '<!-- wp:vbfc/video ' . wp_json_encode(
			array(
				'uid' => CF_Mock::UID_PRIVATE,
				'id'  => $vbfc_private_id,
			)
		) . ' /-->',
	),
	'vbfc-smoke-shortcode' => array(
		'title'   => 'VBFC smoke: shortcodes',
		'content' => '[vbfc ' . CF_Mock::UID_READY . ' w="640" at="5" loop="yes"]' . "\n\n" . '[cloudflare_stream ' . $vbfc_watch . ']',
	),
	'vbfc-smoke-embed'     => array(
		'title'   => 'VBFC smoke: embed',
		'content' => "<p>Bare URL embed:</p>\n\n" . $vbfc_watch . "\n",
	),
	'vbfc-smoke-playlist'  => array(
		'title'   => 'VBFC smoke: playlists',
		'content' => '<!-- wp:vbfc/playlist ' . wp_json_encode(
			array(
				'source'     => 'index',
				'playlistId' => $vbfc_playlist_id,
				'title'      => 'Smoke playlist',
			)
		) . ' /-->' . "\n\n" . '<!-- wp:vbfc/latest-videos {"count":3} /-->',
	),
);

$vbfc_post_ids = array();
foreach ( $vbfc_posts as $vbfc_slug => $vbfc_post ) {
	$vbfc_existing = get_page_by_path( $vbfc_slug, OBJECT, 'post' );
	$vbfc_args     = array(
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_name'    => $vbfc_slug,
		'post_title'   => $vbfc_post['title'],
		'post_content' => $vbfc_post['content'],
		'post_author'  => 1,
	);
	if ( $vbfc_existing ) {
		$vbfc_args['ID'] = $vbfc_existing->ID;
	}
	$vbfc_result = wp_insert_post( wp_slash( $vbfc_args ), true );
	if ( is_wp_error( $vbfc_result ) ) {
		$vbfc_seed_errors[] = "Could not create post $vbfc_slug: " . $vbfc_result->get_error_message();
		continue;
	}
	$vbfc_post_ids[ $vbfc_slug ] = (int) $vbfc_result;
}
update_option( 'vbfc_codebox_posts', $vbfc_post_ids, false );

// Unmocked external HTTP must be blocked (WP_HTTP_BLOCK_EXTERNAL).
$vbfc_external = wp_remote_get( 'https://example.com/' );
if ( ! is_wp_error( $vbfc_external ) ) {
	$vbfc_seed_errors[] = 'External HTTP is not blocked: define WP_HTTP_BLOCK_EXTERNAL in the recipe.';
}

// Seeding must not have reached Cloudflare without the mock.
foreach ( CF_Mock::all_requests() as $vbfc_call ) {
	if ( 'blocked' === $vbfc_call['matched'] ) {
		$vbfc_seed_errors[] = 'Blocked request during seeding: ' . $vbfc_call['url'];
	}
}

echo wp_json_encode(
	array(
		'ok'          => empty( $vbfc_seed_errors ),
		'errors'      => $vbfc_seed_errors,
		'attachments' => array(
			'public'     => $vbfc_public_id,
			'private'    => $vbfc_private_id,
			'processing' => $vbfc_processing_id,
		),
		'playlist'    => $vbfc_playlist_id,
		'posts'       => array_map( 'get_permalink', $vbfc_post_ids ),
		'cf_calls'    => count( CF_Mock::all_requests() ),
	),
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
) . "\n";

exit( empty( $vbfc_seed_errors ) ? 0 : 1 );
