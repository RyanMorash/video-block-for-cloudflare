<?php
/**
 * Cloudflare API mock shared by the PHPUnit suite and the wp-codebox runtime
 * (tests/codebox/cf-api-mock/cf-api-mock.php).
 *
 * Hooks `pre_http_request` and answers every request the plugin makes to the
 * Cloudflare API (api.cloudflare.com/client/v4/...) and to the Stream upload
 * hosts with realistic envelopes from tests/fixtures/cloudflare/*.json.
 *
 * Usage (PHPUnit):
 *
 *     CF_Mock::install();                       // done by the bootstrap
 *     CF_Mock::respond( 'POST', '#^/stream/copy$#', 500, CF_Mock::error_envelope( 10002, 'boom' ) );
 *     ... exercise code ...
 *     $req = CF_Mock::last_request( 'POST', '#^/stream/copy$#' );
 *     $this->assertSame( 'https://example.org/video.mp4', $req['json']['url'] );
 *
 * Matching paths: account scoped endpoints are matched *relative to*
 * `/accounts/{account_id}` (e.g. `/stream/<uid>/captions`); account-less API
 * endpoints keep their API path (`/user/tokens/verify`, `/graphql`); requests to
 * other Cloudflare hosts (tus PATCH/HEAD to upload.cloudflarestream.com, VTT
 * downloads) are matched on their URL path.
 *
 * Persistence mode (codebox): requests are also appended to the option
 * `vbfc_mock_calls`, overrides are read from `vbfc_mock_overrides` and per-video
 * state from `vbfc_mock_videos`, so separate run-php steps can arrange and
 * assert scenarios.
 *
 * @package VideoBlockForCloudflare\Tests
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'CF_Mock', false ) ) {
	return;
}

/**
 * Cloudflare API mock.
 */
class CF_Mock {

	const ACCOUNT_ID     = '023e105f4ecef8ad9ca31a8372d0c353';
	const CUSTOMER_CODE  = 'f33zs165nr7gyfy4';
	const API_TOKEN      = 'test-api-token-0123456789abcdef';
	const INVALID_TOKEN  = 'invalid-token';
	const UID_READY      = 'ea95132c15732412d22c1476fa83f27a';
	const UID_PROCESSING = '6b9e68b07dfee8cc2d116e4c51d6a957';
	const UID_PRIVATE    = '0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e';
	const UID_ERROR      = '1f2e3d4c5b6a79880f1e2d3c4b5a6978';
	const UID_CLIP       = '3f7c2a9b8e1d4c6f0a5b7e9d1c3f5a7b';
	const UID_DIRECT     = '9a8b7c6d5e4f3a2b1c0d9e8f7a6b5c4d';
	const UID_TUS        = 'd0c1e2f3a4b5c6d7e8f9a0b1c2d3e4f5';
	const UID_BASIC      = 'b1a2c3d4e5f60718293a4b5c6d7e8f90';
	const WEBHOOK_SECRET = '85011ed3a913c6ad5f9cf6c5573cc0a7';
	const SIGNING_KEY_ID = '8f926b2f01d383422afc9620fc0b5b8e';
	const API_HOST       = 'api.cloudflare.com';
	const API_PREFIX     = '/client/v4';

	/**
	 * Recorded requests, oldest first.
	 *
	 * Each entry: method, url, host, path (see class doc), full_path, query
	 * (array), headers (lower-cased keys), body (string|array), json
	 * (decoded body or null), account (account id or ''), matched (route id).
	 *
	 * @var array[]
	 */
	public static $requests = array();

	/**
	 * Per-test overrides (LIFO).
	 *
	 * @var array[]
	 */
	public static $overrides = array();

	/**
	 * Per-uid video state: [ uid => [ 'state' => ready|processing|error|missing|clip, 'fields' => array ] ].
	 *
	 * @var array
	 */
	public static $videos = array();

	/**
	 * Uploaded byte offsets for tus PATCH requests, keyed by URL path.
	 *
	 * @var int[]
	 */
	public static $tus_offsets = array();

	/**
	 * notificationUrl stored by PUT /stream/webhook (null = fixture value, '' = deleted).
	 *
	 * @var string|null
	 */
	public static $webhook_url = null;

	/**
	 * When true, requests to hosts the mock does not own fail with
	 * `http_request_not_executed` instead of reaching the network.
	 *
	 * @var bool
	 */
	public static $block_unmatched = true;

	/**
	 * When true, Cloudflare API requests without `Authorization: Bearer` fail
	 * with the error-auth.json envelope (HTTP 403).
	 *
	 * @var bool
	 */
	public static $require_auth = true;

	/**
	 * Persistence (codebox) mode.
	 *
	 * @var bool
	 */
	public static $persist = false;

	/**
	 * Whether the filter is registered.
	 *
	 * @var bool
	 */
	private static $installed = false;

	/**
	 * Fixture cache.
	 *
	 * @var array
	 */
	private static $fixture_cache = array();

	/**
	 * Register the pre_http_request filter (idempotent).
	 *
	 * @param bool $persist Persist calls/overrides/video state in options (codebox).
	 */
	public static function install( $persist = false ) {
		self::$persist = (bool) $persist;
		if ( self::$installed ) {
			return;
		}
		add_filter( 'pre_http_request', array( __CLASS__, 'filter' ), 1, 3 );
		self::$installed = true;
	}

	/**
	 * Remove the filter.
	 */
	public static function uninstall() {
		remove_filter( 'pre_http_request', array( __CLASS__, 'filter' ), 1 );
		self::$installed = false;
	}

	/**
	 * Whether the filter is currently registered.
	 *
	 * @return bool
	 */
	public static function is_installed() {
		return self::$installed && false !== has_filter( 'pre_http_request', array( __CLASS__, 'filter' ) );
	}

	/**
	 * Forget recorded requests, overrides and video state.
	 */
	public static function reset() {
		self::$requests      = array();
		self::$overrides     = array();
		self::$videos        = array();
		self::$tus_offsets   = array();
		self::$webhook_url   = null;
		self::$require_auth  = true;
		self::$fixture_cache = array();
		if ( self::$persist ) {
			delete_option( 'vbfc_mock_calls' );
			delete_option( 'vbfc_mock_overrides' );
			delete_option( 'vbfc_mock_videos' );
			delete_option( 'vbfc_mock_webhook_url' );
		}
	}

	/**
	 * Absolute path of the fixtures directory.
	 *
	 * @return string
	 */
	public static function fixtures_dir() {
		return dirname( __DIR__, 2 ) . '/fixtures/cloudflare';
	}

	/**
	 * Raw fixture contents.
	 *
	 * @param string $name File name, with or without .json.
	 * @return string
	 */
	public static function fixture_raw( $name ) {
		if ( false === strpos( $name, '.' ) ) {
			$name .= '.json';
		}
		if ( ! isset( self::$fixture_cache[ $name ] ) ) {
			$file = self::fixtures_dir() . '/' . basename( $name );
			if ( ! is_readable( $file ) ) {
				throw new RuntimeException( 'Missing Cloudflare fixture: ' . $file );
			}
			self::$fixture_cache[ $name ] = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		return self::$fixture_cache[ $name ];
	}

	/**
	 * Decoded fixture.
	 *
	 * @param string $name    Fixture name.
	 * @param array  $replace Optional search => replace pairs applied to the raw JSON.
	 * @return array
	 */
	public static function fixture( $name, array $replace = array() ) {
		$raw = self::fixture_raw( $name );
		// Fixture videos were uploaded from this site: point `meta.wp_site` at
		// the real home URL (it is not example.org under every harness).
		$raw = str_replace( '"wp_site": "http://example.org"', '"wp_site": ' . wp_json_encode( untrailingslashit( home_url() ), JSON_UNESCAPED_SLASHES ), $raw );
		if ( $replace ) {
			$raw = strtr( $raw, $replace );
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * A Cloudflare video object (the `result` member) for any uid.
	 *
	 * @param string $uid   Stream uid.
	 * @param string $state ready|processing|error|clip.
	 * @return array
	 */
	public static function video( $uid = self::UID_READY, $state = 'ready' ) {
		switch ( $state ) {
			case 'processing':
				$fixture = self::fixture( 'video-processing', array( self::UID_PROCESSING => $uid ) );
				$video   = $fixture['result'];
				break;
			case 'clip':
				$fixture = self::fixture( 'clip', array( self::UID_CLIP => $uid ) );
				$video   = $fixture['result'];
				break;
			case 'error':
				$list  = self::fixture( 'videos-list', array( self::UID_ERROR => $uid ) );
				$video = $list['result'][3];
				break;
			case 'private':
				$fixture                    = self::fixture( 'video-ready', array( self::UID_READY => $uid ) );
				$video                      = $fixture['result'];
				$video['requireSignedURLs'] = true;
				break;
			default:
				$fixture = self::fixture( 'video-ready', array( self::UID_READY => $uid ) );
				$video   = $fixture['result'];
		}//end switch
		return $video;
	}

	/**
	 * Wrap a result in a Cloudflare success envelope.
	 *
	 * @param mixed $result Result.
	 * @param array $extra  Extra top-level members (total, range, result_info...).
	 * @return array
	 */
	public static function envelope( $result, array $extra = array() ) {
		return array_merge(
			array(
				'result'   => $result,
				'success'  => true,
				'errors'   => array(),
				'messages' => array(),
			),
			$extra
		);
	}

	/**
	 * A Cloudflare error envelope.
	 *
	 * @param int    $code    Cloudflare error code.
	 * @param string $message Message.
	 * @return array
	 */
	public static function error_envelope( $code = 10000, $message = 'Authentication error' ) {
		return array(
			'result'   => null,
			'success'  => false,
			'errors'   => array(
				array(
					'code'    => (int) $code,
					'message' => (string) $message,
				),
			),
			'messages' => array(),
		);
	}

	/**
	 * Register a per-test response override. Later overrides win.
	 *
	 * @param string          $method     HTTP method or '*'.
	 * @param string          $path_regex PCRE (with delimiters) matched against the request path (see class doc).
	 * @param int             $status     HTTP status.
	 * @param array|string|callable $body Array (JSON-encoded), raw string, or callable( array $request ): array
	 *                                    returning a full WP HTTP response array or [ status, body, headers ].
	 * @param array           $headers    Response headers.
	 * @param int             $times      Apply at most N times (0 = unlimited).
	 */
	public static function respond( $method, $path_regex, $status = 200, $body = array(), array $headers = array(), $times = 0 ) {
		$override          = array(
			'method'  => strtoupper( (string) $method ),
			'regex'   => (string) $path_regex,
			'status'  => (int) $status,
			'body'    => $body,
			'headers' => $headers,
			'times'   => (int) $times,
			'used'    => 0,
		);
		self::$overrides[] = $override;
		if ( self::$persist && ! is_callable( $body ) ) {
			$stored   = get_option( 'vbfc_mock_overrides', array() );
			$stored   = is_array( $stored ) ? $stored : array();
			$stored[] = $override;
			update_option( 'vbfc_mock_overrides', $stored, false );
		}
	}

	/**
	 * Set the state a uid reports for GET /stream/{uid} (and merge extra fields).
	 *
	 * @param string $uid    Uid.
	 * @param string $state  ready|processing|error|private|clip|missing.
	 * @param array  $fields Fields merged (recursively) into the video object.
	 */
	public static function set_video( $uid, $state = 'ready', array $fields = array() ) {
		self::load_persisted();
		self::$videos[ strtolower( $uid ) ] = array(
			'state'  => $state,
			'fields' => $fields,
		);
		self::save_videos();
	}

	/**
	 * Build a valid `Webhook-Signature` header value.
	 *
	 * @param string   $body   Raw request body.
	 * @param string   $secret Webhook secret.
	 * @param int|null $time   Unix time (default now).
	 * @return string
	 */
	public static function webhook_signature( $body, $secret = self::WEBHOOK_SECRET, $time = null ) {
		$time = null === $time ? time() : (int) $time;
		return 'time=' . $time . ',sig1=' . hash_hmac( 'sha256', $time . '.' . $body, $secret );
	}

	/**
	 * Requests matching a method / path regex.
	 *
	 * @param string|null $method     Method or null for any.
	 * @param string|null $path_regex Regex or null for any.
	 * @return array[]
	 */
	public static function find_requests( $method = null, $path_regex = null ) {
		$out = array();
		foreach ( self::all_requests() as $request ) {
			if ( null !== $method && '*' !== $method && strtoupper( $method ) !== $request['method'] ) {
				continue;
			}
			if ( null !== $path_regex && ! preg_match( $path_regex, $request['path'] ) ) {
				continue;
			}
			$out[] = $request;
		}
		return $out;
	}

	/**
	 * Most recent matching request.
	 *
	 * @param string|null $method     Method.
	 * @param string|null $path_regex Regex.
	 * @return array|null
	 */
	public static function last_request( $method = null, $path_regex = null ) {
		$found = self::find_requests( $method, $path_regex );
		return $found ? end( $found ) : null;
	}

	/**
	 * Number of matching requests.
	 *
	 * @param string|null $method     Method.
	 * @param string|null $path_regex Regex.
	 * @return int
	 */
	public static function count( $method = null, $path_regex = null ) {
		return count( self::find_requests( $method, $path_regex ) );
	}

	/**
	 * All recorded requests (merged with persisted ones in codebox mode).
	 *
	 * @return array[]
	 */
	public static function all_requests() {
		if ( self::$persist ) {
			$stored = get_option( 'vbfc_mock_calls', array() );
			return is_array( $stored ) ? $stored : array();
		}
		return self::$requests;
	}

	/**
	 * The `pre_http_request` callback.
	 *
	 * @param false|array|WP_Error $pre  Short-circuit value.
	 * @param array                $args Request args.
	 * @param string               $url  URL.
	 * @return false|array|WP_Error
	 */
	public static function filter( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre;
		}
		$parts = wp_parse_url( $url );
		$host  = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		if ( ! self::owns_host( $host ) ) {
			if ( self::$block_unmatched && ! self::is_local_host( $host ) ) {
				self::record( self::describe( $url, $args ), 'blocked' );
				return new WP_Error( 'http_request_not_executed', 'CF_Mock blocked an unmocked external request to ' . $host );
			}
			return $pre;
		}

		self::load_persisted();
		$request = self::describe( $url, $args );

		$response = self::match_override( $request );
		$route    = 'override';
		if ( null === $response ) {
			list( $route, $response ) = self::route( $request );
		}
		self::record( $request, $route, $response );
		return $response;
	}

	/**
	 * Whether the mock answers requests for a host.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function owns_host( $host ) {
		return self::API_HOST === $host
			|| 'videodelivery.net' === $host
			|| 'upload.videodelivery.net' === $host
			|| 'cloudflarestream.com' === $host
			|| ( strlen( $host ) > 21 && '.cloudflarestream.com' === substr( $host, -21 ) )
			|| ( strlen( $host ) > 18 && '.videodelivery.net' === substr( $host, -18 ) );
	}

	/**
	 * Whether a host is the site itself / loopback (never blocked).
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	private static function is_local_host( $host ) {
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		return '' === $host || 'localhost' === $host || '127.0.0.1' === $host || $home === $host;
	}

	/**
	 * Normalise a request into the recorded shape.
	 *
	 * @param string $url  URL.
	 * @param array  $args Args.
	 * @return array
	 */
	public static function describe( $url, array $args ) {
		$parts   = wp_parse_url( $url );
		$host    = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$path    = isset( $parts['path'] ) ? $parts['path'] : '/';
		$query   = array();
		$account = '';
		if ( ! empty( $parts['query'] ) ) {
			wp_parse_str( $parts['query'], $query );
		}
		$full_path = $path;
		if ( self::API_HOST === $host ) {
			if ( 0 === strpos( $path, self::API_PREFIX ) ) {
				$path = substr( $path, strlen( self::API_PREFIX ) );
			}
			if ( preg_match( '#^/accounts/([^/]+)(/.*)?$#', $path, $m ) ) {
				$account = $m[1];
				$path    = isset( $m[2] ) && '' !== $m[2] ? $m[2] : '/';
			}
		}
		$headers = array();
		if ( ! empty( $args['headers'] ) && is_array( $args['headers'] ) ) {
			foreach ( $args['headers'] as $name => $value ) {
				$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
			}
		}
		$body = isset( $args['body'] ) ? $args['body'] : '';
		$json = null;
		if ( is_string( $body ) && '' !== $body ) {
			$decoded = json_decode( $body, true );
			$json    = JSON_ERROR_NONE === json_last_error() ? $decoded : null;
		} elseif ( is_array( $body ) ) {
			$json = $body;
		}
		return array(
			'method'    => strtoupper( isset( $args['method'] ) ? (string) $args['method'] : 'GET' ),
			'url'       => $url,
			'host'      => $host,
			'path'      => $path,
			'full_path' => $full_path,
			'query'     => $query,
			'headers'   => $headers,
			'body'      => $body,
			'json'      => $json,
			'account'   => $account,
			'timeout'   => isset( $args['timeout'] ) ? $args['timeout'] : null,
		);
	}

	/**
	 * Record a request.
	 *
	 * @param array      $request  Request.
	 * @param string     $route    Route id.
	 * @param array|null $response Response.
	 */
	private static function record( array $request, $route, $response = null ) {
		$request['matched'] = $route;
		$request['status']  = is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
		self::$requests[]   = $request;
		if ( self::$persist ) {
			$stored = get_option( 'vbfc_mock_calls', array() );
			$stored = is_array( $stored ) ? $stored : array();
			if ( is_string( $request['body'] ) && strlen( $request['body'] ) > 4096 ) {
				$request['body'] = substr( $request['body'], 0, 4096 ) . '…';
			}
			$stored[] = $request;
			if ( count( $stored ) > 200 ) {
				$stored = array_slice( $stored, -200 );
			}
			update_option( 'vbfc_mock_calls', $stored, false );
		}
	}

	/**
	 * Load persisted overrides / video state (codebox mode).
	 */
	private static function load_persisted() {
		if ( ! self::$persist ) {
			return;
		}
		$overrides = get_option( 'vbfc_mock_overrides', array() );
		if ( is_array( $overrides ) ) {
			self::$overrides = $overrides;
		}
		$videos = get_option( 'vbfc_mock_videos', array() );
		if ( is_array( $videos ) ) {
			self::$videos = $videos;
		}
	}

	/**
	 * Current webhook URL state (null = untouched fixture).
	 *
	 * @return string|null
	 */
	private static function webhook_state() {
		if ( self::$persist ) {
			$stored = get_option( 'vbfc_mock_webhook_url', null );
			return null === $stored ? null : (string) $stored;
		}
		return self::$webhook_url;
	}

	/**
	 * Store the webhook URL state.
	 *
	 * @param string $url URL ('' = deleted).
	 */
	private static function set_webhook_state( $url ) {
		self::$webhook_url = $url;
		if ( self::$persist ) {
			update_option( 'vbfc_mock_webhook_url', $url, false );
		}
	}

	/**
	 * Persist video state.
	 */
	private static function save_videos() {
		if ( self::$persist ) {
			update_option( 'vbfc_mock_videos', self::$videos, false );
		}
	}

	/**
	 * Apply the newest matching override.
	 *
	 * @param array $request Request.
	 * @return array|WP_Error|null
	 */
	private static function match_override( array $request ) {
		for ( $i = count( self::$overrides ) - 1; $i >= 0; $i-- ) {
			$o = self::$overrides[ $i ];
			if ( '*' !== $o['method'] && $o['method'] !== $request['method'] ) {
				continue;
			}
			if ( ! preg_match( $o['regex'], $request['path'] ) ) {
				continue;
			}
			if ( $o['times'] > 0 && $o['used'] >= $o['times'] ) {
				continue;
			}
			++self::$overrides[ $i ]['used'];
			if ( self::$persist ) {
				$stored = self::$overrides;
				foreach ( $stored as $k => $item ) {
					if ( is_callable( $item['body'] ) ) {
						unset( $stored[ $k ] );
					}
				}
				update_option( 'vbfc_mock_overrides', array_values( $stored ), false );
			}
			$body = $o['body'];
			if ( is_callable( $body ) && ! is_string( $body ) ) {
				$out = call_user_func( $body, $request );
				if ( $out instanceof WP_Error ) {
					return $out;
				}
				if ( isset( $out['response'] ) ) {
					return $out;
				}
				return self::response(
					isset( $out[0] ) ? (int) $out[0] : 200,
					isset( $out[1] ) ? $out[1] : '',
					isset( $out[2] ) ? (array) $out[2] : array()
				);
			}
			return self::response( $o['status'], $body, $o['headers'] );
		}//end for
		return null;
	}

	/**
	 * Build a WP HTTP API response array.
	 *
	 * @param int          $status  Status.
	 * @param array|string $body    Body (arrays are JSON encoded).
	 * @param array        $headers Headers.
	 * @return array
	 */
	public static function response( $status, $body = '', array $headers = array() ) {
		$normalized = array();
		foreach ( $headers as $name => $value ) {
			$normalized[ strtolower( (string) $name ) ] = $value;
		}
		if ( is_array( $body ) ) {
			$body = wp_json_encode( $body );
			if ( ! isset( $normalized['content-type'] ) ) {
				$normalized['content-type'] = 'application/json; charset=UTF-8';
			}
		}
		if ( class_exists( '\WpOrg\Requests\Utility\CaseInsensitiveDictionary' ) ) {
			$header_bag = new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $normalized );
		} elseif ( class_exists( 'Requests_Utility_CaseInsensitiveDictionary' ) ) {
			$header_bag = new Requests_Utility_CaseInsensitiveDictionary( $normalized );
		} else {
			$header_bag = $normalized;
		}
		return array(
			'headers'  => $header_bag,
			'body'     => (string) $body,
			'response' => array(
				'code'    => (int) $status,
				'message' => function_exists( 'get_status_header_desc' ) ? get_status_header_desc( (int) $status ) : '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Default router.
	 *
	 * @param array $request Request.
	 * @return array [ route id, response ]
	 */
	private static function route( array $request ) {
		$method = $request['method'];
		$path   = rtrim( $request['path'], '/' );
		$host   = $request['host'];
		$uid    = '([a-f0-9]{32})';

		// Stream upload hosts (tus PATCH/HEAD, basic POST to a direct upload URL).
		if ( self::API_HOST !== $host ) {
			return self::route_media_host( $request );
		}

		$auth = isset( $request['headers']['authorization'] ) ? $request['headers']['authorization'] : '';
		if ( self::$require_auth && ( 0 !== strpos( $auth, 'Bearer ' ) || 'Bearer ' . self::INVALID_TOKEN === $auth ) ) {
			return array( 'auth-error', self::response( 403, self::fixture( 'error-auth' ) ) );
		}

		if ( '' === $request['account'] ) {
			if ( '/user/tokens/verify' === $path && 'GET' === $method ) {
				return array( 'token-verify', self::response( 200, self::fixture( 'token-verify' ) ) );
			}
			if ( '/graphql' === $path && 'POST' === $method ) {
				return array( 'graphql', self::response( 200, self::graphql_stats( $request ) ) );
			}
			return array( 'not-found', self::response( 404, self::fixture( 'error-not-found' ) ) );
		}

		if ( '/tokens/verify' === $path && 'GET' === $method ) {
			return array( 'account-token-verify', self::response( 200, self::fixture( 'token-verify' ) ) );
		}

		// Collection.
		if ( '/stream' === $path ) {
			if ( 'GET' === $method ) {
				return array( 'list', self::response( 200, self::list_videos( $request['query'] ) ) );
			}
			if ( 'POST' === $method ) {
				if ( isset( $request['headers']['tus-resumable'] ) ) {
					$fixture = self::fixture( 'tus-create' );
					return array( 'tus-create', self::response( 201, '', $fixture['headers'] ) );
				}
				$video = self::video( self::UID_BASIC, 'processing' );
				return array( 'basic-upload', self::response( 200, self::envelope( $video ) ) );
			}
		}

		$static = array(
			'GET /stream/storage-usage'  => array( 'storage', 'storage-usage' ),
			'POST /stream/direct_upload' => array( 'direct-upload', 'direct-upload' ),
			'POST /stream/keys'          => array( 'signing-key', 'signing-key' ),
			'GET /stream/webhook'        => array( 'webhook-get', 'webhook' ),
			'PUT /stream/webhook'        => array( 'webhook-put', 'webhook' ),
			'DELETE /stream/webhook'     => array( 'webhook-delete', 'empty' ),
		);
		if ( isset( $static[ $method . ' ' . $path ] ) ) {
			list( $id, $fixture ) = $static[ $method . ' ' . $path ];
			$data                 = self::fixture( $fixture );
			if ( 'webhook-put' === $id ) {
				$url = isset( $request['json']['notificationUrl'] ) ? (string) $request['json']['notificationUrl'] : ( isset( $request['json']['notification_url'] ) ? (string) $request['json']['notification_url'] : '' );
				self::set_webhook_state( $url );
				$data['result']['notificationUrl'] = $url;
			} elseif ( 'webhook-get' === $id ) {
				$state = self::webhook_state();
				if ( '' === $state ) {
					return array( 'webhook-missing', self::response( 404, self::fixture( 'error-not-found' ) ) );
				}
				if ( null !== $state ) {
					$data['result']['notificationUrl'] = $state;
				}
			} elseif ( 'webhook-delete' === $id ) {
				self::set_webhook_state( '' );
			}
			return array( $id, self::response( 200, $data ) );
		}

		if ( 'GET /stream/keys' === $method . ' ' . $path ) {
			$key = self::fixture( 'signing-key' );
			return array(
				'signing-keys',
				self::response(
					200,
					self::envelope(
						array(
							array(
								'id'      => $key['result']['id'],
								'created' => $key['result']['created'],
							),
						)
					)
				),
			);
		}

		if ( '/stream/copy' === $path && 'POST' === $method ) {
			$source                           = isset( $request['json']['url'] ) ? (string) $request['json']['url'] : '';
			$new                              = substr( md5( 'copy:' . $source ), 0, 32 );
			$video                            = self::video( $new, 'processing' );
			$video                            = self::apply_update( $video, is_array( $request['json'] ) ? $request['json'] : array() );
			$video['meta']['downloaded-from'] = $source;
			$video['status']['state']         = 'downloading';
			return array( 'copy', self::response( 200, self::envelope( $video ) ) );
		}

		if ( '/stream/clip' === $path && 'POST' === $method ) {
			$video = self::video( self::UID_CLIP, 'clip' );
			if ( isset( $request['json']['clippedFromVideoUID'] ) ) {
				$video['clippedFrom'] = $request['json']['clippedFromVideoUID'];
			}
			$video = self::apply_update( $video, is_array( $request['json'] ) ? $request['json'] : array() );
			return array( 'clip', self::response( 200, self::envelope( $video ) ) );
		}

		if ( preg_match( '#^/stream/' . $uid . '$#', $path, $m ) ) {
			$id = $m[1];
			if ( 'GET' === $method ) {
				$video = self::current_video( $id );
				if ( null === $video ) {
					return array( 'video-missing', self::response( 404, self::fixture( 'error-not-found' ) ) );
				}
				return array( 'video-get', self::response( 200, self::envelope( $video ) ) );
			}
			if ( 'POST' === $method ) {
				$video = self::current_video( $id );
				if ( null === $video ) {
					return array( 'video-missing', self::response( 404, self::fixture( 'error-not-found' ) ) );
				}
				$fields              = is_array( $request['json'] ) ? $request['json'] : array();
				$video               = self::apply_update( $video, $fields );
				$state               = isset( self::$videos[ $id ]['state'] ) ? self::$videos[ $id ]['state'] : 'ready';
				$merged              = isset( self::$videos[ $id ]['fields'] ) ? self::$videos[ $id ]['fields'] : array();
				self::$videos[ $id ] = array(
					'state'  => $state,
					'fields' => self::merge( $merged, self::update_fields( $fields ) ),
				);
				self::save_videos();
				return array( 'video-update', self::response( 200, self::envelope( $video ) ) );
			}
			if ( 'DELETE' === $method ) {
				if ( isset( self::$videos[ $id ] ) && 'missing' === self::$videos[ $id ]['state'] ) {
					return array( 'video-missing', self::response( 404, self::fixture( 'error-not-found' ) ) );
				}
				self::$videos[ $id ] = array(
					'state'  => 'missing',
					'fields' => array(),
				);
				self::save_videos();
				return array( 'video-delete', self::response( 200, self::fixture( 'empty' ) ) );
			}
		}//end if

		if ( preg_match( '#^/stream/' . $uid . '/captions$#', $path ) && 'GET' === $method ) {
			return array( 'captions-list', self::response( 200, self::fixture( 'captions-list' ) ) );
		}
		if ( preg_match( '#^/stream/' . $uid . '/captions/([A-Za-z0-9-]+)/vtt$#', $path ) && 'GET' === $method ) {
			return array( 'caption-vtt', self::response( 200, self::fixture_raw( 'caption-en.vtt' ), array( 'content-type' => 'text/vtt' ) ) );
		}
		if ( preg_match( '#^/stream/' . $uid . '/captions/([A-Za-z0-9-]+)/generate$#', $path, $m ) && 'POST' === $method ) {
			$data                       = self::fixture( 'caption-generate' );
			$data['result']['language'] = $m[2];
			return array( 'caption-generate', self::response( 200, $data ) );
		}
		if ( preg_match( '#^/stream/' . $uid . '/captions/([A-Za-z0-9-]+)$#', $path, $m ) ) {
			if ( 'PUT' === $method || 'GET' === $method ) {
				$data                       = self::fixture( 'caption' );
				$data['result']['language'] = $m[2];
				return array( 'PUT' === $method ? 'caption-upload' : 'caption-get', self::response( 200, $data ) );
			}
			if ( 'DELETE' === $method ) {
				return array( 'caption-delete', self::response( 200, self::fixture( 'empty' ) ) );
			}
		}
		if ( preg_match( '#^/stream/' . $uid . '/downloads(?:/(default|audio))?$#', $path, $m ) ) {
			$data = self::fixture( 'downloads', array( self::UID_READY => $m[1] ) );
			if ( 'POST' === $method ) {
				$data['result']['default']['status']          = 'inprogress';
				$data['result']['default']['percentComplete'] = 0;
				return array( 'downloads-create', self::response( 200, $data ) );
			}
			if ( 'GET' === $method ) {
				return array( 'downloads-get', self::response( 200, $data ) );
			}
			if ( 'DELETE' === $method ) {
				return array( 'downloads-delete', self::response( 200, self::fixture( 'empty' ) ) );
			}
		}
		if ( preg_match( '#^/stream/' . $uid . '/token$#', $path, $m ) && 'POST' === $method ) {
			return array( 'stream-token', self::response( 200, self::envelope( array( 'token' => 'cf-signed.' . $m[1] ) ) ) );
		}

		return array( 'not-found', self::response( 404, self::fixture( 'error-not-found' ) ) );
	}

	/**
	 * Requests to Stream media/upload hosts.
	 *
	 * @param array $request Request.
	 * @return array [ route id, response ]
	 */
	private static function route_media_host( array $request ) {
		$method = $request['method'];
		$key    = $request['host'] . $request['path'];
		if ( 'PATCH' === $method ) {
			$offset                    = isset( $request['headers']['upload-offset'] ) ? (int) $request['headers']['upload-offset'] : ( isset( self::$tus_offsets[ $key ] ) ? self::$tus_offsets[ $key ] : 0 );
			$length                    = is_string( $request['body'] ) ? strlen( $request['body'] ) : 0;
			self::$tus_offsets[ $key ] = $offset + $length;
			return array(
				'tus-patch',
				self::response(
					204,
					'',
					array(
						'tus-resumable' => '1.0.0',
						'upload-offset' => (string) self::$tus_offsets[ $key ],
					)
				),
			);
		}
		if ( 'HEAD' === $method ) {
			return array(
				'tus-head',
				self::response(
					200,
					'',
					array(
						'tus-resumable' => '1.0.0',
						'upload-offset' => (string) ( isset( self::$tus_offsets[ $key ] ) ? self::$tus_offsets[ $key ] : 0 ),
						'cache-control' => 'no-store',
					)
				),
			);
		}
		if ( 'POST' === $method && preg_match( '#^/[a-f0-9]{32}$#', $request['path'] ) ) {
			return array( 'direct-upload-post', self::response( 200, '' ) );
		}
		if ( 'GET' === $method && preg_match( '#/captions/[A-Za-z0-9-]+\.vtt$|\.vtt$#', $request['path'] ) ) {
			return array( 'media-vtt', self::response( 200, self::fixture_raw( 'caption-en.vtt' ), array( 'content-type' => 'text/vtt' ) ) );
		}
		if ( 'GET' === $method && false !== strpos( $request['path'], '/manifest/' ) ) {
			return array( 'media-manifest', self::response( 200, "#EXTM3U\n#EXT-X-VERSION:6\n", array( 'content-type' => 'application/vnd.apple.mpegurl' ) ) );
		}
		if ( 'GET' === $method && false !== strpos( $request['path'], '/thumbnails/' ) ) {
			return array( 'media-thumbnail', self::response( 200, 'JPEG', array( 'content-type' => 'image/jpeg' ) ) );
		}
		return array( 'media-not-found', self::response( 404, 'Not Found', array( 'content-type' => 'text/plain' ) ) );
	}

	/**
	 * GraphQL analytics fixture with its dates moved into the requested window:
	 * the newest fixture day becomes the latest date found in the request
	 * (variables or inline query), or today. Rows for other uids are dropped
	 * when the request filters on a uid.
	 *
	 * @param array $request Request.
	 * @return array
	 */
	private static function graphql_stats( array $request ) {
		$data     = self::fixture( 'graphql-stats' );
		$haystack = wp_json_encode( $request['json'] );
		preg_match_all( '/\b(20\d\d-\d\d-\d\d)\b/', (string) $haystack, $m );
		$end     = $m[1] ? max( $m[1] ) : gmdate( 'Y-m-d' );
		$groups  = array( 'streamMinutesViewedAdaptiveGroups', 'videoPlaybackEventsAdaptiveGroups' );
		$account = &$data['data']['viewer']['accounts'][0];
		$dates   = array();
		foreach ( $groups as $group ) {
			foreach ( $account[ $group ] as $row ) {
				$dates[] = $row['dimensions']['date'];
			}
		}
		$newest = max( $dates );
		$uid    = '';
		if ( preg_match_all( '/\b([a-f0-9]{32})\b/', (string) $haystack, $u ) ) {
			$candidates = array_values( array_diff( array_unique( $u[1] ), array( self::ACCOUNT_ID, (string) $request['account'] ) ) );
			$uid        = $candidates ? $candidates[0] : '';
		}
		foreach ( $groups as $group ) {
			$rows = array();
			foreach ( $account[ $group ] as $row ) {
				if ( '' !== $uid && $row['dimensions']['uid'] !== $uid ) {
					continue;
				}
				$offset                    = (int) round( ( strtotime( $newest ) - strtotime( $row['dimensions']['date'] ) ) / DAY_IN_SECONDS );
				$row['dimensions']['date'] = gmdate( 'Y-m-d', strtotime( $end ) - $offset * DAY_IN_SECONDS );
				$rows[]                    = $row;
			}
			$account[ $group ] = $rows;
		}
		unset( $account );
		return $data;
	}

	/**
	 * List videos honouring search / status / limit / asc.
	 *
	 * @param array $query Query.
	 * @return array Envelope.
	 */
	private static function list_videos( array $query ) {
		$data   = self::fixture( 'videos-list' );
		$videos = $data['result'];
		if ( ! empty( $query['search'] ) ) {
			$needle = strtolower( (string) $query['search'] );
			$videos = array_values(
				array_filter(
					$videos,
					static function ( $v ) use ( $needle ) {
						return false !== strpos( strtolower( isset( $v['meta']['name'] ) ? $v['meta']['name'] : '' ), $needle );
					}
				)
			);
		}
		if ( ! empty( $query['status'] ) ) {
			$status = (string) $query['status'];
			$videos = array_values(
				array_filter(
					$videos,
					static function ( $v ) use ( $status ) {
						return $v['status']['state'] === $status;
					}
				)
			);
		}
		if ( ! empty( $query['asc'] ) && 'false' !== $query['asc'] ) {
			$videos = array_reverse( $videos );
		}
		$total = count( $videos );
		if ( ! empty( $query['limit'] ) ) {
			$videos = array_slice( $videos, 0, max( 1, (int) $query['limit'] ) );
		}
		$data['result'] = $videos;
		$data['total']  = $total;
		$data['range']  = count( $videos );
		return $data;
	}

	/**
	 * Current video object for a uid according to state set with set_video().
	 *
	 * @param string $uid Uid.
	 * @return array|null Null when missing.
	 */
	private static function current_video( $uid ) {
		$state = 'ready';
		if ( self::UID_PROCESSING === $uid ) {
			$state = 'processing';
		} elseif ( self::UID_PRIVATE === $uid ) {
			$state = 'private';
		} elseif ( self::UID_ERROR === $uid ) {
			$state = 'error';
		} elseif ( self::UID_CLIP === $uid ) {
			$state = 'clip';
		}
		$fields = array();
		if ( isset( self::$videos[ $uid ] ) ) {
			$state  = self::$videos[ $uid ]['state'];
			$fields = self::$videos[ $uid ]['fields'];
		}
		if ( 'missing' === $state ) {
			return null;
		}
		return self::merge( self::video( $uid, $state ), $fields );
	}

	/**
	 * Apply an update body (POST /stream/{uid}) to a video object.
	 *
	 * @param array $video  Video.
	 * @param array $fields Body.
	 * @return array
	 */
	private static function apply_update( array $video, array $fields ) {
		return self::merge( $video, self::update_fields( $fields ) );
	}

	/**
	 * Keep only fields Cloudflare stores on update.
	 *
	 * @param array $fields Body.
	 * @return array
	 */
	private static function update_fields( array $fields ) {
		$allowed = array( 'meta', 'requireSignedURLs', 'allowedOrigins', 'thumbnailTimestampPct', 'scheduledDeletion', 'creator', 'maxDurationSeconds', 'uploadExpiry' );
		return array_intersect_key( $fields, array_flip( $allowed ) );
	}

	/**
	 * Recursive associative merge (lists are replaced, not appended).
	 *
	 * @param array $base  Base.
	 * @param array $extra Extra.
	 * @return array
	 */
	private static function merge( array $base, array $extra ) {
		foreach ( $extra as $key => $value ) {
			if ( is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && ! wp_is_numeric_array( $value ) && array() !== $value ) {
				$base[ $key ] = self::merge( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}
}
