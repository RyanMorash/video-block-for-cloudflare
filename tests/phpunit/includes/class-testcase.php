<?php
/**
 * Base test case for the plugin suite.
 *
 * Extends WP_UnitTestCase when the WordPress test library is loaded (both the
 * wp-codebox managed harness and the classic WP test library provide it), else
 * the Yoast polyfill TestCase so pure helpers can still be exercised.
 *
 * @package VideoBlockForCloudflare\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.Classes.DuplicateClassName.Found

if ( class_exists( 'WP_UnitTestCase' ) ) {
	/**
	 * Base selected at load time.
	 */
	abstract class VBFC_TestCase_Base extends WP_UnitTestCase {}
} else {
	/**
	 * Base selected at load time.
	 */
	abstract class VBFC_TestCase_Base extends Yoast\PHPUnitPolyfills\TestCases\TestCase {}
}

/**
 * Shared helpers for every *Test.php in tests/phpunit.
 */
abstract class VBFC_TestCase extends VBFC_TestCase_Base {

	const NS = 'VideoBlockForCloudflare\\';

	/**
	 * REST server for the current test.
	 *
	 * @var WP_REST_Server|null
	 */
	protected $server;

	/**
	 * Cached RSA key pair.
	 *
	 * @var array|null
	 */
	private static $keypair;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		CF_Mock::install();
		CF_Mock::reset();
		CF_Mock::$block_unmatched = true;
		$this->configure();
		wp_set_current_user( 0 );
		if ( function_exists( 'wp_cache_flush_group' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'vbfc' );
		}
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		CF_Mock::reset();
		self::reset_plugin_static_state();
		$GLOBALS['wp_rest_server'] = null;
		$this->server              = null;
		parent::tear_down();
	}

	/**
	 * Reset per-request static caches in plugin classes. Test databases may
	 * reuse post IDs after a rolled-back transaction (SQLite), which a long-lived
	 * PHP process would otherwise see as "already handled".
	 */
	protected static function reset_plugin_static_state() {
		$statics = array(
			'Attachment_Sync' => array( 'remote_handled' ),
		);
		foreach ( $statics as $class_name => $properties ) {
			$fqcn = self::cls( $class_name );
			if ( ! class_exists( $fqcn, false ) ) {
				continue;
			}
			foreach ( $properties as $property ) {
				if ( ! property_exists( $fqcn, $property ) ) {
					continue;
				}
				$ref = new ReflectionProperty( $fqcn, $property );
				if ( $ref->isStatic() ) {
					$ref->setAccessible( true );
					$ref->setValue( null, array() );
				}
			}
		}
	}

	/**
	 * Whether the test database is SQLite (wp-codebox / Playground).
	 *
	 * @return bool
	 */
	protected static function is_sqlite() {
		return ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE )
			|| ( isset( $GLOBALS['wpdb'] ) && false !== stripos( get_class( $GLOBALS['wpdb'] ), 'sqlite' ) );
	}

	/**
	 * Fully-qualified plugin class name.
	 *
	 * @param string $class_name Class relative to the plugin namespace (e.g. 'Rest\Videos_Controller').
	 * @return string
	 */
	protected static function cls( $class_name ) {
		return 0 === strpos( $class_name, '\\' ) ? ltrim( $class_name, '\\' ) : self::NS . $class_name;
	}

	/**
	 * Require plugin classes (spec contract). A missing class fails the test
	 * with a clear message; set VBFC_TESTS_ALLOW_MISSING=1 to skip instead
	 * (useful while units are being developed in parallel).
	 *
	 * @param string ...$classes Class names relative to the plugin namespace.
	 */
	protected function require_classes( ...$classes ) {
		foreach ( $classes as $class_name ) {
			$fqcn = self::cls( $class_name );
			if ( class_exists( $fqcn ) ) {
				continue;
			}
			$message = sprintf( 'Plugin class %s is not available (see docs/architecture.md).', $fqcn );
			if ( getenv( 'VBFC_TESTS_ALLOW_MISSING' ) ) {
				$this->markTestSkipped( $message );
			}
			$this->fail( $message );
		}
	}

	/**
	 * Require a public method on a plugin class.
	 *
	 * @param string $class_name Class.
	 * @param string $method     Method.
	 */
	protected function require_method( $class_name, $method ) {
		$this->require_classes( $class_name );
		if ( ! method_exists( self::cls( $class_name ), $method ) ) {
			$message = sprintf( 'Method %s::%s() is not available (see docs/architecture.md).', self::cls( $class_name ), $method );
			if ( getenv( 'VBFC_TESTS_ALLOW_MISSING' ) ) {
				$this->markTestSkipped( $message );
			}
			$this->fail( $message );
		}
	}

	/**
	 * Configure the plugin with mock credentials.
	 *
	 * @param array  $settings Settings merged into vbfc_settings.
	 * @param string $token    API token ('' to unset).
	 */
	protected function configure( array $settings = array(), $token = CF_Mock::API_TOKEN ) {
		$current = get_option( 'vbfc_settings', array() );
		$current = is_array( $current ) ? $current : array();
		$values  = array_merge(
			$current,
			array(
				'account_id'    => CF_Mock::ACCOUNT_ID,
				'customer_code' => CF_Mock::CUSTOMER_CODE,
				'connection'    => array(
					'ok'         => true,
					'checked_at' => time(),
					'error'      => '',
				),
			),
			$settings
		);
		update_option( 'vbfc_settings', $values );
		if ( '' === $token ) {
			delete_option( 'vbfc_api_token' );
		} else {
			update_option( 'vbfc_api_token', $token, false );
		}
	}

	/**
	 * Remove credentials and settings.
	 */
	protected function unconfigure() {
		delete_option( 'vbfc_settings' );
		delete_option( 'vbfc_api_token' );
		delete_option( 'vbfc_signing_key' );
		delete_option( 'vbfc_webhook_secret' );
	}

	/**
	 * Set one plugin setting.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	protected function set_setting( $key, $value ) {
		$this->configure( array( $key => $value ) );
	}

	/**
	 * Store the fixture signing key via Options::set_signing_key().
	 *
	 * @return array [ 'id' => string, 'pem' => string ]
	 */
	protected function install_signing_key() {
		$this->require_method( 'Options', 'set_signing_key' );
		$fixture = CF_Mock::fixture( 'signing-key' );
		call_user_func( array( self::cls( 'Options' ), 'set_signing_key' ), $fixture['result']['id'], $fixture['result']['pem'] );
		return array(
			'id'  => $fixture['result']['id'],
			'pem' => $fixture['result']['pem'],
		);
	}

	/**
	 * Store the webhook secret.
	 *
	 * @param string $secret Secret.
	 */
	protected function install_webhook_secret( $secret = CF_Mock::WEBHOOK_SECRET ) {
		$this->require_method( 'Options', 'set_webhook_secret' );
		call_user_func( array( self::cls( 'Options' ), 'set_webhook_secret' ), $secret );
	}

	/**
	 * Create a user with a role and log in.
	 *
	 * @param string $role Role.
	 * @return int User id.
	 */
	protected function login( $role = 'administrator' ) {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		if ( is_multisite() && 'administrator' === $role ) {
			grant_super_admin( $user_id );
		}
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * Fresh REST server with routes registered.
	 *
	 * @return WP_REST_Server
	 */
	protected function rest_server() {
		if ( ! $this->server ) {
			$class                     = class_exists( 'Spy_REST_Server' ) ? 'Spy_REST_Server' : 'WP_REST_Server';
			$this->server              = new $class();
			$GLOBALS['wp_rest_server'] = $this->server;
			do_action( 'rest_api_init', $this->server );
		}
		return $this->server;
	}

	/**
	 * Build a REST request.
	 *
	 * @param string     $method  Method.
	 * @param string     $route   Route (e.g. '/vbfc/v1/videos').
	 * @param array|null $params  Query params (GET) or JSON body (others).
	 * @param array      $headers Headers.
	 * @return WP_REST_Request
	 */
	protected function rest_request( $method, $route, $params = null, array $headers = array() ) {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		if ( null !== $params ) {
			if ( 'GET' === strtoupper( $method ) || 'DELETE' === strtoupper( $method ) ) {
				$request->set_query_params( $params );
			} else {
				$request->set_header( 'content-type', 'application/json' );
				$request->set_body( wp_json_encode( $params ) );
			}
		}
		return $request;
	}

	/**
	 * Dispatch a request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	protected function dispatch( WP_REST_Request $request ) {
		$this->rest_server();
		return rest_do_request( $request );
	}

	/**
	 * Build and dispatch a request.
	 *
	 * @param string     $method  Method.
	 * @param string     $route   Route.
	 * @param array|null $params  Params / JSON body.
	 * @param array      $headers Headers.
	 * @return WP_REST_Response
	 */
	protected function rest( $method, $route, $params = null, array $headers = array() ) {
		return $this->dispatch( $this->rest_request( $method, $route, $params, $headers ) );
	}

	/**
	 * Assert a REST response status (with the error payload in the message).
	 *
	 * @param int              $status   Expected.
	 * @param WP_REST_Response $response Response.
	 */
	protected function assertStatus( $status, $response ) {
		$this->assertInstanceOf( 'WP_REST_Response', $response );
		$this->assertSame( $status, $response->get_status(), 'Unexpected status. Body: ' . wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Assert an error response with a status (and optional code).
	 *
	 * @param int              $status   Status.
	 * @param WP_REST_Response $response Response.
	 * @param string|null      $code     Error code.
	 */
	protected function assertErrorStatus( $status, $response, $code = null ) {
		$this->assertStatus( $status, $response );
		if ( null !== $code ) {
			$data = $response->get_data();
			$this->assertSame( $code, isset( $data['code'] ) ? $data['code'] : null );
		}
	}

	/**
	 * Assert 401 (logged out) or 403 (logged in) for a permission failure.
	 *
	 * @param WP_REST_Response $response Response.
	 */
	protected function assertForbidden( $response ) {
		$this->assertInstanceOf( 'WP_REST_Response', $response );
		$this->assertContains( $response->get_status(), array( 401, 403 ), 'Expected 401/403, got ' . $response->get_status() . ': ' . wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Assert a WP_Error carries an HTTP status.
	 *
	 * @param int   $status Status.
	 * @param mixed $error  Value.
	 */
	protected function assertWPErrorStatus( $status, $error ) {
		$this->assertInstanceOf( 'WP_Error', $error );
		$data = $error->get_error_data();
		$this->assertIsArray( $data );
		$this->assertSame( $status, isset( $data['status'] ) ? (int) $data['status'] : null );
	}

	/**
	 * Create a Stream-only attachment through Attachment::create_for_uid().
	 *
	 * @param string     $uid   Uid.
	 * @param array      $args  Args (title, description, post_parent, privacy, author).
	 * @param array|null $video Cloudflare video object (default: ready fixture).
	 * @return int Attachment id.
	 */
	protected function create_stream_attachment( $uid = CF_Mock::UID_READY, array $args = array(), $video = null ) {
		$this->require_method( 'Attachment', 'create_for_uid' );
		$video = null === $video ? CF_Mock::video( $uid ) : $video;
		$id    = call_user_func( array( self::cls( 'Attachment' ), 'create_for_uid' ), $uid, $video, $args );
		$this->assertIsInt( $id );
		$this->assertGreaterThan( 0, $id );
		return $id;
	}

	/**
	 * Create a local (non-Stream) video attachment with a real file on disk.
	 *
	 * @param array $args Post args.
	 * @return int Attachment id.
	 */
	protected function create_local_video( array $args = array() ) {
		$upload = wp_upload_dir();
		wp_mkdir_p( $upload['path'] );
		$file = trailingslashit( $upload['path'] ) . 'vbfc-local-' . wp_generate_password( 6, false ) . '.mp4';
		// Minimal ISO-BMFF header; contents are irrelevant to the mock.
		file_put_contents( $file, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat( "\x00", 1024 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$id = self::factory()->attachment->create_object(
			array_merge(
				array(
					'file'           => $file,
					'post_mime_type' => 'video/mp4',
					'post_title'     => 'Local clip',
					'post_status'    => 'inherit',
				),
				$args
			)
		);
		update_attached_file( $id, $file );
		return $id;
	}

	/**
	 * Create a published post with content.
	 *
	 * Unless `post_author` is given the post is written by an editor: only
	 * content from people who can manage media authorises private playback
	 * (Access_Control).
	 *
	 * @param string $content Content.
	 * @param array  $args    Extra post args.
	 * @return int
	 */
	protected function create_post_with( $content, array $args = array() ) {
		if ( ! isset( $args['post_author'] ) ) {
			$args['post_author'] = self::factory()->user->create( array( 'role' => 'editor' ) );
		}
		return self::factory()->post->create(
			array_merge(
				array(
					'post_status'  => 'publish',
					'post_content' => $content,
				),
				$args
			)
		);
	}

	/**
	 * A 2048-bit RSA key pair generated with openssl for the test run.
	 *
	 * @return array [ 'private' => PEM, 'public' => PEM ]
	 */
	protected static function rsa_keypair() {
		if ( null === self::$keypair ) {
			$key     = @openssl_pkey_new( // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				array(
					'private_key_bits' => 2048,
					'private_key_type' => OPENSSL_KEYTYPE_RSA,
				)
			);
			$private = '';
			if ( $key && @openssl_pkey_export( $key, $private ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$details = openssl_pkey_get_details( $key );
			} else {
				// PHP-WASM (wp-codebox Playground) cannot generate keys: use the
				// openssl-generated throwaway key stored in signing-key.json.
				$fixture = CF_Mock::fixture( 'signing-key' );
				$private = base64_decode( $fixture['result']['pem'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				$details = openssl_pkey_get_details( openssl_pkey_get_private( $private ) );
			}
			self::$keypair = array(
				'private' => $private,
				'public'  => $details['key'],
			);
		}//end if
		return self::$keypair;
	}

	/**
	 * Public key PEM for the fixture signing key.
	 *
	 * @return string
	 */
	protected static function fixture_public_key() {
		$fixture = CF_Mock::fixture( 'signing-key' );
		$private = base64_decode( $fixture['result']['pem'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$details = openssl_pkey_get_details( openssl_pkey_get_private( $private ) );
		return $details['key'];
	}

	/**
	 * Base64url decode.
	 *
	 * @param string $data Data.
	 * @return string
	 */
	protected static function b64url_decode( $data ) {
		$data = strtr( $data, '-_', '+/' );
		$pad  = strlen( $data ) % 4;
		if ( $pad ) {
			$data .= str_repeat( '=', 4 - $pad );
		}
		return (string) base64_decode( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	/**
	 * Split and decode a JWT.
	 *
	 * @param string $jwt Token.
	 * @return array [ 'header' => array, 'claims' => array, 'signature' => binary, 'input' => string ]
	 */
	protected function decode_jwt( $jwt ) {
		$parts = explode( '.', (string) $jwt );
		$this->assertCount( 3, $parts, 'JWT must have three segments' );
		foreach ( $parts as $part ) {
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+$/', $part, 'JWT segments must be base64url without padding' );
		}
		return array(
			'header'    => json_decode( self::b64url_decode( $parts[0] ), true ),
			'claims'    => json_decode( self::b64url_decode( $parts[1] ), true ),
			'signature' => self::b64url_decode( $parts[2] ),
			'input'     => $parts[0] . '.' . $parts[1],
		);
	}

	/**
	 * Parse HTML into an XPath helper.
	 *
	 * @param string $html HTML.
	 * @return DOMXPath
	 */
	protected function xpath( $html ) {
		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><!DOCTYPE html><html><body>' . $html . '</body></html>' );
		libxml_clear_errors();
		return new DOMXPath( $doc );
	}

	/**
	 * Extract the player_config JSON from the first [data-vbfc-player] element.
	 *
	 * @param string $html Markup.
	 * @param int    $index Which player (0-based).
	 * @return array
	 */
	protected function player_config_from( $html, $index = 0 ) {
		$nodes = $this->xpath( $html )->query( '//*[@data-vbfc-player]' );
		$this->assertGreaterThan( $index, $nodes->length, 'No [data-vbfc-player] element in: ' . $html );
		$json = $nodes->item( $index )->getAttribute( 'data-vbfc-player' );
		$data = json_decode( $json, true );
		$this->assertIsArray( $data, 'data-vbfc-player is not valid JSON: ' . $json );
		return $data;
	}

	/**
	 * Class attribute tokens of the first node matching an XPath.
	 *
	 * @param string $html  HTML.
	 * @param string $query XPath.
	 * @return string[]
	 */
	protected function classes_of( $html, $query ) {
		$nodes = $this->xpath( $html )->query( $query );
		$this->assertGreaterThan( 0, $nodes->length, 'Nothing matches ' . $query );
		return preg_split( '/\s+/', trim( $nodes->item( 0 )->getAttribute( 'class' ) ) );
	}

	/**
	 * Call a static plugin method.
	 *
	 * @param string $class_name Class.
	 * @param string $method     Method.
	 * @param mixed  ...$args    Args.
	 * @return mixed
	 */
	protected function call( $class_name, $method, ...$args ) {
		$this->require_method( $class_name, $method );
		return call_user_func_array( array( self::cls( $class_name ), $method ), $args );
	}

	/**
	 * Get a decoded plugin setting value straight from the option.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	protected function raw_setting( $key ) {
		$all = get_option( 'vbfc_settings', array() );
		return is_array( $all ) && array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}
}
