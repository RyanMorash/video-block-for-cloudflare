<?php
/**
 * Connection / configuration status.
 *
 * Replaces VideoPress' Jetpack module + connection checks with Cloudflare
 * credential checks and a cached connection verification.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

use VideoBlockForCloudflare\Api\Api_Exception;
use VideoBlockForCloudflare\Api\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Configuration status helpers.
 */
final class Status {

	/**
	 * Whether an account ID and API token are available.
	 *
	 * @return bool
	 */
	public static function has_credentials(): bool {
		return '' !== Options::get_account_id() && '' !== Options::get_api_token();
	}

	/**
	 * Whether the plugin is fully usable: credentials present, last
	 * verification succeeded, and the customer code is known.
	 *
	 * A brand-new Stream account has no videos to read the customer code from;
	 * in that case a verified connection is enough (delivery falls back to
	 * videodelivery.net until the code is detected after the first upload).
	 *
	 * @return bool
	 */
	public static function is_configured(): bool {
		if ( ! self::has_credentials() ) {
			return false;
		}
		$connection = (array) Options::get( 'connection', array() );
		if ( empty( $connection['ok'] ) ) {
			return false;
		}
		$configured = '' !== Options::get_customer_code() || ! empty( $connection['empty_account'] );

		/**
		 * Filters whether the plugin is considered configured.
		 *
		 * @param bool $configured Configured.
		 */
		return (bool) apply_filters( 'vbfc_is_configured', $configured );
	}

	/**
	 * Whether private playback tokens can be signed.
	 *
	 * @return bool
	 */
	public static function can_sign(): bool {
		$signer = new Token_Signer();
		return $signer->can_sign();
	}

	/**
	 * Check the connection by listing one video, auto-detect the customer
	 * code, and store the result in the `connection` setting.
	 *
	 * @param Client|null $client Optional client (defaults to the plugin client).
	 * @return array Connection array ( ok, checked_at, error, empty_account ).
	 */
	public static function verify_connection( ?Client $client = null ): array {
		$connection = Options::default_connection();

		$connection['checked_at'] = time();

		if ( ! self::has_credentials() ) {
			$connection['error'] = __( 'Enter your Cloudflare account ID and API token.', 'video-block-for-cloudflare' );
			Options::update( array( 'connection' => $connection ) );
			return Options::get( 'connection' );
		}

		if ( null === $client ) {
			$client = Plugin::instance()->client();
		}

		$updates = array();

		try {
			$list   = $client->list_videos( array( 'limit' => 1 ) );
			$videos = isset( $list['videos'] ) && is_array( $list['videos'] ) ? $list['videos'] : array();

			$connection['ok']            = true;
			$connection['empty_account'] = empty( $videos );

			foreach ( $videos as $video ) {
				$code = is_array( $video ) ? self::detect_customer_code( $video ) : '';
				if ( '' !== $code ) {
					$updates['customer_code'] = $code;
					break;
				}
			}
		} catch ( Api_Exception $e ) {
			$connection['ok']    = false;
			$connection['error'] = self::describe_error( $e );
		}

		$updates['connection'] = $connection;
		Options::update( $updates );

		/**
		 * Fires after the Cloudflare connection was verified.
		 *
		 * @param array $connection Connection result.
		 */
		do_action( 'vbfc_connection_verified', Options::get( 'connection' ) );

		return Options::get( 'connection' );
	}

	/**
	 * Detect the customer subdomain code from a Cloudflare video object:
	 * `customerCode`, or the host of playback.hls / playback.dash / thumbnail / preview.
	 *
	 * @param array $video Video object.
	 * @return string Code or ''.
	 */
	public static function detect_customer_code( array $video ): string {
		if ( ! empty( $video['customerCode'] ) && is_string( $video['customerCode'] ) ) {
			$code = Options::sanitize_customer_code( $video['customerCode'] );
			if ( '' !== $code ) {
				return $code;
			}
		}

		$candidates = array();
		if ( isset( $video['playback'] ) && is_array( $video['playback'] ) ) {
			$candidates[] = $video['playback']['hls'] ?? '';
			$candidates[] = $video['playback']['dash'] ?? '';
		}
		$candidates[] = $video['thumbnail'] ?? '';
		$candidates[] = $video['preview'] ?? '';

		foreach ( $candidates as $url ) {
			if ( is_string( $url ) && preg_match( '#^https?://customer-([a-z0-9]+)\.cloudflarestream\.com/#i', $url, $m ) ) {
				return strtolower( $m[1] );
			}
		}

		return '';
	}

	/**
	 * Store the customer code from a video object when none is known yet.
	 *
	 * @param array $video Video object.
	 * @return bool Whether the code was stored.
	 */
	public static function maybe_store_customer_code( array $video ): bool {
		if ( '' !== Options::get_customer_code() ) {
			return false;
		}
		$code = self::detect_customer_code( $video );
		if ( '' === $code ) {
			return false;
		}
		$connection                  = (array) Options::get( 'connection', array() );
		$connection['empty_account'] = false;
		Options::update(
			array(
				'customer_code' => $code,
				'connection'    => $connection,
			)
		);
		return true;
	}

	/**
	 * Friendly message for a connection error.
	 *
	 * @param Api_Exception $e Exception.
	 * @return string
	 */
	public static function describe_error( Api_Exception $e ): string {
		switch ( $e->get_status() ) {
			case 0:
				return $e->getMessage();
			case 400:
			case 404:
				return sprintf(
					/* translators: %s: Cloudflare error message. */
					__( 'Cloudflare could not find Stream for this account ID. Check the account ID. (%s)', 'video-block-for-cloudflare' ),
					$e->getMessage()
				);
			case 401:
				return sprintf(
					/* translators: %s: Cloudflare error message. */
					__( 'Cloudflare rejected the API token. Check that it is correct and active. (%s)', 'video-block-for-cloudflare' ),
					$e->getMessage()
				);
			case 403:
				return sprintf(
					/* translators: %s: Cloudflare error message. */
					__( 'The API token is not allowed to use Stream on this account. It needs the "Account › Stream › Edit" permission. (%s)', 'video-block-for-cloudflare' ),
					$e->getMessage()
				);
			case 429:
				return __( 'Cloudflare is rate limiting requests. Try again in a few minutes.', 'video-block-for-cloudflare' );
		}
		return $e->getMessage();
	}
}
