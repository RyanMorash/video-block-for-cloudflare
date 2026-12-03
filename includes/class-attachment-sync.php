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
	 * Retry hook for "video became ready" side effects that failed.
	 *
	 * @var string
	 */
	const RETRY_READY_HOOK = 'vbfc_retry_ready';

	/**
	 * Background job that pushes the effective privacy of "Site default"
	 * videos to Stream after the site-wide default changed.
	 *
	 * @var string
	 */
	const RECONCILE_HOOK = 'vbfc_reconcile_privacy';

	/**
	 * Option holding the privacy reconcile job state.
	 *
	 * @var string
	 */
	const RECONCILE_OPTION = 'vbfc_privacy_reconcile';

	/**
	 * Attachments handled per reconcile batch.
	 *
	 * @var int
	 */
	const RECONCILE_BATCH = 25;

	/**
	 * Maximum attempts for on_ready() side effects.
	 *
	 * @var int
	 */
	const MAX_READY_ATTEMPTS = 5;

	/**
	 * Option-name prefix of the on_ready() mutex (one row per attachment; the
	 * `vbfc_lock_` prefix is cleaned up on uninstall).
	 *
	 * @var string
	 */
	const READY_LOCK_PREFIX = 'vbfc_lock_ready_';

	/**
	 * Seconds after which an on_ready() mutex is considered abandoned (its
	 * holder crashed or timed out) and may be taken over.
	 *
	 * @var int
	 */
	const READY_LOCK_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Stop polling videos that stay in a processing state this long.
	 *
	 * @var int
	 */
	const PROCESSING_TIMEOUT = 2 * DAY_IN_SECONDS;

	/**
	 * Stop refreshing captions that stay "in progress" this long.
	 *
	 * @var int
	 */
	const CAPTIONS_TIMEOUT = DAY_IN_SECONDS;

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
		add_action( self::RETRY_READY_HOOK, array( __CLASS__, 'retry_ready' ) );

		// The site-wide default privacy changed: push it to existing videos.
		add_action( 'update_option_' . Options::OPTION, array( __CLASS__, 'settings_option_updated' ), 10, 2 );
		add_action( 'add_option_' . Options::OPTION, array( __CLASS__, 'settings_option_added' ), 10, 2 );
		add_action( 'update_option_blog_public', array( __CLASS__, 'blog_public_updated' ), 10, 2 );
		add_action( self::RECONCILE_HOOK, array( __CLASS__, 'reconcile_privacy' ) );
	}

	/**
	 * Whether stored settings make "Site default" private.
	 *
	 * @param mixed $settings Raw settings option.
	 * @return bool
	 */
	private static function settings_private( $settings ): bool {
		return is_array( $settings ) && ! empty( $settings['private_for_site'] );
	}

	/**
	 * `private_for_site` changed.
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $value     New settings.
	 * @return void
	 */
	public static function settings_option_updated( $old_value, $value ): void {
		if ( self::settings_private( $old_value ) !== self::settings_private( $value ) ) {
			self::schedule_privacy_reconcile();
		}
	}

	/**
	 * Settings created with `private_for_site` on.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Settings.
	 * @return void
	 */
	public static function settings_option_added( $option, $value ): void {
		unset( $option );
		if ( self::settings_private( $value ) ) {
			self::schedule_privacy_reconcile();
		}
	}

	/**
	 * The site became private (blog_public = -1) or public again.
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     New value.
	 * @return void
	 */
	public static function blog_public_updated( $old_value, $value ): void {
		if ( ( '-1' === (string) $old_value ) !== ( '-1' === (string) $value ) ) {
			self::schedule_privacy_reconcile();
		}
	}

	/**
	 * Start (or restart) the privacy reconcile job.
	 *
	 * @return void
	 */
	public static function schedule_privacy_reconcile(): void {
		update_option(
			self::RECONCILE_OPTION,
			array(
				'running'  => true,
				'page'     => 1,
				'started'  => time(),
				'finished' => 0,
				'updated'  => 0,
				'failed'   => 0,
			),
			false
		);
		wp_clear_scheduled_hook( self::RECONCILE_HOOK );
		wp_schedule_single_event( time() + 5, self::RECONCILE_HOOK );
	}

	/**
	 * Privacy reconcile job state (for the settings screen).
	 *
	 * @return array{running: bool, page: int, started: int, finished: int, updated: int, failed: int}
	 */
	public static function privacy_reconcile_state(): array {
		$state = get_option( self::RECONCILE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'running'  => ! empty( $state['running'] ),
			'page'     => max( 1, (int) ( $state['page'] ?? 1 ) ),
			'started'  => (int) ( $state['started'] ?? 0 ),
			'finished' => (int) ( $state['finished'] ?? 0 ),
			'updated'  => (int) ( $state['updated'] ?? 0 ),
			'failed'   => (int) ( $state['failed'] ?? 0 ),
		);
	}

	/**
	 * Cron: push requireSignedURLs to one batch of "Site default" videos whose
	 * Stream setting no longer matches the site-wide default, then reschedule.
	 *
	 * @return void
	 */
	public static function reconcile_privacy(): void {
		$state = self::privacy_reconcile_state();
		if ( ! $state['running'] ) {
			return;
		}
		if ( ! Status::has_credentials() ) {
			$state['running']  = false;
			$state['finished'] = time();
			update_option( self::RECONCILE_OPTION, $state, false );
			return;
		}

		$args = Attachment::apply_query_filters(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'any',
				'posts_per_page'   => self::RECONCILE_BATCH,
				'paged'            => $state['page'],
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'orderby'          => 'ID',
				'order'            => 'ASC',
			),
			array(
				'vbfc_only'    => 1,
				'vbfc_privacy' => Privacy::SITE_DEFAULT,
			)
		);
		$ids  = array_map( 'intval', get_posts( $args ) );

		foreach ( $ids as $id ) {
			$result = self::reconcile_privacy_for( $id );
			if ( is_wp_error( $result ) ) {
				$data  = (array) $result->get_error_data();
				$retry = (int) ( $data['retry_after'] ?? 0 );
				if ( 429 === (int) ( $data['status'] ?? 0 ) || $retry > 0 ) {
					// Rate limited: retry this page later.
					update_option( self::RECONCILE_OPTION, $state, false );
					wp_schedule_single_event( time() + max( 60, $retry ), self::RECONCILE_HOOK );
					return;
				}
				++$state['failed'];
			} elseif ( true === $result ) {
				++$state['updated'];
			}
		}

		if ( count( $ids ) >= self::RECONCILE_BATCH ) {
			++$state['page'];
			update_option( self::RECONCILE_OPTION, $state, false );
			wp_schedule_single_event( time() + 10, self::RECONCILE_HOOK );
			return;
		}

		$state['running']  = false;
		$state['finished'] = time();
		update_option( self::RECONCILE_OPTION, $state, false );
	}

	/**
	 * Push the effective privacy of one attachment to Stream when it differs.
	 *
	 * @param int $id Attachment id.
	 * @return bool|\WP_Error True when Stream was updated, false when nothing to do.
	 */
	public static function reconcile_privacy_for( int $id ) {
		$uid = Attachment::get_uid( $id );
		if ( '' === $uid ) {
			return false;
		}
		$desired = Attachment::is_private( $id );
		$current = (bool) get_post_meta( $id, '_vbfc_require_signed', true );
		if ( $desired === $current ) {
			return false;
		}
		try {
			Plugin::instance()->client()->update_video( $uid, array( 'requireSignedURLs' => $desired ) );
		} catch ( Api_Exception $e ) {
			self::log( sprintf( 'Privacy sync failed for %s: %s', $uid, $e->getMessage() ) );
			return $e->to_wp_error();
		}
		update_post_meta( $id, '_vbfc_require_signed', $desired );
		return true;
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
		if ( self::processing_ids( 1 ) || self::captions_pending_ids( 1 ) ) {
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
	 * Ids of attachments still processing on Stream, least recently synced
	 * first so every attachment gets a turn.
	 *
	 * @param int $limit Max ids.
	 * @return int[]
	 */
	public static function processing_ids( int $limit = 25 ): array {
		$base = array(
			'post_type'        => 'attachment',
			'post_status'      => 'any',
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => true,
		);

		$status = array(
			'key'     => '_vbfc_status',
			'value'   => Attachment::PROCESSING_STATES,
			'compare' => 'IN',
		);

		// Never synced yet.
		$ids = get_posts(
			array_merge(
				$base,
				array(
					'posts_per_page' => $limit,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						'relation' => 'AND',
						$status,
						array(
							'key'     => '_vbfc_synced_at',
							'compare' => 'NOT EXISTS',
						),
					),
				)
			)
		);

		if ( count( $ids ) < $limit ) {
			$more = get_posts(
				array_merge(
					$base,
					array(
						'posts_per_page' => $limit - count( $ids ),
						'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
							'relation'  => 'AND',
							$status,
							'synced_at' => array(
								'key'     => '_vbfc_synced_at',
								'compare' => 'EXISTS',
								'type'    => 'NUMERIC',
							),
						),
						'orderby'        => array(
							'synced_at' => 'ASC',
							'ID'        => 'ASC',
						),
					)
				)
			);
			$ids  = array_merge( $ids, $more );
		}

		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Ids of attachments whose cached captions are still being generated.
	 *
	 * @param int $limit Max ids.
	 * @return int[]
	 */
	public static function captions_pending_ids( int $limit = 10 ): array {
		$ids = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'any',
				'posts_per_page'   => $limit,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'meta_key'         => '_vbfc_captions_pending', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare'     => 'EXISTS',
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Cron: sync up to 25 processing attachments (and refresh captions that
	 * are still being generated); reschedule while work remains, backing off
	 * when Cloudflare keeps failing.
	 *
	 * @return void
	 */
	public static function poll_processing(): void {
		if ( ! Status::has_credentials() ) {
			delete_option( 'vbfc_poll_backoff' );
			return;
		}

		$ids         = self::processing_ids( 25 );
		$reschedule  = false;
		$successes   = 0;
		$retry_after = 0;
		$now         = time();

		foreach ( $ids as $id ) {
			$uid    = Attachment::get_uid( $id );
			$result = Attachment::sync( $id );
			if ( is_wp_error( $result ) ) {
				// Move it to the back of the queue so others get a turn.
				update_post_meta( $id, '_vbfc_synced_at', $now );
				$data        = (array) $result->get_error_data();
				$retry_after = max( $retry_after, (int) ( $data['retry_after'] ?? 0 ) );
				if ( Attachment::is_processing( $id ) ) {
					$reschedule = true;
				}
				continue;
			}
			++$successes;

			if ( ! Attachment::is_processing( $id ) ) {
				delete_post_meta( $id, '_vbfc_processing_since' );
				continue;
			}

			// How long this uid has been processing (a trim switches the uid).
			$since = get_post_meta( $id, '_vbfc_processing_since', true );
			if ( ! is_array( $since ) || ( $since['uid'] ?? '' ) !== $uid ) {
				$since = array(
					'uid'  => $uid,
					'time' => $now,
				);
				update_post_meta( $id, '_vbfc_processing_since', $since );
			}
			$age = $now - (int) $since['time'];
			if ( 'pendingupload' === (string) get_post_meta( $id, '_vbfc_status', true ) ) {
				// Uploads that never started may predate the first poll.
				$age = max( $age, $now - (int) get_post_time( 'U', true, $id ) );
			}

			if ( $age > self::PROCESSING_TIMEOUT ) {
				$status = (string) get_post_meta( $id, '_vbfc_status', true );
				update_post_meta( $id, '_vbfc_status', 'error' );
				update_post_meta( $id, '_vbfc_error', 'pendingupload' === $status ? 'ERR_UPLOAD_EXPIRED' : 'ERR_TIMEOUT' );
				delete_post_meta( $id, '_vbfc_processing_since' );
				continue;
			}
			$reschedule = true;
		}

		// Captions still being generated on Stream.
		foreach ( self::captions_pending_ids( 10 ) as $id ) {
			$started = (int) get_post_meta( $id, '_vbfc_captions_pending', true );
			if ( $started && ( $now - $started ) > self::CAPTIONS_TIMEOUT ) {
				delete_post_meta( $id, '_vbfc_captions_pending' );
				continue;
			}
			try {
				self::refresh_captions( $id );
				++$successes;
			} catch ( Api_Exception $e ) {
				$retry_after = max( $retry_after, $e->get_retry_after() );
			}
			if ( metadata_exists( 'post', $id, '_vbfc_captions_pending' ) ) {
				$reschedule = true;
			}
		}

		if ( ! $reschedule ) {
			// No work left: the next poll (new upload, daily) starts fresh.
			delete_option( 'vbfc_poll_backoff' );
			return;
		}

		if ( $successes > 0 ) {
			// Progress was made: keep polling at the normal pace (honouring a
			// Retry-After from the calls that failed) and reset the backoff.
			delete_option( 'vbfc_poll_backoff' );
			self::schedule_poll( max( 60, $retry_after ) );
			return;
		}

		// Nothing succeeded (rate limit, outage, revoked token): back off.
		$backoff = (int) get_option( 'vbfc_poll_backoff', 60 );
		$backoff = min( HOUR_IN_SECONDS, max( 120, $backoff * 2 ) );
		update_option( 'vbfc_poll_backoff', $backoff, false );
		self::schedule_poll( max( $backoff, $retry_after ) );
	}

	/**
	 * Whether an API failure is worth retrying later.
	 *
	 * @param Api_Exception $e Exception.
	 * @return bool
	 */
	private static function is_retryable( Api_Exception $e ): bool {
		$status = $e->get_status();
		return 0 === $status || 429 === $status || $status >= 500 || $e->get_retry_after() > 0;
	}

	/**
	 * Side effects when a video becomes ready: auto captions, captions cache,
	 * MP4 downloads, privacy reconciliation, chapters.
	 *
	 * Runs once per uid; steps that fail with a temporary error (rate limit,
	 * outage) are retried later, up to MAX_READY_ATTEMPTS times.
	 *
	 * Crash-safe: an atomic per-attachment mutex lets only one request (webhook,
	 * poll, retry) do the work, and a retry is scheduled *before* any work starts,
	 * so if the lock holder dies (PHP timeout, fatal) the retry runs once the
	 * mutex has expired and nothing is dropped. Each started run counts as an
	 * attempt, so a run that keeps crashing cannot loop forever.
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

		// Webhook and polling can race; let one of them do the work. If another
		// request holds the mutex, make sure a retry exists in case it never
		// finishes (the retry is a no-op once _vbfc_ready_uid is set).
		$token = self::acquire_ready_lock( $id );
		if ( '' === $token ) {
			self::ensure_ready_retry( $id, self::READY_LOCK_TTL + MINUTE_IN_SECONDS );
			return;
		}

		// Re-check under the mutex: the previous holder may have just finished.
		wp_cache_delete( $id, 'post_meta' );
		if ( get_post_meta( $id, '_vbfc_ready_uid', true ) === $uid ) {
			self::release_ready_lock( $id, $token );
			return;
		}

		// Safety net before doing any work: if this request dies, the retry
		// runs after the mutex expires.
		self::ensure_ready_retry( $id, self::READY_LOCK_TTL + MINUTE_IN_SECONDS );

		$state    = get_post_meta( $id, '_vbfc_ready_attempts', true );
		$same_uid = is_array( $state ) && ( $state['uid'] ?? '' ) === $uid;
		$attempts = $same_uid ? (int) ( $state['count'] ?? 0 ) : 0;
		$notified = $same_uid && ! empty( $state['notified'] );

		// Record the attempt up front so crashed runs count too.
		$exhausted = $attempts >= self::MAX_READY_ATTEMPTS;
		update_post_meta(
			$id,
			'_vbfc_ready_attempts',
			array(
				'uid'      => $uid,
				'count'    => $attempts + 1,
				'notified' => $notified,
			)
		);

		$failed      = false;
		$retry_after = 0;
		$fail        = static function ( Api_Exception $e, string $what ) use ( $uid, &$failed, &$retry_after ) {
			self::log( sprintf( '%s failed for %s: %s', $what, $uid, $e->getMessage() ) );
			if ( self::is_retryable( $e ) ) {
				$failed      = true;
				$retry_after = max( $retry_after, $e->get_retry_after() );
			}
		};

		if ( $exhausted ) {
			self::log( sprintf( 'Giving up on ready side effects for %s after %d attempts', $uid, $attempts ) );
		} elseif ( Status::has_credentials() ) {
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
						} catch ( Api_Exception $e ) {
							$fail( $e, 'Caption generation' );
						}
					}
				}
			}

			// Cache the caption list (imported videos, captions added on Cloudflare,
			// generation just requested); pending ones are refreshed by the poll.
			try {
				self::refresh_captions( $id );
			} catch ( Api_Exception $e ) {
				$fail( $e, 'Caption refresh' );
			}

			// Downloads.
			if ( get_post_meta( $id, '_vbfc_allow_download', true ) && ! Options::get( 'download_disabled', false ) ) {
				try {
					$downloads = $client->create_downloads( $uid );
					update_post_meta( $id, '_vbfc_download_url', self::download_url_from( $downloads, $uid ) );
				} catch ( Api_Exception $e ) {
					$fail( $e, 'Enabling downloads' );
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
					$fail( $e, 'Privacy sync' );
				}
			}
		}

		// Local side effects, once per uid (on the first run that gets here,
		// even if some remote steps are still to be retried).
		if ( ! $notified ) {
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

			// Persist right away so a later crash does not fire it twice.
			update_post_meta(
				$id,
				'_vbfc_ready_attempts',
				array(
					'uid'      => $uid,
					'count'    => $attempts + 1,
					'notified' => true,
				)
			);
		}

		// Replace the safety-net retry with the real outcome.
		wp_clear_scheduled_hook( self::RETRY_READY_HOOK, array( $id ) );
		if ( $failed && $attempts + 1 < self::MAX_READY_ATTEMPTS ) {
			$delay = max( $retry_after, (int) ( 2 ** $attempts ) * 5 * MINUTE_IN_SECONDS );
			wp_schedule_single_event( time() + $delay, self::RETRY_READY_HOOK, array( $id ) );
		} else {
			update_post_meta( $id, '_vbfc_ready_uid', $uid );
			delete_post_meta( $id, '_vbfc_ready_attempts' );
		}

		self::release_ready_lock( $id, $token );
	}

	/**
	 * Schedule a retry_ready() run for an attachment unless one is queued.
	 *
	 * @param int $id    Attachment id.
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	private static function ensure_ready_retry( int $id, int $delay ): void {
		if ( ! wp_next_scheduled( self::RETRY_READY_HOOK, array( $id ) ) ) {
			wp_schedule_single_event( time() + max( 1, $delay ), self::RETRY_READY_HOOK, array( $id ) );
		}
	}

	/**
	 * Take the on_ready() mutex of an attachment (atomic: INSERT IGNORE on the
	 * unique option name, as Uploader's promote lock and core's
	 * WP_Upgrader::create_lock() do). An abandoned mutex (older than
	 * READY_LOCK_TTL) is taken over atomically.
	 *
	 * @param int $id Attachment id.
	 * @return string Lock token ('' if another request holds the mutex).
	 */
	private static function acquire_ready_lock( int $id ): string {
		global $wpdb;
		$name  = self::READY_LOCK_PREFIX . $id;
		$token = time() . ':' . wp_generate_password( 12, false );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'no' ) /* LOCK */", $name, $token ) );
		if ( ! $inserted ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $name ) );
			if ( null === $current ) {
				// Released in between: try once more.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'no' ) /* LOCK */", $name, $token ) );
				if ( ! $inserted ) {
					return '';
				}
			} else {
				$locked_at = (int) $current;
				if ( $locked_at && ( time() - $locked_at ) < self::READY_LOCK_TTL ) {
					return '';
				}
				// Abandoned (the holder crashed): take it over atomically.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$taken = $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, $name, (string) $current ) );
				if ( ! $taken ) {
					return '';
				}
			}
		}
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return $token;
	}

	/**
	 * Release the on_ready() mutex, unless it was taken over by another request
	 * after expiring.
	 *
	 * @param int    $id    Attachment id.
	 * @param string $token Token returned by acquire_ready_lock().
	 * @return void
	 */
	private static function release_ready_lock( int $id, string $token ): void {
		global $wpdb;
		$name = self::READY_LOCK_PREFIX . $id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE option_name = %s AND option_value = %s", $name, $token ) );
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Cron: retry the side effects of a ready video that failed earlier.
	 *
	 * @param int $id Attachment id.
	 * @return void
	 */
	public static function retry_ready( $id ): void {
		$id = (int) $id;
		if ( '' === Attachment::get_uid( $id ) || 'ready' !== (string) get_post_meta( $id, '_vbfc_status', true ) ) {
			return;
		}
		self::on_ready( $id );
	}

	/**
	 * Refresh the cached captions list from Stream.
	 *
	 * @param int $id Attachment id.
	 * @return array Normalised captions.
	 * @throws Api_Exception On API failure.
	 */
	public static function refresh_captions( int $id ): array {
		$uid = Attachment::get_uid( $id );
		if ( '' === $uid || ! Status::has_credentials() ) {
			return array();
		}
		$list     = Plugin::instance()->client()->list_captions( $uid );
		$captions = self::normalize_captions( is_array( $list ) ? $list : array() );
		update_post_meta( $id, '_vbfc_captions', $captions );

		$pending = false;
		foreach ( $captions as $caption ) {
			if ( ! in_array( $caption['status'], array( '', 'ready', 'error' ), true ) ) {
				$pending = true;
				break;
			}
		}
		if ( $pending ) {
			if ( ! metadata_exists( 'post', $id, '_vbfc_captions_pending' ) ) {
				update_post_meta( $id, '_vbfc_captions_pending', time() );
			}
			self::schedule_poll( 60 );
		} else {
			delete_post_meta( $id, '_vbfc_captions_pending' );
		}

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
