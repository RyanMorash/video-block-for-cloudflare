<?php
/**
 * Server-side promotion of local video attachments to Cloudflare Stream.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

use VideoBlockForCloudflare\Api\Api_Exception;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Promote (copy / basic / server tus) and upload argument helpers.
 */
final class Uploader {

	/**
	 * Basic (multipart) upload limit.
	 *
	 * @var int
	 */
	const MAX_BASIC_BYTES = 209715200;

	/**
	 * Fallback maxDurationSeconds when neither the duration nor the size of a
	 * browser upload is known.
	 *
	 * @var int
	 */
	const MAX_DURATION_SECONDS = 21600;

	/**
	 * Largest maxDurationSeconds Cloudflare Stream accepts (10 hours).
	 *
	 * @var int
	 */
	const MAX_DURATION_LIMIT = 36000;

	/**
	 * Smallest reservation (10 minutes).
	 *
	 * @var int
	 */
	const MIN_DURATION_RESERVATION = 600;

	/**
	 * Lowest bitrate assumed when estimating a duration from a file size (bits/s).
	 *
	 * @var int
	 */
	const MIN_ESTIMATE_BITRATE = 200000;

	/**
	 * Mutex lifetime without a heartbeat. Server uploads refresh the lock after
	 * every chunk, so only a crashed upload ever lets it expire.
	 *
	 * @var int
	 */
	const LOCK_TTL = 600;

	/**
	 * Option name prefix of the promote mutex.
	 *
	 * @var string
	 */
	const LOCK_PREFIX = 'vbfc_lock_promote_';

	/**
	 * Promote a local video attachment to Cloudflare Stream (idempotent).
	 *
	 * @param int $attachment_id Attachment id.
	 * @return array|WP_Error Canonical video object.
	 */
	public static function promote( int $attachment_id ) {
		$post = get_post( $attachment_id );
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'vbfc_not_found', __( 'Attachment not found.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}

		if ( '' !== Attachment::get_uid( $attachment_id ) ) {
			return Attachment::to_rest( $attachment_id );
		}

		if ( 0 !== strpos( (string) $post->post_mime_type, 'video/' ) || VBFC_MIME_TYPE === $post->post_mime_type ) {
			return new WP_Error( 'vbfc_not_video', __( 'Only video attachments can be uploaded to Cloudflare Stream.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}

		if ( ! Status::has_credentials() ) {
			return new WP_Error( 'vbfc_not_configured', __( 'Cloudflare Stream is not configured.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}

		if ( ! self::acquire_lock( $attachment_id ) ) {
			return new WP_Error( 'vbfc_upload_in_progress', __( 'This video is already being uploaded to Cloudflare Stream.', 'video-block-for-cloudflare' ), array( 'status' => 409 ) );
		}

		$title                            = html_entity_decode( (string) $post->post_title, ENT_QUOTES, get_bloginfo( 'charset' ) );
		$args                             = self::upload_args(
			array(
				'privacy' => Attachment::get_privacy( $attachment_id ),
				'name'    => '' !== $title ? $title : wp_basename( (string) get_attached_file( $attachment_id ) ),
			)
		);
		$args['meta']['wp_attachment_id'] = (string) $attachment_id;

		$client = Plugin::instance()->client();
		$video  = array();
		$uid    = '';
		$method = '';

		// Keep the mutex alive while a long server-side tus upload runs.
		$heartbeat = static function () use ( $attachment_id ) {
			self::refresh_lock( $attachment_id );
		};
		add_action( 'vbfc_tus_progress', $heartbeat );

		try {
			$url  = wp_get_attachment_url( $attachment_id );
			$file = get_attached_file( $attachment_id );

			if ( $url && self::use_copy_upload( $attachment_id, $url ) ) {
				$method = 'copy';
				$video  = $client->copy_from_url( $url, $args );
				$uid    = isset( $video['uid'] ) ? (string) $video['uid'] : '';
			} else {
				if ( ! $file || ! is_readable( $file ) ) {
					self::release_lock( $attachment_id );
					return new WP_Error( 'vbfc_file_missing', __( 'The video file could not be read from the server.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
				}

				self::extend_time_limit();
				$size = (int) filesize( $file );

				// The client applies requireSignedURLs / allowedOrigins / creator / meta for both paths.
				if ( $size > 0 && $size <= self::MAX_BASIC_BYTES ) {
					$method = 'basic';
					$video  = $client->upload_file_basic( $file, $args );
					$uid    = isset( $video['uid'] ) ? (string) $video['uid'] : '';
				} else {
					$method = 'tus';
					$uid    = (string) $client->tus_upload_file( $file, $args );
				}
			}
		} catch ( Api_Exception $e ) {
			remove_action( 'vbfc_tus_progress', $heartbeat );
			self::release_lock( $attachment_id );
			return $e->to_wp_error();
		} catch ( \Exception $e ) {
			remove_action( 'vbfc_tus_progress', $heartbeat );
			self::release_lock( $attachment_id );
			return new WP_Error( 'vbfc_upload_failed', $e->getMessage(), array( 'status' => 500 ) );
		}
		remove_action( 'vbfc_tus_progress', $heartbeat );

		$uid = Utils::sanitize_uid( $uid );
		if ( '' === $uid ) {
			self::release_lock( $attachment_id );
			return new WP_Error( 'vbfc_upload_failed', __( 'Cloudflare Stream did not return a video id.', 'video-block-for-cloudflare' ), array( 'status' => 502 ) );
		}

		update_post_meta( $attachment_id, '_vbfc_uid', $uid );
		update_post_meta( $attachment_id, '_vbfc_status', 'copy' === $method ? 'downloading' : 'queued' );
		update_post_meta( $attachment_id, '_vbfc_pct', 0 );
		update_post_meta( $attachment_id, '_vbfc_ready', false );
		update_post_meta( $attachment_id, '_vbfc_duration', -1 );
		update_post_meta( $attachment_id, '_vbfc_require_signed', (bool) $args['requireSignedURLs'] );
		if ( ! metadata_exists( 'post', $attachment_id, '_vbfc_privacy' ) ) {
			update_post_meta( $attachment_id, '_vbfc_privacy', Privacy::SITE_DEFAULT );
		}
		if ( ! metadata_exists( 'post', $attachment_id, '_vbfc_display_embed' ) ) {
			update_post_meta( $attachment_id, '_vbfc_display_embed', true );
		}

		if ( $video ) {
			Attachment::apply_remote( $attachment_id, $video );
		}

		self::release_lock( $attachment_id );
		Attachment_Sync::schedule_poll( 30 );

		/**
		 * Fires after a local attachment was promoted to Cloudflare Stream.
		 *
		 * @param int    $attachment_id Attachment id.
		 * @param string $uid           Stream UID.
		 * @param string $method        copy|basic|tus.
		 */
		do_action( 'vbfc_attachment_promoted', $attachment_id, $uid, $method );

		return Attachment::to_rest( $attachment_id );
	}

	/**
	 * Upload arguments shared by every upload path.
	 *
	 * @param array $overrides privacy (int), name (string), or raw Cloudflare fields.
	 * @return array requireSignedURLs, allowedOrigins?, creator, meta.
	 */
	public static function upload_args( array $overrides = array() ): array {
		$privacy = isset( $overrides['privacy'] ) ? Privacy::sanitize( $overrides['privacy'] ) : Privacy::SITE_DEFAULT;
		$name    = isset( $overrides['name'] ) ? sanitize_text_field( (string) $overrides['name'] ) : '';
		unset( $overrides['privacy'], $overrides['name'] );

		$args = array(
			'requireSignedURLs' => Privacy::is_private( $privacy ),
			'creator'           => self::creator(),
			'meta'              => array(
				'wp_site' => home_url(),
			),
		);
		if ( '' !== $name ) {
			$args['meta']['name'] = $name;
		}

		$origins = self::site_allowed_origins();
		if ( $origins ) {
			$args['allowedOrigins'] = $origins;
		}

		if ( isset( $overrides['meta'] ) && is_array( $overrides['meta'] ) ) {
			$args['meta'] = array_merge( $args['meta'], $overrides['meta'] );
			unset( $overrides['meta'] );
		}
		$args = array_merge( $args, $overrides );

		/**
		 * Filters the arguments used when creating Stream uploads.
		 *
		 * @param array $args Upload args.
		 */
		return (array) apply_filters( 'vbfc_upload_args', $args );
	}

	/**
	 * Site-wide allowedOrigins when "restrict origins" is enabled.
	 *
	 * @return string[] Empty when unrestricted.
	 */
	public static function site_allowed_origins(): array {
		if ( ! Options::get( 'restrict_origins', false ) ) {
			return array();
		}
		return Utils::allowed_origins();
	}

	/**
	 * Sanitize a hostname (optionally `*.` wildcard and `:port`) for allowedOrigins.
	 *
	 * @param string $value Raw value (hostname or URL).
	 * @return string '' if invalid.
	 */
	public static function sanitize_origin( string $value ): string {
		return Options::sanitize_origin( $value );
	}

	/**
	 * Creator tag `wp-{blog_id}-{user_id}`.
	 *
	 * @return string
	 */
	public static function creator(): string {
		return substr( sprintf( 'wp-%d-%d', get_current_blog_id(), get_current_user_id() ), 0, 64 );
	}

	/**
	 * Whether Stream can fetch the attachment URL itself.
	 *
	 * @param int    $attachment_id Attachment id.
	 * @param string $url           Attachment URL.
	 * @return bool
	 */
	public static function use_copy_upload( int $attachment_id, string $url ): bool {
		$default = self::is_publicly_reachable( $url ) && self::is_publicly_reachable( home_url() );
		/**
		 * Whether to promote via Cloudflare's copy-from-URL instead of uploading the file.
		 *
		 * @param bool   $use           Default: true when the site looks publicly reachable.
		 * @param int    $attachment_id Attachment id.
		 * @param string $url           Attachment URL.
		 */
		return (bool) apply_filters( 'vbfc_use_copy_upload', $default, $attachment_id, $url );
	}

	/**
	 * Heuristic: is a URL reachable from the public internet?
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_publicly_reachable( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}
		$host = strtolower( trim( $host, '[]' ) );
		if ( 'localhost' === $host || ( false === strpos( $host, '.' ) && false === strpos( $host, ':' ) ) ) {
			return false;
		}
		foreach ( array( '.local', '.localhost', '.test', '.example', '.invalid', '.internal', '.lan', '.home.arpa' ) as $suffix ) {
			if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return false;
			}
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return (bool) filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		return true;
	}

	/**
	 * Seconds of video (maxDurationSeconds) to reserve for a browser upload.
	 *
	 * Stream deducts the reservation from the account's available storage
	 * until the upload completes or its link expires, so it is sized per
	 * upload: from the duration the browser read from the file (plus
	 * headroom), else estimated from the file size at a very low bitrate.
	 *
	 * @param int    $size     File size in bytes (0 if unknown).
	 * @param float  $duration Duration in seconds reported by the client (0 if unknown).
	 * @param string $context  'direct' or 'tus'.
	 * @return int
	 */
	public static function max_duration_for( int $size, float $duration = 0.0, string $context = 'direct' ): int {
		if ( $duration > 0 ) {
			$seconds = (int) ceil( $duration * 1.25 ) + 120;
		} elseif ( $size > 0 ) {
			$seconds = (int) ceil( $size * 8 / self::MIN_ESTIMATE_BITRATE );
		} else {
			$seconds = self::MAX_DURATION_SECONDS;
		}
		$seconds = max( self::MIN_DURATION_RESERVATION, min( self::MAX_DURATION_LIMIT, $seconds ) );

		/**
		 * Filters the maxDurationSeconds reserved for a browser upload.
		 *
		 * @param int    $seconds  Reservation (60–36000).
		 * @param int    $size     File size in bytes (0 if unknown).
		 * @param float  $duration Client-reported duration in seconds (0 if unknown).
		 * @param string $context  'direct' or 'tus'.
		 */
		$seconds = (int) apply_filters( 'vbfc_upload_max_duration', $seconds, $size, $duration, $context );
		return max( 60, min( self::MAX_DURATION_LIMIT, $seconds ) );
	}

	/**
	 * Take the promote mutex (atomic: INSERT IGNORE on the unique option name,
	 * the same technique as core's WP_Upgrader::create_lock()).
	 *
	 * @param int $attachment_id Attachment id.
	 * @return bool
	 */
	private static function acquire_lock( int $attachment_id ): bool {
		global $wpdb;
		$name = self::LOCK_PREFIX . $attachment_id;

		// Back-compat: a lock taken by an older version (post meta).
		$legacy = (int) get_post_meta( $attachment_id, '_vbfc_upload_lock', true );
		if ( $legacy && ( time() - $legacy ) < self::LOCK_TTL ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'no' ) /* LOCK */", $name, (string) time() ) );
		if ( ! $inserted ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$locked_at = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $name ) );
			if ( $locked_at && ( time() - $locked_at ) < self::LOCK_TTL ) {
				return false;
			}
			// Stale lock (a crashed upload): take it over atomically.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$taken = $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), $name, (string) $locked_at ) );
			if ( ! $taken ) {
				return false;
			}
		}
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		delete_post_meta( $attachment_id, '_vbfc_upload_lock' );
		return true;
	}

	/**
	 * Refresh the promote mutex while an upload is making progress.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return void
	 */
	private static function refresh_lock( int $attachment_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $wpdb->options, array( 'option_value' => (string) time() ), array( 'option_name' => self::LOCK_PREFIX . $attachment_id ) );
		wp_cache_delete( self::LOCK_PREFIX . $attachment_id, 'options' );
	}

	/**
	 * Release the promote mutex.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return void
	 */
	private static function release_lock( int $attachment_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK_PREFIX . $attachment_id ) );
		wp_cache_delete( self::LOCK_PREFIX . $attachment_id, 'options' );
		delete_post_meta( $attachment_id, '_vbfc_upload_lock' );
	}

	/**
	 * Allow long-running server uploads.
	 *
	 * @return void
	 */
	private static function extend_time_limit(): void {
		if ( function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}
}
