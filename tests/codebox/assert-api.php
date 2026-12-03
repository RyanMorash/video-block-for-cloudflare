<?php
/**
 * Smoke assertions for REST routes, the Cloudflare client and access control,
 * executed inside the wp-codebox runtime after tests/codebox/seed.php.
 *
 * Prints a JSON report (VBFC_Codebox::finish) and exits 1 on any failure.
 *
 * @package VideoBlockForCloudflare\Tests
 */

// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions

defined( 'ABSPATH' ) || exit( 1 );

if ( ! class_exists( 'VBFC_Codebox' ) ) {
	echo "VBFC_Codebox helpers missing: mount tests/codebox/cf-api-mock as an mu-plugin.\n";
	exit( 1 );
}

$c = 'VBFC_Codebox';

/**
 * Dispatch a REST request in-process.
 *
 * @param string     $method  Method.
 * @param string     $route   Route.
 * @param array|null $body    JSON body / query.
 * @param array      $headers Headers.
 * @return WP_REST_Response
 */
function vbfc_smoke_rest( $method, $route, $body = null, array $headers = array() ) {
	$request = new WP_REST_Request( $method, $route );
	foreach ( $headers as $k => $v ) {
		$request->set_header( $k, $v );
	}
	if ( null !== $body ) {
		if ( 'GET' === $method ) {
			$request->set_query_params( $body );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $body ) );
		}
	}
	return rest_do_request( $request );
}

$posts       = (array) get_option( 'vbfc_codebox_posts', array() );
$private_pid = isset( $posts['vbfc-smoke-private'] ) ? (int) $posts['vbfc-smoke-private'] : 0;
$c::check( 'seed ran', ! empty( $posts ), $posts );

/* ----- routes ----- */
$routes = rest_get_server()->get_routes( 'vbfc/v1' );
foreach ( array( '/vbfc/v1/settings', '/vbfc/v1/videos', '/vbfc/v1/videos/import', '/vbfc/v1/uploads/direct', '/vbfc/v1/uploads/tus', '/vbfc/v1/webhook', '/vbfc/v1/token', '/vbfc/v1/playlists', '/vbfc/v1/stats' ) as $route ) {
	$c::check( "route $route registered", isset( $routes[ $route ] ), array_keys( $routes ) );
}

/* ----- settings: permissions + no secrets ----- */
wp_set_current_user( 0 );
$c::check( 'settings: anonymous gets 401', 401 === vbfc_smoke_rest( 'GET', '/vbfc/v1/settings' )->get_status() );

wp_set_current_user( 1 );
$settings = vbfc_smoke_rest( 'GET', '/vbfc/v1/settings' );
$json     = wp_json_encode( $settings->get_data() );
$c::check( 'settings: admin gets 200', 200 === $settings->get_status(), $settings->get_data() );
$c::check( 'settings: token never returned', false === strpos( $json, CF_Mock::API_TOKEN ) );
$c::check( 'settings: webhook secret never returned', false === strpos( $json, CF_Mock::WEBHOOK_SECRET ) );
$c::check( 'settings: is_configured', ! empty( $settings->get_data()['is_configured'] ), $settings->get_data() );
$c::check( 'settings: api_token_set', ! empty( $settings->get_data()['api_token_set'] ) );

/* ----- verify connection hits the mock with a bearer token ----- */
VBFC_Codebox::reset();
$verify = vbfc_smoke_rest( 'POST', '/vbfc/v1/settings/verify' );
$c::check( 'verify: ok', 200 === $verify->get_status() && ! empty( $verify->get_data()['ok'] ), $verify->get_data() );
$list_calls = VBFC_Codebox::calls( 'GET', '#^/stream$#' );
$c::check( 'verify: GET /stream called', count( $list_calls ) > 0, VBFC_Codebox::calls() );
if ( $list_calls ) {
	$call = end( $list_calls );
	$c::check( 'verify: bearer token sent', 'Bearer ' . CF_Mock::API_TOKEN === ( isset( $call['headers']['authorization'] ) ? $call['headers']['authorization'] : '' ), $call['headers'] );
	$c::check( 'verify: account scoped', CF_Mock::ACCOUNT_ID === $call['account'], $call['url'] );
}

/* ----- media library + import ----- */
$remote = vbfc_smoke_rest( 'GET', '/vbfc/v1/videos', array( 'limit' => 10 ) );
$c::check( 'videos: remote listing 200', 200 === $remote->get_status(), $remote->get_data() );

$import = vbfc_smoke_rest( 'POST', '/vbfc/v1/videos/import', array( 'uid' => CF_Mock::UID_READY ) );
$c::check( 'import: 200', 200 === $import->get_status(), $import->get_data() );
$c::check( 'import: returns canonical video', isset( $import->get_data()['uid'] ) && CF_Mock::UID_READY === $import->get_data()['uid'], $import->get_data() );

$media = vbfc_smoke_rest(
	'GET',
	'/wp/v2/media',
	array(
		'vbfc_only' => 1,
		'per_page'  => 50,
	)
);
$uids  = array();
foreach ( (array) $media->get_data() as $item ) {
	if ( isset( $item['vbfc']['uid'] ) ) {
		$uids[] = $item['vbfc']['uid'];
	}
}
$c::check( 'media: vbfc REST field + vbfc_only filter', in_array( CF_Mock::UID_READY, $uids, true ) && in_array( CF_Mock::UID_PRIVATE, $uids, true ), $uids );

/* ----- uploads ----- */
$direct = vbfc_smoke_rest(
	'POST',
	'/vbfc/v1/uploads/direct',
	array(
		'name' => 'smoke.mp4',
		'size' => 1024,
	)
);
$c::check( 'uploads/direct: 200 with upload_url', 200 === $direct->get_status() && ! empty( $direct->get_data()['upload_url'] ), $direct->get_data() );

$meta        = 'filename ' . base64_encode( 'smoke-big.mp4' ) . ',filetype ' . base64_encode( 'video/mp4' );
$tus         = vbfc_smoke_rest(
	'POST',
	'/vbfc/v1/uploads/tus',
	null,
	array(
		'Tus-Resumable'   => '1.0.0',
		'Upload-Length'   => '734003200',
		'Upload-Metadata' => $meta,
	)
);
$tus_headers = array_change_key_case( $tus->get_headers(), CASE_LOWER );
$c::check( 'uploads/tus: 201', 201 === $tus->get_status(), array( $tus->get_status(), $tus->get_data() ) );
$c::check( 'uploads/tus: Location is the Cloudflare upload URL', isset( $tus_headers['location'] ) && 0 === strpos( $tus_headers['location'], 'https://upload.cloudflarestream.com/' ), $tus_headers );
$c::check( 'uploads/tus: Stream-Media-Id', isset( $tus_headers['stream-media-id'] ) && CF_Mock::UID_TUS === $tus_headers['stream-media-id'], $tus_headers );

wp_set_current_user( 0 );
$c::check(
	'uploads/tus: anonymous rejected',
	in_array(
		vbfc_smoke_rest(
			'POST',
			'/vbfc/v1/uploads/direct',
			array(
				'name' => 'x.mp4',
				'size' => 1,
			)
		)->get_status(),
		array( 401, 403 ),
		true
	)
);

/* ----- token endpoint (anonymous visitor) ----- */
$public_key = get_option( 'vbfc_codebox_public_key' );
$token      = vbfc_smoke_rest(
	'POST',
	'/vbfc/v1/token',
	array(
		'uid'     => CF_Mock::UID_PRIVATE,
		'post_id' => $private_pid,
	)
);
$c::check( 'token: anonymous visitor of embedding post gets a token', 200 === $token->get_status(), $token->get_data() );
if ( 200 === $token->get_status() ) {
	$parts = explode( '.', (string) $token->get_data()['token'] );
	$valid = 3 === count( $parts ) && $public_key && 1 === openssl_verify( $parts[0] . '.' . $parts[1], base64_decode( strtr( $parts[2], '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $parts[2] ) % 4 ) % 4 ) ), $public_key, OPENSSL_ALGO_SHA256 );
	$c::check( 'token: RS256 signature verifies with the seeded key', $valid );
	$c::check( 'token: hls uses token', false !== strpos( (string) $token->get_data()['hls'], $parts[0] ) );
}
$denied = vbfc_smoke_rest( 'POST', '/vbfc/v1/token', array( 'uid' => CF_Mock::UID_PRIVATE ) );
$c::check( 'token: denied without an embedding post', 403 === $denied->get_status(), $denied->get_data() );

/* ----- webhook ----- */
$video       = CF_Mock::video( CF_Mock::UID_PROCESSING, 'ready' );
$body        = wp_json_encode( $video );
$webhook_req = new WP_REST_Request( 'POST', '/vbfc/v1/webhook' );
$webhook_req->set_header( 'content-type', 'application/json' );
$webhook_req->set_header( 'Webhook-Signature', CF_Mock::webhook_signature( $body ) );
$webhook_req->set_body( $body );
$webhook = rest_do_request( $webhook_req );
$c::check( 'webhook: valid signature accepted', 200 === $webhook->get_status(), $webhook->get_data() );
$processing_id = is_callable( array( 'VideoBlockForCloudflare\Attachment', 'find_by_uid' ) ) ? VideoBlockForCloudflare\Attachment::find_by_uid( CF_Mock::UID_PROCESSING ) : 0;
$c::check( 'webhook: attachment marked ready', $processing_id && 'ready' === get_post_meta( $processing_id, '_vbfc_status', true ), get_post_meta( $processing_id ) );

$bad_req = new WP_REST_Request( 'POST', '/vbfc/v1/webhook' );
$bad_req->set_header( 'content-type', 'application/json' );
$bad_req->set_header( 'Webhook-Signature', CF_Mock::webhook_signature( $body, 'wrong-secret' ) );
$bad_req->set_body( $body );
$c::check( 'webhook: bad signature rejected with 401', 401 === rest_do_request( $bad_req )->get_status() );

/* ----- isolation ----- */
$external = wp_remote_get( 'https://example.com/' );
$c::check( 'http: unmocked external request blocked', is_wp_error( $external ) );
$blocked = array_filter(
	CF_Mock::all_requests(),
	static function ( $r ) {
		return 'blocked' === $r['matched'];
	}
);
$c::check( 'http: no Cloudflare call escaped the mock', empty( $blocked ), array_values( $blocked ) );

VBFC_Codebox::finish( 'api' );
