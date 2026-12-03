<?php
/**
 * Plugin bootstrap / wiring (spec §0, §3.1, §3.2, §3.10, §5.1, §5.2, §5.9).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Plugin;

/**
 * @covers \VideoBlockForCloudflare\Plugin
 * @covers \VideoBlockForCloudflare\Activator
 */
class PluginTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Plugin' );
	}

	public function test_constants() {
		$this->assertTrue( defined( 'VBFC_VERSION' ) );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+/', VBFC_VERSION );
		$this->assertStringEndsWith( 'video-block-for-cloudflare.php', VBFC_PLUGIN_FILE );
		$this->assertStringEndsWith( '/', VBFC_PLUGIN_DIR );
		$this->assertFileExists( VBFC_PLUGIN_DIR . 'video-block-for-cloudflare.php' );
		$this->assertStringEndsWith( '/', VBFC_PLUGIN_URL );
		$this->assertSame( 'video/cloudflare-stream', VBFC_MIME_TYPE );
	}

	public function test_plugin_header() {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$data = get_plugin_data( VBFC_PLUGIN_FILE, false, false );
		// The name slugifies to the text domain (WordPress.org derives the slug from it).
		$this->assertSame( 'Video Block for Cloudflare', $data['Name'] );
		$this->assertSame( 'video-block-for-cloudflare', sanitize_title( $data['Name'] ) );
		$this->assertSame( 'video-block-for-cloudflare', $data['TextDomain'] );
		$this->assertSame( '', $data['DomainPath'], 'Translations come from WordPress.org language packs' );
		$this->assertSame( '6.7', $data['RequiresWP'] );
		$this->assertSame( '7.4', $data['RequiresPHP'] );
		$this->assertSame( VBFC_VERSION, $data['Version'] );
	}

	public function test_singleton_and_idempotent_init() {
		$a = Plugin::instance();
		$this->assertSame( $a, Plugin::instance() );

		$fired = 0;
		add_action(
			'vbfc_init',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		$before = $GLOBALS['wp_filter']['rest_api_init']->callbacks ?? array();
		$a->init();
		$after = $GLOBALS['wp_filter']['rest_api_init']->callbacks ?? array();
		$this->assertSame( 0, $fired, 'init() is idempotent: a second call does nothing' );
		$this->assertSame( count( $before, COUNT_RECURSIVE ), count( $after, COUNT_RECURSIVE ) );
	}

	public function test_client() {
		$this->require_classes( 'Api\Client' );
		$this->assertInstanceOf( 'VideoBlockForCloudflare\Api\Client', Plugin::instance()->client() );
	}

	public function test_rest_routes_registered() {
		$routes = array_keys( $this->rest_server()->get_routes() );
		$paths  = array(
			'GET /vbfc/v1/settings',
			'POST /vbfc/v1/settings/verify',
			'POST /vbfc/v1/settings/signing-key',
			'POST /vbfc/v1/settings/webhook',
			'GET /vbfc/v1/settings/storage',
			'GET /vbfc/v1/videos',
			'POST /vbfc/v1/videos/import',
			'GET /vbfc/v1/videos/42',
			'GET /vbfc/v1/videos/42/status',
			'POST /vbfc/v1/videos/42/promote',
			'POST /vbfc/v1/videos/42/clip',
			'POST /vbfc/v1/videos/42/restore',
			'GET /vbfc/v1/videos/42/download',
			'GET /vbfc/v1/videos/42/captions',
			'POST /vbfc/v1/videos/42/captions/en',
			'POST /vbfc/v1/videos/42/captions/pt-BR/generate',
			'GET /vbfc/v1/captions/' . CF_Mock::UID_READY . '/en.vtt',
			'GET /vbfc/v1/chapters/' . CF_Mock::UID_READY . '.vtt',
			'POST /vbfc/v1/uploads/direct',
			'POST /vbfc/v1/uploads/tus',
			'POST /vbfc/v1/uploads/42/complete',
			'POST /vbfc/v1/webhook',
			'POST /vbfc/v1/token',
			'GET /vbfc/v1/playlists',
			'GET /vbfc/v1/playlists/abc123',
			'GET /vbfc/v1/stats',
		);
		$server = $this->rest_server();
		foreach ( $paths as $spec ) {
			list( $method, $path ) = explode( ' ', $spec, 2 );
			$found                 = false;
			foreach ( $routes as $route ) {
				if ( ! preg_match( '@^' . $route . '$@i', $path ) ) {
					continue;
				}
				foreach ( $server->get_routes()[ $route ] as $handler ) {
					if ( ! empty( $handler['methods'][ $method ] ) ) {
						$found = true;
						break 2;
					}
				}
			}
			$this->assertTrue( $found, "No route handles $spec" );
		}
	}

	public function test_every_route_has_permission_callback() {
		foreach ( $this->rest_server()->get_routes( 'vbfc/v1' ) as $route => $handlers ) {
			if ( '/vbfc/v1' === $route ) {
				continue; // Namespace index registered by core.
			}
			foreach ( $handlers as $handler ) {
				if ( isset( $handler['methods'] ) ) {
					$this->assertArrayHasKey( 'permission_callback', $handler, "$route has a permission_callback" );
					$this->assertNotNull( $handler['permission_callback'], "$route has a permission_callback" );
				}
			}
		}
	}

	public function test_shortcodes_and_embed_registered() {
		$this->assertTrue( shortcode_exists( 'vbfc' ) );
		$this->assertTrue( shortcode_exists( 'cloudflare_stream' ) );
	}

	public function test_player_assets_registered() {
		if ( ! file_exists( VBFC_PLUGIN_DIR . 'build/player/index.js' ) ) {
			$this->markTestSkipped( 'build/player not built; run `npm run build`.' );
		}
		$this->assertTrue( wp_script_is( 'vbfc-player', 'registered' ) );
		$this->assertTrue( wp_style_is( 'vbfc-player', 'registered' ) );
		// Earlier tests in the same process render players (which enqueue the
		// bundle), so start from a clean queue and check that the generic
		// front-end hook does not enqueue it on its own.
		wp_dequeue_script( 'vbfc-player' );
		wp_dequeue_style( 'vbfc-player' );
		do_action( 'wp_enqueue_scripts' );
		$this->assertFalse( wp_script_is( 'vbfc-player', 'enqueued' ), 'Player is not enqueued by default' );
		$inline = wp_scripts()->get_data( 'vbfc-player', 'before' );
		$this->assertStringContainsString( 'vbfcPlayerSettings', wp_json_encode( $inline ) );
	}

	public function test_blocks_registered() {
		if ( ! file_exists( VBFC_PLUGIN_DIR . 'build/blocks/video/block.json' ) ) {
			$this->markTestSkipped( 'build/blocks not built; run `npm run build`.' );
		}
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( array( 'vbfc/video', 'vbfc/playlist', 'vbfc/latest-videos' ) as $name ) {
			$this->assertTrue( $registry->is_registered( $name ), "$name is registered" );
			$this->assertIsCallable( $registry->get_registered( $name )->render_callback );
		}
	}

	public function test_activation_and_deactivation() {
		$this->require_classes( 'Activator' );
		wp_clear_scheduled_hook( 'vbfc_daily' );
		delete_option( 'vbfc_settings' );
		VideoBlockForCloudflare\Activator::activate();
		$this->assertNotFalse( wp_next_scheduled( 'vbfc_daily' ) );
		$this->assertIsArray( get_option( 'vbfc_settings' ) );

		// Does not overwrite existing settings.
		update_option( 'vbfc_settings', array_merge( get_option( 'vbfc_settings' ), array( 'account_id' => 'keep' ) ) );
		VideoBlockForCloudflare\Activator::activate();
		$this->assertSame( 'keep', get_option( 'vbfc_settings' )['account_id'] );

		wp_schedule_single_event( time() + 60, 'vbfc_poll_processing' );
		VideoBlockForCloudflare\Activator::deactivate();
		$this->assertFalse( wp_next_scheduled( 'vbfc_daily' ) );
		$this->assertFalse( wp_next_scheduled( 'vbfc_poll_processing' ) );
	}

	public function test_uninstall_cleans_options_only() {
		$file = VBFC_PLUGIN_DIR . 'uninstall.php';
		$this->assertFileExists( $file );
		$id = $this->create_stream_attachment();
		update_option( 'vbfc_playlist_index', array( 'playlists' => array() ) );
		set_transient( 'vbfc_storage_usage', array( 'x' => 1 ), 60 );
		update_option(
			'vbfc_signing_key',
			array(
				'id'  => 'k',
				'pem' => 'p',
			)
		);
		update_option( 'vbfc_webhook_secret', 's' );
		CF_Mock::reset();

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( VBFC_PLUGIN_FILE ) );
		}
		include $file;

		foreach ( array( 'vbfc_settings', 'vbfc_api_token', 'vbfc_signing_key', 'vbfc_webhook_secret', 'vbfc_playlist_index' ) as $option ) {
			$this->assertFalse( get_option( $option ), "$option removed" );
		}
		if ( ! self::is_sqlite() ) {
			// uninstall.php finds transients with `LIKE '\_transient\_vbfc\_%'`
			// (esc_like); the SQLite translator does not honour backslash escapes.
			$this->assertFalse( get_transient( 'vbfc_storage_usage' ) );
		}
		$this->assertNotNull( get_post( $id ), 'Attachments are kept' );
		$this->assertSame( 0, CF_Mock::count( 'DELETE' ), 'Remote videos are kept' );
	}

	public function test_admin_page_registered() {
		$this->require_classes( 'Admin_Page' );
		$this->login();
		set_current_screen( 'dashboard' );
		do_action( 'admin_menu' );
		$this->assertNotEmpty( menu_page_url( 'vbfc', false ) );
		$this->assertStringContainsString( 'upload.php', menu_page_url( 'vbfc', false ) );
		$this->assertNotEmpty( menu_page_url( 'vbfc-settings', false ) );
		set_current_screen( 'front' );
	}

	public function test_cli_command() {
		if ( ! class_exists( 'WP_CLI' ) ) {
			$this->markTestSkipped( 'WP-CLI is not loaded in this test runtime.' );
		}
		$this->require_classes( 'Cli\Command' );
		$class = self::cls( 'Cli\Command' );
		foreach ( array( 'status', 'import', 'sync', 'promote', 'delete' ) as $method ) {
			$this->assertTrue( method_exists( $class, $method ), "wp vbfc $method" );
		}
		$this->assertTrue( method_exists( $class, 'list_' ) || method_exists( $class, '_list' ) || method_exists( $class, 'list' ), 'wp vbfc list' );
		$this->assertTrue( method_exists( $class, 'import_all' ) || method_exists( $class, 'import-all' ), 'wp vbfc import-all' );
	}
}
