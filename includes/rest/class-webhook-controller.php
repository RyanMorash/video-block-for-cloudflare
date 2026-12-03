<?php
/**
 * REST: Cloudflare Stream webhook receiver (HMAC verified).
 *
 * Replaces VideoPress' WPCOM XML-RPC "transcode finished" callbacks.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare\Rest;

use VideoBlockForCloudflare\Attachment;
use VideoBlockForCloudflare\Attachment_Sync;
use VideoBlockForCloudflare\Options;
use VideoBlockForCloudflare\Utils;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `vbfc/v1/webhook` route.
 */
final class Webhook_Controller {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	const NAMESPACE = 'vbfc/v1';

	/**
	 * Register hooks.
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
			self::NAMESPACE,
			'/webhook',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'receive' ),
					'permission_callback' => array( $this, 'verify_request' ),
				),
			)
		);
	}

	/**
	 * Verify the `Webhook-Signature` header.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function verify_request( WP_REST_Request $request ) {
		return self::verify_signature(
			(string) $request->get_header( 'webhook_signature' ),
			(string) $request->get_body(),
			Options::get_webhook_secret()
		);
	}

	/**
	 * Verify a Cloudflare Stream webhook signature.
	 *
	 * @param string   $header Header value `time=…,sig1=…`.
	 * @param string   $body   Raw request body.
	 * @param string   $secret Webhook secret.
	 * @param int|null $now    Current time (for tests).
	 * @return true|WP_Error
	 */
	public static function verify_signature( string $header, string $body, string $secret, ?int $now = null ) {
		$unauthorized = static function ( $code, $message ) {
			return new WP_Error( $code, $message, array( 'status' => 401 ) );
		};

		if ( '' === $secret ) {
			return $unauthorized( 'vbfc_webhook_not_configured', __( 'Webhook secret is not configured.', 'video-block-for-cloudflare' ) );
		}
		if ( '' === $header ) {
			return $unauthorized( 'vbfc_webhook_signature_missing', __( 'Missing webhook signature.', 'video-block-for-cloudflare' ) );
		}

		$time = '';
		$sigs = array();
		foreach ( explode( ',', $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			$key = strtolower( trim( $kv[0] ) );
			$val = trim( $kv[1] );
			if ( 'time' === $key ) {
				$time = $val;
			} elseif ( 'sig1' === $key ) {
				$sigs[] = strtolower( $val );
			}
		}

		if ( '' === $time || ! ctype_digit( $time ) || ! $sigs ) {
			return $unauthorized( 'vbfc_webhook_signature_invalid', __( 'Malformed webhook signature.', 'video-block-for-cloudflare' ) );
		}

		/**
		 * Filters the allowed webhook clock skew in seconds.
		 *
		 * @param int $tolerance Default 300.
		 */
		$tolerance = (int) apply_filters( 'vbfc_webhook_tolerance', 300 );
		$now       = null === $now ? time() : $now;
		if ( $tolerance > 0 && abs( $now - (int) $time ) > $tolerance ) {
			return $unauthorized( 'vbfc_webhook_signature_expired', __( 'Webhook signature has expired.', 'video-block-for-cloudflare' ) );
		}

		$expected = hash_hmac( 'sha256', $time . '.' . $body, $secret );
		foreach ( $sigs as $sig ) {
			if ( hash_equals( $expected, $sig ) ) {
				return true;
			}
		}

		return $unauthorized( 'vbfc_webhook_signature_invalid', __( 'Invalid webhook signature.', 'video-block-for-cloudflare' ) );
	}

	/**
	 * POST /webhook.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function receive( WP_REST_Request $request ) {
		$video = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $video ) ) {
			return new WP_Error( 'vbfc_webhook_payload', __( 'Invalid webhook payload.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}

		$uid = Utils::sanitize_uid( (string) ( $video['uid'] ?? '' ) );
		if ( '' === $uid ) {
			return new WP_Error( 'vbfc_webhook_payload', __( 'Webhook payload has no video id.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}

		$id = Attachment::find_by_uid( $uid );
		if ( ! $id ) {
			$site = isset( $video['meta']['wp_site'] ) && is_string( $video['meta']['wp_site'] ) ? $video['meta']['wp_site'] : '';
			if ( '' !== $site && self::same_site( $site, home_url() ) ) {
				$id = Attachment::create_for_uid(
					$uid,
					$video,
					array(
						'author' => 0,
						'status' => isset( $video['status']['state'] ) ? (string) $video['status']['state'] : 'queued',
					)
				);
			}
			if ( ! $id ) {
				// Another site on the same account (one webhook per account): acknowledge.
				return rest_ensure_response(
					array(
						'ok'      => true,
						'ignored' => true,
					)
				);
			}
			// create_for_uid() already applied the payload.
		} else {
			Attachment::apply_remote( $id, $video );
		}

		// apply_remote() calls Attachment_Sync::on_ready() on the first transition to ready;
		// on_ready() is idempotent per uid, so this guarantees it ran for ready videos.
		if ( 'ready' === ( $video['status']['state'] ?? '' ) ) {
			Attachment_Sync::on_ready( $id );
		}

		/**
		 * Fires after a verified Stream webhook was processed.
		 *
		 * @param int   $id    Attachment id.
		 * @param array $video Cloudflare video object.
		 */
		do_action( 'vbfc_webhook_received', $id, $video );

		return rest_ensure_response(
			array(
				'ok' => true,
				'id' => $id,
			)
		);
	}

	/**
	 * Whether two site URLs refer to the same site.
	 *
	 * @param string $a URL.
	 * @param string $b URL.
	 * @return bool
	 */
	private static function same_site( string $a, string $b ): bool {
		$normalize = static function ( $url ) {
			$url = strtolower( untrailingslashit( trim( $url ) ) );
			return preg_replace( '#^https?://(www\.)?#', '', $url );
		};
		return $normalize( $a ) === $normalize( $b );
	}
}
