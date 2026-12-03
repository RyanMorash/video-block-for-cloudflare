<?php
/**
 * REST: plugin settings, connection checks, signing key, webhook, storage.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * the videopress/v1/settings endpoint (manage_options GET/POST).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare\Rest;

use VideoBlockForCloudflare\Api\Api_Exception;
use VideoBlockForCloudflare\Attachment_Sync;
use VideoBlockForCloudflare\Options;
use VideoBlockForCloudflare\Plugin;
use VideoBlockForCloudflare\Status;
use VideoBlockForCloudflare\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Settings controller (`vbfc/v1/settings*`).
 */
class Settings_Controller extends \WP_REST_Controller {

	/**
	 * Storage usage transient.
	 */
	const STORAGE_TRANSIENT = 'vbfc_storage_usage';

	/**
	 * Settings keys that are managed internally and never writable via REST.
	 */
	const INTERNAL_KEYS = array( 'connection', 'webhook_registered', 'db_version' );

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->namespace = 'vbfc/v1';
		$this->rest_base = 'settings';
	}

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $this->get_update_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/verify',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'verify' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/signing-key',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_signing_key' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'revoke_previous' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/webhook',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'register_webhook' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'unregister_webhook' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/storage',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_storage' ),
					'permission_callback' => array( $this, 'can_upload' ),
					'args'                => array(
						'refresh' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
	}

	/**
	 * Permission: manage_options.
	 *
	 * @return bool|\WP_Error
	 */
	public function can_manage() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to manage Cloudflare Stream settings.', 'video-block-for-cloudflare' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Permission: upload_files.
	 *
	 * @return bool|\WP_Error
	 */
	public function can_upload() {
		if ( current_user_can( 'upload_files' ) ) {
			return true;
		}
		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to view Cloudflare Stream storage.', 'video-block-for-cloudflare' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Arguments accepted by POST /settings.
	 *
	 * @return array
	 */
	protected function get_update_args(): array {
		$args = array(
			'api_token'         => array(
				'description' => __( 'Cloudflare API token (write-only; empty keeps the current token).', 'video-block-for-cloudflare' ),
				'type'        => 'string',
			),
			'account_id'        => array(
				'type' => 'string',
			),
			'customer_code'     => array(
				'type' => 'string',
			),
			'captions_language' => array(
				'type' => 'string',
			),
			'allowed_origins'   => array(
				'type'  => array( 'array', 'string' ),
				'items' => array( 'type' => 'string' ),
			),
			'token_ttl'         => array(
				'type' => 'integer',
			),
		);

		foreach ( array( 'private_for_site', 'auto_captions', 'preload_disabled', 'download_disabled', 'restrict_origins', 'delete_remote', 'auto_upload' ) as $bool ) {
			$args[ $bool ] = array( 'type' => 'boolean' );
		}

		return $args;
	}

	/**
	 * Settings shape returned by GET/POST (no secrets).
	 *
	 * @return array
	 */
	public static function settings_response(): array {
		$all = Options::all();
		foreach ( array( 'api_token', 'signing_key', 'webhook_secret' ) as $secret ) {
			unset( $all[ $secret ] );
		}

		$token = Options::get_api_token();
		$key   = Options::get_signing_key();

		return array_merge(
			$all,
			array(
				'account_id'                  => Options::get_account_id(),
				'api_token_set'               => '' !== $token,
				'api_token_hint'              => strlen( $token ) > 8 ? '••••' . substr( $token, -4 ) : '',
				'api_token_from_constant'     => Options::api_token_from_constant(),
				'account_id_from_constant'    => Options::account_id_from_constant(),
				'signing_key_id'              => $key['id'],
				'can_sign'                    => Status::can_sign(),
				'openssl_available'           => function_exists( 'openssl_sign' ),
				'webhook_url'                 => self::webhook_url(),
				'webhook_secret_set'          => '' !== Options::get_webhook_secret(),
				'has_credentials'             => Status::has_credentials(),
				'is_configured'               => Status::is_configured(),
				'customer_host'               => Utils::customer_host(),
				'captions_language_effective' => Options::get_captions_language(),
				// Progress of pushing a site-wide privacy change to existing videos.
				'privacy_reconcile'           => Attachment_Sync::privacy_reconcile_state(),
			)
		);
	}

	/**
	 * Public URL Cloudflare should POST webhooks to.
	 *
	 * @return string
	 */
	public static function webhook_url(): string {
		/**
		 * Filters the webhook notification URL registered with Cloudflare.
		 *
		 * @param string $url URL.
		 */
		return (string) apply_filters( 'vbfc_webhook_url', rest_url( 'vbfc/v1/webhook' ) );
	}

	/**
	 * GET /settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_settings( $request ) {
		unset( $request );
		return rest_ensure_response( self::settings_response() );
	}

	/**
	 * POST /settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function update_settings( $request ) {
		$editable = array_diff( array_keys( Options::defaults() ), self::INTERNAL_KEYS );
		$values   = array();

		foreach ( $editable as $key ) {
			if ( $request->has_param( $key ) ) {
				$values[ $key ] = $request->get_param( $key );
			}
		}

		if ( Options::account_id_from_constant() ) {
			unset( $values['account_id'] );
		}

		$old_account = Options::get_account_id();
		$old_token   = Options::get_api_token();

		$account_changed = false;
		if ( array_key_exists( 'account_id', $values ) ) {
			$values['account_id'] = Options::sanitize_account_id( $values['account_id'] );
			$account_changed      = $values['account_id'] !== $old_account;
		}

		$token_changed = false;
		if ( $request->has_param( 'api_token' ) && ! Options::api_token_from_constant() ) {
			$token = $request->get_param( 'api_token' );
			if ( is_string( $token ) && '' !== trim( $token ) ) {
				Options::set_api_token( $token );
				$token_changed = Options::get_api_token() !== $old_token;
			}
		}

		if ( $account_changed ) {
			// A different account invalidates the detected customer code, the
			// signing key and the webhook registration of the previous account.
			if ( ! array_key_exists( 'customer_code', $values ) ) {
				$values['customer_code'] = '';
			}
			if ( '' !== $old_account ) {
				Options::set_signing_key( '', '' );
				Options::set_webhook_secret( '' );
				$values['webhook_registered'] = false;
			}
		}

		Options::update( $values );

		if ( $account_changed || $token_changed ) {
			Plugin::instance()->reset_client();
			delete_transient( self::STORAGE_TRANSIENT );
			if ( Status::has_credentials() ) {
				Status::verify_connection();
			} else {
				Options::update( array( 'connection' => Options::default_connection() ) );
			}
		}

		return rest_ensure_response( self::settings_response() );
	}

	/**
	 * POST /settings/verify.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function verify( $request ) {
		unset( $request );
		$connection = Status::verify_connection();

		$response                  = $connection;
		$response['is_configured'] = Status::is_configured();
		$response['customer_code'] = Options::get_customer_code();
		$response['customer_host'] = Utils::customer_host();

		return rest_ensure_response( $response );
	}

	/**
	 * POST /settings/signing-key — create (or rotate) the Stream signing key.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_signing_key( $request ) {
		$not_configured = $this->require_credentials();
		if ( $not_configured ) {
			return $not_configured;
		}

		$client   = Plugin::instance()->client();
		$previous = Options::get_signing_key();

		try {
			$key = $client->create_signing_key();
		} catch ( Api_Exception $e ) {
			return $e->to_wp_error();
		}

		Options::set_signing_key( (string) $key['id'], (string) $key['pem'] );

		if ( $request->get_param( 'revoke_previous' ) && '' !== $previous['id'] && $previous['id'] !== $key['id'] ) {
			try {
				$client->delete_signing_key( $previous['id'] );
			} catch ( Api_Exception $e ) {
				// Revocation is best-effort; the new key is already active.
				unset( $e );
			}
		}

		$stored = Options::get_signing_key();

		return rest_ensure_response(
			array(
				'signing_key_id' => $stored['id'],
				'can_sign'       => Status::can_sign(),
			)
		);
	}

	/**
	 * POST /settings/webhook — register this site's webhook with Cloudflare.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function register_webhook( $request ) {
		unset( $request );
		$not_configured = $this->require_credentials();
		if ( $not_configured ) {
			return $not_configured;
		}

		$client = Plugin::instance()->client();
		$url    = self::webhook_url();

		$previous_url = '';
		try {
			$current      = $client->get_webhook();
			$previous_url = isset( $current['notificationUrl'] ) ? (string) $current['notificationUrl'] : '';
		} catch ( Api_Exception $e ) {
			unset( $e ); // No webhook yet.
		}

		try {
			$result = $client->set_webhook( $url );
			$secret = isset( $result['secret'] ) ? (string) $result['secret'] : '';
			if ( '' === $secret ) {
				$fetched = $client->get_webhook();
				$secret  = isset( $fetched['secret'] ) ? (string) $fetched['secret'] : '';
			}
		} catch ( Api_Exception $e ) {
			return $e->to_wp_error();
		}

		if ( '' === $secret ) {
			return new \WP_Error(
				'vbfc_webhook_no_secret',
				__( 'Cloudflare did not return a webhook signing secret.', 'video-block-for-cloudflare' ),
				array( 'status' => 502 )
			);
		}

		Options::set_webhook_secret( $secret );
		Options::update( array( 'webhook_registered' => true ) );

		$response = array(
			'webhook_url'        => $url,
			'webhook_registered' => true,
		);
		if ( '' !== $previous_url && $previous_url !== $url ) {
			$response['previous_url'] = esc_url_raw( $previous_url );
		}

		return rest_ensure_response( $response );
	}

	/**
	 * DELETE /settings/webhook — unregister. The remote webhook is only removed
	 * when it still points at this site (one webhook per account).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function unregister_webhook( $request ) {
		unset( $request );
		$url            = self::webhook_url();
		$remote_deleted = false;

		if ( Status::has_credentials() ) {
			$client = Plugin::instance()->client();
			try {
				$current = $client->get_webhook();
				$remote  = isset( $current['notificationUrl'] ) ? (string) $current['notificationUrl'] : '';
				if ( '' !== $remote && untrailingslashit( $remote ) === untrailingslashit( $url ) ) {
					$remote_deleted = $client->delete_webhook();
				}
			} catch ( Api_Exception $e ) {
				if ( 404 !== $e->get_status() ) {
					return $e->to_wp_error();
				}
			}
		}

		Options::set_webhook_secret( '' );
		Options::update( array( 'webhook_registered' => false ) );

		return rest_ensure_response(
			array(
				'webhook_url'        => $url,
				'webhook_registered' => false,
				'remote_deleted'     => $remote_deleted,
			)
		);
	}

	/**
	 * GET /settings/storage — storage usage (cached 15 minutes).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_storage( $request ) {
		$not_configured = $this->require_credentials();
		if ( $not_configured ) {
			return $not_configured;
		}

		$cached = $request->get_param( 'refresh' ) ? false : get_transient( self::STORAGE_TRANSIENT );
		if ( is_array( $cached ) ) {
			return rest_ensure_response( $cached );
		}

		try {
			$usage = Plugin::instance()->client()->storage_usage();
		} catch ( Api_Exception $e ) {
			return $e->to_wp_error();
		}

		$data = array(
			'totalStorageMinutes'      => isset( $usage['totalStorageMinutes'] ) ? (float) $usage['totalStorageMinutes'] : 0.0,
			'totalStorageMinutesLimit' => isset( $usage['totalStorageMinutesLimit'] ) ? (int) $usage['totalStorageMinutesLimit'] : 0,
			'videoCount'               => isset( $usage['videoCount'] ) ? (int) $usage['videoCount'] : 0,
			'creator'                  => isset( $usage['creator'] ) && is_string( $usage['creator'] ) ? $usage['creator'] : '',
			'fetched_at'               => time(),
		);

		set_transient( self::STORAGE_TRANSIENT, $data, 15 * MINUTE_IN_SECONDS );

		return rest_ensure_response( $data );
	}

	/**
	 * Error when credentials are missing.
	 *
	 * @return \WP_Error|null
	 */
	protected function require_credentials(): ?\WP_Error {
		if ( Status::has_credentials() ) {
			return null;
		}
		return new \WP_Error(
			'vbfc_not_configured',
			__( 'Cloudflare Stream is not configured. Add your account ID and API token first.', 'video-block-for-cloudflare' ),
			array( 'status' => 400 )
		);
	}
}
