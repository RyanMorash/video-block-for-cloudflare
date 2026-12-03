<?php
/**
 * Keeps WordPress attachments and Cloudflare Stream in sync.
 *
 * Delete sync, opt-in auto-promotion of new local videos, Heartbeat status
 * polling, WP-Cron polling fallback and "video became ready" side effects.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

use VideoBlockForCloudflare\Api\Api_Exception;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Attachment ↔ Stream synchronisation.
 */
final class Attachment_Sync {

	/**
	 * Poll cron hook.
	 *
	 * @var string
	 */
	const POLL_HOOK = 'vbfc_poll_processing';

	/**
	 * Promote cron hook.
	 *
	 * @var string
	 */
	const PROMOTE_HOOK = 'vbfc_promote_attachment';

	/**
	 * Daily cron hook.
	 *
	 * @var string
	 */
	const DAILY_HOOK = 'vbfc_daily';

	/**
	 * Languages Cloudflare can auto-generate captions for.
	 *
	 * @var string[]
	 */
	const GENERATABLE_LANGUAGES = array( 'cs', 'nl', 'en', 'fr', 'de', 'it', 'ja', 'ko', 'pl', 'pt', 'ru', 'es' );

	/**
	 * Attachments whose remote video was already handled during this request.
	 *
	 * @var array<int, bool>
	 */
	private static $remote_handled = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'pre_delete_attachment', array( $this, 'pre_delete_attachment' ), 10, 2 );
		add_action( 'delete_attachment', array( $this, 'delete_attachment' ), 10, 1 );
		add_action( 'deleted_post', array( $this, 'forget_deleted' ), 10, 1 );
		add_action( 'add_attachment', array( $this, 'add_attachment' ) );
		add_action( self::PROMOTE_HOOK, array( $this, 'run_promote' ) );
		add_action( self::POLL_HOOK, array( __CLASS__, 'poll_processing' ) );
		add_action( self::DAILY_HOOK, array( $this, 'daily' ) );
		add_filter( 'heartbeat_received', array( $this, 'heartbeat_received' ), 10, 2 );
		add_filter( 'heartbeat_settings', array( $this, 'heartbeat_settings' ) );
	}

	/**
	 * Delete the remote video before the attachment is deleted.
	 * Returning false here blocks the deletion (only when the
	 * `vbfc_block_delete_on_error` filter asks for it).
	 *
	 * @param bool|null $delete Whether to go forward with deletion.
	 * @param WP_Post   $post   Attachment.
	 * @return bool|null
	 */
	public function pre_delete_attachment( $delete, $post ) {
		if ( null !== $delete || ! $post instanceof WP_Post ) {
			return $delete;
		}
		$ok = self::delete_remote( (int) $post->ID );
		if ( ! $ok ) {
			/**
			 * Whether a failed remote delete should block deleting the attachment.
			 *
			 * @param bool $block         Default false.
			 * @param int  $attachment_id Attachment id.
			 */
			if ( apply_filters( 'vbfc_block_delete_on_error', false, (int) $post->ID ) ) {
				unset( self::$remote_handled[ (int) $post->ID ] );
				return false;
			}
		}
		return $delete;
	}

	/**
	 * Fallback: delete the remote video when the attachment is deleted.
	 *
	 * @param int $post_id Attachment id.
	 * @return void
	 */
	public function delete_attachment( $post_id ) {
		self::delete_remote( (int) $post_id );
	}

	/**
	 * Once a post is gone, forget that its remote delete was handled, so a
	 * later post that reuses the id (e.g. after a rolled-back transaction)
	 * is processed normally.
	 *
	 * @param int $post_id Deleted post id.
	 * @return void
	 */
	public function forget_deleted( $post_id ) {
		unset( self::$remote_handled[ (int) $post_id ] );
	}

	/**
	 * Delete the Stream video (and pre-trim original) of an attachment.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return bool False if a remote delete failed with a non-404 error.
	 */
	public static function delete_remote( int $attachment_id ): bool {
		if ( isset( self::$remote_handled[ $attachment_id ] ) ) {
			return true;
		}
		self::$remote_handled[ $attachment_id ] = true;

		if ( ! Options::get( 'delete_remote', true ) || ! Status::has_credentials() ) {
			return true;
		}

		$uids = array_filter(
			array(
				Attachment::get_uid( $attachment_id ),
				Utils::sanitize_uid( (string) get_post_meta( $attachment_id, '_vbfc_original_uid', true ) ),
			)
		);
		if ( ! $uids ) {
			return true;
		}

		$ok = true;
		foreach ( array_unique( $uids ) as $uid ) {
			// Never delete a video still referenced by another attachment.
			if ( Attachment::count_references( $uid, $attachment_id ) > 0 ) {
				continue;
			}
			try {
				Plugin::instance()->client()->delete_video( $uid );
			} catch ( Api_Exception $e ) {
				if ( 404 !== $e->get_status() ) {
					$ok = false;
					self::log( sprintf( 'Failed to delete Stream video %s for attachment %d: %s', $uid, $attachment_id, $e->getMessage() ) );
				}
			}
			wp_cache_delete( 'uid_' . $uid, Attachment::CACHE_GROUP );
		}

		return $ok;
	}

	/**
	 * Auto-promote new local video attachments when enabled.
	 *
	 * @param int $post_id Attachment id.
	 * @return void
	 */
	public function add_attachment( $post_id ) {
		$post_id = (int) $post_id;
		if ( ! Options::get( 'auto_upload', false ) || ! Status::has_credentials() ) {
			return;
		}
		if ( VBFC_MIME_TYPE === get_post_mime_type( $post_id ) || '' !== Attachment::get_uid( $post_id ) ) {
			return;
		}
		if ( ! wp_attachment_is( 'video', $post_id ) ) {
			return;
		}
		/**
		 * Whether a newly added local video should be auto-promoted.
		 *
		 * @param bool $promote       Default true.
		 * @param int  $attachment_id Attachment id.
		 */
		if ( ! apply_filters( 'vbfc_auto_promote_attachment', true, $post_id ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::PROMOTE_HOOK, array( $post_id ) ) ) {
			wp_schedule_single_event( time(), self::PROMOTE_HOOK, array( $post_id ) );
		}
	}

	/**
	 * Cron: promote one attachment.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return void
	 */
	public function run_promote( $attachment_id ) {
		$result = Uploader::promote( (int) $attachment_id );
		if ( is_wp_error( $result ) ) {
			self::log( sprintf( 'Auto-promote of attachment %d failed: %s', (int) $attachment_id, $result->get_error_message() ) );
		}
	}

	/**
	 * Cron: daily maintenance.
	 *
	 * @return void
	 */
	public function daily() {
		if ( Status::has_credentials() ) {
			Status::verify_connection();
		}
		if ( self::processing_ids( 1 ) ) {
			self::schedule_poll();
		}
	}

	/**
	 * Speed up Heartbeat on the media library while videos are processing.
	 *
	 * @param array $settings Heartbeat settings.
	 * @return array
	 */
	public function heartbeat_settings( $settings ) {
		global $pagenow;
		if ( is_admin() && 'upload.php' === $pagenow ) {
			$settings['minimalInterval'] = 5;
		}
		return $settings;
	}

	/**
	 * Heartbeat: report processing status for the requested attachments.
	 *
	 * @param array $response Heartbeat response.
	 * @param array $data     Heartbeat data.
	 * @return array
	 */
	public function heartbeat_received( $response, $data ) {
		if ( empty( $data['vbfc_processing'] ) || ! is_array( $data['vbfc_processing'] ) ) {
			return $response;
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			return $response;
		}

		$ids = array_slice( array_unique( array_filter( array_map( 'absint', $data['vbfc_processing'] ) ) ), 0, 20 );
		$out = array();
		foreach ( $ids as $id ) {
			if ( '' === Attachment::get_uid( $id ) || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			if ( Status::has_credentials() && Attachment::is_stale( $id, 10 ) ) {
				Attachment::sync( $id );
			}
			$out[ $id ] = Attachment::status_subset( $id );
		}

		$response['vbfc_processing'] = $out;
		return $response;
	}

	/**
	 * Schedule a processing poll if none is queued.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	public static function schedule_poll( int $delay = 60 ): void {
		if ( ! wp_next_scheduled( self::POLL_HOOK ) ) {
			wp_schedule_single_event( time() + max( 1, $delay ), self::POLL_HOOK );
		}
	}

	/**
	 * Ids of attachments still processing on Stream.
	 *
	 * @param int $limit Max ids.
	 * @return int[]
	 */
	public static function processing_ids( int $limit = 25 ): array {
		$ids = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'any',
				'posts_per_page'   => $limit,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'orderby'          => 'modified',
				'order'            => 'ASC',
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_vbfc_status',
						'value'   => Attachment::PROCESSING_STATES,
						'compare' => 'IN',
					),
				),
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Cron: sync up to 25 processing attachments, reschedule while any remain.
	 *
	 * @return void
	 */
	public static function poll_processing(): void {
		if ( ! Status::has_credentials() ) {
			return;
		}

		$ids        = self::processing_ids( 25 );
		$reschedule = false;
		foreach ( $ids as $id ) {
			// Touch the post's modified time ordering via synced_at so all get a turn.
			$result = Attachment::sync( $id );
			if ( is_wp_error( $result ) ) {
				continue;
			}
			if ( Attachment::is_processing( $id ) ) {
				$status = (string) get_post_meta( $id, '_vbfc_status', true );
				$age    = time() - (int) get_post_time( 'U', true, $id );
				// Abandoned uploads expire on Stream; stop polling them after two days.
				if ( 'pendingupload' === $status && $age > 2 * DAY_IN_SECONDS ) {
					update_post_meta( $id, '_vbfc_status', 'error' );
					update_post_meta( $id, '_vbfc_error', 'ERR_UPLOAD_EXPIRED' );
					continue;
				}
				$reschedule = true;
			}
		}

		if ( $reschedule || count( $ids ) >= 25 ) {
			self::schedule_poll( 60 );
		}
	}

	/**
	 * Side effects when a video first becomes ready.
	 *
	 * @param int $id Attachment id.
	 * @return void
	 */
	public static function on_ready( int $id ): void {
		$uid = Attachment::get_uid( $id );
		if ( '' === $uid ) {
			return;
		}
		// Run once per uid (a trim creates a new uid and runs it again).
		if ( get_post_meta( $id, '_vbfc_ready_uid', true ) === $uid ) {
			return;
		}
		update_post_meta( $id, '_vbfc_ready_uid', $uid );

		if ( Status::has_credentials() ) {
			$client = Plugin::instance()->client();

			// Auto-generated captions.
			if ( Options::get( 'auto_captions', false ) ) {
				$lang = self::captions_language();
				if ( in_array( $lang, self::GENERATABLE_LANGUAGES, true ) ) {
					$existing = get_post_meta( $id, '_vbfc_captions', true );
					$has_lang = false;
					foreach ( is_array( $existing ) ? $existing : array() as $caption ) {
						if ( isset( $caption['language'] ) && $caption['language'] === $lang ) {
							$has_lang = true;
							break;
						}
					}
					if ( ! $has_lang ) {
						try {
							$client->generate_caption( $uid, $lang );
							self::refresh_captions( $id );
						} catch ( Api_Exception $e ) {
							self::log( sprintf( 'Caption generation failed for %s: %s', $uid, $e->getMessage() ) );
						}
					}
				}
			}

			// Downloads.
			if ( get_post_meta( $id, '_vbfc_allow_download', true ) && ! Options::get( 'download_disabled', false ) ) {
				try {
					$downloads = $client->create_downloads( $uid );
					update_post_meta( $id, '_vbfc_download_url', self::download_url_from( $downloads, $uid ) );
				} catch ( Api_Exception $e ) {
					self::log( sprintf( 'Enabling downloads failed for %s: %s', $uid, $e->getMessage() ) );
				}
			}

			// Privacy mismatch.
			$desired = Attachment::is_private( $id );
			$current = (bool) get_post_meta( $id, '_vbfc_require_signed', true );
			if ( $desired !== $current ) {
				try {
					$client->update_video( $uid, array( 'requireSignedURLs' => $desired ) );
					update_post_meta( $id, '_vbfc_require_signed', $desired );
				} catch ( Api_Exception $e ) {
					self::log( sprintf( 'Privacy sync failed for %s: %s', $uid, $e->getMessage() ) );
				}
			}
		}

		// Chapters now that the duration is known.
		if ( class_exists( __NAMESPACE__ . '\\Chapters' ) ) {
			Chapters::update_for_attachment( $id );
		}

		/**
		 * Fires when a Stream video becomes ready to stream.
		 *
		 * @param int    $id  Attachment id.
		 * @param string $uid Stream UID.
		 */
		do_action( 'vbfc_video_ready', $id, $uid );
	}

	/**
	 * Refresh the cached captions list from Stream.
	 *
	 * @param int $id Attachment id.
	 * @return array Normalised captions.
	 */
	public static function refresh_captions( int $id ): array {
		$uid = Attachment::get_uid( $id );
		if ( '' === $uid || ! Status::has_credentials() ) {
			return array();
		}
		$list     = Plugin::instance()->client()->list_captions( $uid );
		$captions = self::normalize_captions( is_array( $list ) ? $list : array() );
		update_post_meta( $id, '_vbfc_captions', $captions );
		return $captions;
	}

	/**
	 * Normalise a Cloudflare captions list.
	 *
	 * @param array $list Raw list.
	 * @return array
	 */
	public static function normalize_captions( array $list ): array {
		$out = array();
		foreach ( $list as $item ) {
			if ( ! is_array( $item ) || empty( $item['language'] ) ) {
				continue;
			}
			$out[] = array(
				'language'  => sanitize_text_field( (string) $item['language'] ),
				'label'     => isset( $item['label'] ) ? sanitize_text_field( (string) $item['label'] ) : sanitize_text_field( (string) $item['language'] ),
				'generated' => ! empty( $item['generated'] ),
				'status'    => isset( $item['status'] ) ? sanitize_key( (string) $item['status'] ) : 'ready',
			);
		}
		return $out;
	}

	/**
	 * Language for auto-generated captions.
	 *
	 * @return string
	 */
	public static function captions_language(): string {
		$lang = method_exists( Options::class, 'get_captions_language' ) ? Options::get_captions_language() : (string) Options::get( 'captions_language', '' );
		if ( '' === $lang ) {
			$lang = substr( (string) get_locale(), 0, 2 );
		}
		return strtolower( substr( $lang, 0, 2 ) );
	}

	/**
	 * Extract the default MP4 URL from a downloads response.
	 *
	 * @param array  $downloads Downloads response.
	 * @param string $uid       Stream UID.
	 * @return string
	 */
	public static function download_url_from( $downloads, string $uid ): string {
		if ( is_array( $downloads ) && ! empty( $downloads['default']['url'] ) ) {
			return esc_url_raw( (string) $downloads['default']['url'] );
		}
		return Utils::download_url( $uid );
	}

	/**
	 * Debug logger.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public static function log( string $message ): void {
		/**
		 * Fires when the plugin logs a sync problem.
		 *
		 * @param string $message Message.
		 */
		do_action( 'vbfc_log', $message );
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( '[vbfc] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
