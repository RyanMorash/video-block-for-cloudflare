<?php
/**
 * REST: playback token endpoint for private videos.
 *
 * Replaces VideoPress' playback JWT endpoint. Tokens are self-signed RS256
 * JWTs (Token_Signer) and are never printed into cached page HTML.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare\Rest;

use VideoBlockForCloudflare\Access_Control;
use VideoBlockForCloudflare\Attachment;
use VideoBlockForCloudflare\Options;
use VideoBlockForCloudflare\Status;
use VideoBlockForCloudflare\Token_Signer;
use VideoBlockForCloudflare\Utils;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `vbfc/v1/token` route.
 */
final class Token_Controller {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	const NAMESPACE = 'vbfc/v1';

	/**
	 * Rate-limit window in seconds.
	 *
	 * @var int
	 */
	const RATE_WINDOW = 60;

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
			'/token',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'issue' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'uid'     => array(
							'type'     => 'string',
							'pattern'  => '^[a-fA-F0-9]{32}$',
							'required' => true,
						),
						'post_id' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
			)
		);
	}

	/**
	 * Client IP used for rate limiting.
	 *
	 * @return string
	 */
	private function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * Filters the client IP used to rate-limit token requests (e.g. behind a trusted proxy).
		 *
		 * @param string $ip Client IP.
		 */
		return (string) apply_filters( 'vbfc_client_ip', $ip );
	}

	/**
	 * Count this request against the per-IP limit.
	 *
	 * @return int Seconds to wait (0 = allowed).
	 */
	private function rate_limit(): int {
		if ( current_user_can( 'upload_files' ) ) {
			return 0;
		}
		/**
		 * Filters the number of token requests allowed per IP per minute.
		 *
		 * @param int $limit Default 60.
		 */
		$limit = (int) apply_filters( 'vbfc_token_rate_limit', 60 );
		if ( $limit <= 0 ) {
			return 0;
		}

		$key   = 'vbfc_rl_' . md5( $this->client_ip() );
		$now   = time();
		$entry = get_transient( $key );
		if ( ! is_array( $entry ) || ! isset( $entry['start'], $entry['count'] ) || ( $now - (int) $entry['start'] ) >= self::RATE_WINDOW ) {
			$entry = array(
				'start' => $now,
				'count' => 0,
			);
		}

		if ( (int) $entry['count'] >= $limit ) {
			return max( 1, self::RATE_WINDOW - ( $now - (int) $entry['start'] ) );
		}

		++$entry['count'];
		set_transient( $key, $entry, self::RATE_WINDOW );
		return 0;
	}

	/**
	 * POST /token.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function issue( WP_REST_Request $request ) {
		$wait = $this->rate_limit();
		if ( $wait > 0 ) {
			$response = new WP_REST_Response(
				array(
					'code'    => 'vbfc_rate_limited',
					'message' => __( 'Too many requests. Please try again shortly.', 'video-block-for-cloudflare' ),
					'data'    => array( 'status' => 429 ),
				),
				429
			);
			$response->header( 'Retry-After', (string) $wait );
			return $response;
		}

		$uid     = Utils::sanitize_uid( (string) $request['uid'] );
		$post_id = (int) $request['post_id'];
		if ( '' === $uid ) {
			return new WP_Error( 'vbfc_invalid_uid', __( 'Invalid video id.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}

		$id = Attachment::find_by_uid( $uid );
		if ( ! $id && ! current_user_can( 'manage_options' ) && ! Access_Control::is_embedded_for_post( $uid, $post_id ) ) {
			// Videos outside this site's library (the Cloudflare account can be
			// shared with other sites) may only be played when trusted content
			// the visitor can see embeds them, e.g. a remote playlist entry.
			// Otherwise only site administrators may preview them.
			return new WP_Error( 'vbfc_not_found', __( 'Video not found.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}

		if ( ! Access_Control::can_view_uid( $uid, $post_id ) ) {
			return new WP_Error( 'vbfc_forbidden', __( 'You are not allowed to view this video.', 'video-block-for-cloudflare' ), array( 'status' => 403 ) );
		}

		$needs_token  = $id ? Attachment::needs_token( $id ) : true;
		$poster_time  = $id ? Attachment::poster_time( $id ) : 0.0;
		$thumb_args   = $poster_time > 0 ? array( 'time' => $poster_time ) : array();
		$custom_image = '';
		if ( $id ) {
			$poster_id = (int) get_post_meta( $id, '_vbfc_poster_id', true );
			if ( $poster_id > 0 ) {
				$url          = wp_get_attachment_image_url( $poster_id, 'full' );
				$custom_image = $url ? $url : '';
			}
		}
		$downloadable = $id
			&& (bool) get_post_meta( $id, '_vbfc_allow_download', true )
			&& ! Options::get( 'download_disabled', false );

		if ( ! $needs_token ) {
			$response = rest_ensure_response(
				array(
					'token'     => '',
					'expires'   => 0,
					'hls'       => Utils::hls_url( $uid ),
					'dash'      => Utils::dash_url( $uid ),
					'poster'    => '' !== $custom_image ? $custom_image : Utils::thumbnail_url( $uid, $thumb_args ),
					'thumbnail' => Utils::thumbnail_url( $uid, $thumb_args ),
					'download'  => $downloadable ? Utils::download_url( $uid ) : null,
				)
			);
			$response->header( 'Cache-Control', 'no-store' );
			return $response;
		}

		if ( ! Status::can_sign() ) {
			return new WP_Error( 'vbfc_cannot_sign', __( 'Private playback is not available: no Cloudflare Stream signing key is configured.', 'video-block-for-cloudflare' ), array( 'status' => 503 ) );
		}

		$ttl = (int) Options::get( 'token_ttl', 3600 );
		$ttl = min( DAY_IN_SECONDS, max( 300, $ttl ) );

		try {
			$token = ( new Token_Signer() )->sign(
				$uid,
				array(
					'ttl'          => $ttl,
					'downloadable' => $downloadable,
				)
			);
		} catch ( \Exception $e ) {
			return new WP_Error( 'vbfc_cannot_sign', __( 'Could not sign a playback token.', 'video-block-for-cloudflare' ), array( 'status' => 500 ) );
		}
		if ( '' === (string) $token ) {
			return new WP_Error( 'vbfc_cannot_sign', __( 'Could not sign a playback token.', 'video-block-for-cloudflare' ), array( 'status' => 500 ) );
		}

		$expires   = Token_Signer::expires_of( $token );
		$thumbnail = Utils::thumbnail_url( $token, $thumb_args );
		$response  = rest_ensure_response(
			array(
				'token'     => $token,
				'expires'   => $expires > 0 ? $expires : time() + $ttl,
				'hls'       => Utils::hls_url( $token ),
				'dash'      => Utils::dash_url( $token ),
				'poster'    => '' !== $custom_image ? $custom_image : $thumbnail,
				'thumbnail' => $thumbnail,
				'download'  => $downloadable ? Utils::download_url( $token ) : null,
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
