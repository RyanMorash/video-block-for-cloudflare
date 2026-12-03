<?php
/**
 * Plugin bootstrap and service wiring.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later): the
 * Initializer's idempotent init + `videopress_init` action pattern.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

use VideoBlockForCloudflare\Api\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin singleton.
 */
final class Plugin {

	/**
	 * Services instantiated by init(), in order. Each class has a public
	 * no-arg constructor and a register() method that only adds hooks.
	 */
	const SERVICES = array(
		Rest\Settings_Controller::class,
		Attachment::class,
		Attachment_Sync::class,
		Access_Control::class,
		Rest\Videos_Controller::class,
		Rest\Uploads_Controller::class,
		Rest\Webhook_Controller::class,
		Rest\Captions_Controller::class,
		Rest\Token_Controller::class,
		Assets::class,
		Blocks::class,
		Shortcodes::class,
		Embeds::class,
		Playlists::class,
		Stats::class,
		Admin_Page::class,
		Rest\Playlists_Controller::class,
		Rest\Stats_Controller::class,
	);

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether init() already ran.
	 *
	 * @var bool
	 */
	private $initialized = false;

	/**
	 * Registered service instances keyed by class name.
	 *
	 * @var object[]
	 */
	private $services = array();

	/**
	 * Lazily built API client.
	 *
	 * @var Client|null
	 */
	private $client = null;

	/**
	 * Get the singleton.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor (singleton).
	 */
	private function __construct() {}

	/**
	 * Wire up all services. Idempotent. Fires `vbfc_init`.
	 *
	 * @return void
	 */
	public function init(): void {
		if ( $this->initialized ) {
			return;
		}
		$this->initialized = true;

		add_action( 'init', array( $this, 'load_textdomain' ), 1 );
		add_action( 'init', array( $this, 'maybe_upgrade' ), 2 );

		// Rebuild the client when credentials change.
		add_action( 'vbfc_settings_updated', array( $this, 'reset_client' ) );
		add_action( 'vbfc_api_token_updated', array( $this, 'reset_client' ) );
		add_action( 'switch_blog', array( $this, 'reset_client' ) );

		// A new account has no videos to read the customer code from; detect it once one is ready.
		add_action( 'vbfc_video_ready', array( $this, 'maybe_detect_customer_code' ), 5, 2 );

		foreach ( self::SERVICES as $class ) {
			$this->register_service( $class );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( Cli\Command::class ) && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'vbfc', Cli\Command::class );
		}

		/**
		 * Fires after the plugin wired its services.
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'vbfc_init', $this );
	}

	/**
	 * Instantiate a service and call register(). Missing classes are skipped.
	 *
	 * @param string $class_name Class name.
	 * @return void
	 */
	private function register_service( string $class_name ): void {
		if ( isset( $this->services[ $class_name ] ) || ! class_exists( $class_name ) ) {
			return;
		}
		$service = new $class_name();
		if ( method_exists( $service, 'register' ) ) {
			$service->register();
		}
		$this->services[ $class_name ] = $service;
	}

	/**
	 * Get a registered service instance.
	 *
	 * @param string $class_name Class name.
	 * @return object|null
	 */
	public function get( string $class_name ) {
		return $this->services[ $class_name ] ?? null;
	}

	/**
	 * Whether init() ran.
	 *
	 * @return bool
	 */
	public function is_initialized(): bool {
		return $this->initialized;
	}

	/**
	 * Cloudflare API client built from current settings.
	 *
	 * @return Client
	 */
	public function client(): Client {
		$account = Options::get_account_id();
		$token   = Options::get_api_token();

		if ( null === $this->client || ! $this->client->matches( $account, $token ) ) {
			/**
			 * Filters the API client instance (e.g. to inject a mock in tests).
			 *
			 * @param Client $client Client.
			 */
			$client       = apply_filters( 'vbfc_api_client', new Client( $account, $token ) );
			$this->client = $client instanceof Client ? $client : new Client( $account, $token );
		}

		return $this->client;
	}

	/**
	 * Drop the cached client.
	 *
	 * @return void
	 */
	public function reset_client(): void {
		$this->client = null;
	}

	/**
	 * Load translations.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'video-block-for-cloudflare', false, dirname( plugin_basename( VBFC_PLUGIN_FILE ) ) . '/languages' );
	}

	/**
	 * Run activation-time setup for sites that updated without re-activating.
	 *
	 * @return void
	 */
	public function maybe_upgrade(): void {
		$stored = get_option( Options::OPTION, null );
		if ( ! is_array( $stored ) || ! isset( $stored['db_version'] ) || (int) $stored['db_version'] < Options::DB_VERSION ) {
			Activator::activate_site();
			Options::update( array( 'db_version' => Options::DB_VERSION ) );
			return;
		}
		Activator::schedule_events();
	}

	/**
	 * When the customer code is still unknown, re-verify once a video is ready.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $uid           UID.
	 * @return void
	 */
	public function maybe_detect_customer_code( $attachment_id = 0, $uid = '' ): void {
		unset( $attachment_id );
		if ( '' !== Options::get_customer_code() || ! Status::has_credentials() ) {
			return;
		}
		$uid = Utils::sanitize_uid( (string) $uid );
		if ( '' !== $uid ) {
			try {
				if ( Status::maybe_store_customer_code( $this->client()->get_video( $uid ) ) ) {
					return;
				}
			} catch ( Api\Api_Exception $e ) {
				// Fall through to a full verification.
				unset( $e );
			}
		}
		Status::verify_connection();
	}
}
