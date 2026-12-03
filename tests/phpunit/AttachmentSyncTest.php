<?php
/**
 * Attachment_Sync (spec §4.2).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Attachment_Sync;
use VideoBlockForCloudflare\Attachment;
use VideoBlockForCloudflare\Privacy;

/**
 * @covers \VideoBlockForCloudflare\Attachment_Sync
 */
class AttachmentSyncTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Attachment_Sync', 'Attachment', 'Privacy' );
	}

	/**
	 * Call on_ready() whether it is implemented statically or on an instance.
	 *
	 * @param int $id Attachment id.
	 */
	private function on_ready( $id ) {
		$this->require_method( 'Attachment_Sync', 'on_ready' );
		$method = new ReflectionMethod( Attachment_Sync::class, 'on_ready' );
		if ( $method->isStatic() ) {
			Attachment_Sync::on_ready( $id );
		} else {
			( new Attachment_Sync() )->on_ready( $id );
		}
	}

	/**
	 * A Stream attachment that has not become ready yet (on_ready() runs once per uid).
	 *
	 * @param array $args create_for_uid() args.
	 * @return int
	 */
	private function processing_attachment( array $args = array() ) {
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, $args, CF_Mock::video( CF_Mock::UID_READY, 'processing' ) );
		CF_Mock::reset();
		return $id;
	}

	public function test_on_ready_runs_once_per_uid() {
		$this->configure(
			array(
				'auto_captions'     => true,
				'captions_language' => 'en',
			)
		);
		$id = $this->processing_attachment();
		$this->on_ready( $id );
		$this->on_ready( $id );
		$this->assertSame( 1, CF_Mock::count( 'POST', '#/captions/en/generate$#' ) );
	}

	public function test_delete_attachment_deletes_remote_video() {
		$id = $this->create_stream_attachment();
		update_post_meta( $id, '_vbfc_original_uid', CF_Mock::UID_PROCESSING );
		CF_Mock::reset();
		wp_delete_attachment( $id, true );
		$this->assertNull( get_post( $id ) );
		$this->assertSame( 1, CF_Mock::count( 'DELETE', '#^/stream/' . CF_Mock::UID_READY . '$#' ) );
		$this->assertSame( 1, CF_Mock::count( 'DELETE', '#^/stream/' . CF_Mock::UID_PROCESSING . '$#' ), 'The pre-trim original is deleted too' );
	}

	public function test_delete_remote_disabled() {
		$this->configure( array( 'delete_remote' => false ) );
		$id = $this->create_stream_attachment();
		CF_Mock::reset();
		wp_delete_attachment( $id, true );
		$this->assertNull( get_post( $id ) );
		$this->assertSame( 0, CF_Mock::count( 'DELETE' ) );
	}

	public function test_delete_continues_on_api_error() {
		$id = $this->create_stream_attachment();
		CF_Mock::respond( 'DELETE', '#^/stream/[a-f0-9]{32}$#', 500, CF_Mock::error_envelope( 10002, 'Internal' ) );
		wp_delete_attachment( $id, true );
		$this->assertNull( get_post( $id ), 'Local delete proceeds when Cloudflare fails' );
	}

	public function test_delete_local_attachment_without_uid_makes_no_request() {
		$id = $this->create_local_video();
		wp_delete_attachment( $id, true );
		$this->assertSame( 0, CF_Mock::count() );
	}

	public function test_auto_upload_schedules_promotion() {
		$this->configure( array( 'auto_upload' => true ) );
		$id = $this->create_local_video();
		$this->assertNotFalse( wp_next_scheduled( 'vbfc_promote_attachment', array( $id ) ) );
	}

	public function test_auto_upload_disabled() {
		$this->configure( array( 'auto_upload' => false ) );
		$id = $this->create_local_video();
		$this->assertFalse( wp_next_scheduled( 'vbfc_promote_attachment', array( $id ) ) );
	}

	public function test_auto_upload_ignores_images_and_stream_attachments() {
		$this->configure( array( 'auto_upload' => true ) );
		$image = self::factory()->attachment->create_object(
			array(
				'file'           => 'photo.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$this->assertFalse( wp_next_scheduled( 'vbfc_promote_attachment', array( $image ) ) );
		$stream = $this->create_stream_attachment();
		$this->assertFalse( wp_next_scheduled( 'vbfc_promote_attachment', array( $stream ) ) );
	}

	public function test_promote_event_promotes() {
		$this->login();
		add_filter( 'vbfc_use_copy_upload', '__return_true' );
		$id = $this->create_local_video();
		do_action( 'vbfc_promote_attachment', $id );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', Attachment::get_uid( $id ) );
	}

	public function test_heartbeat_reports_processing_status() {
		$this->login( 'editor' );
		$id = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		update_post_meta( $id, '_vbfc_synced_at', time() - 60 );
		CF_Mock::set_video( CF_Mock::UID_PROCESSING, 'ready' );

		$response = apply_filters( 'heartbeat_received', array(), array( 'vbfc_processing' => array( $id ) ), 'upload' );
		$this->assertArrayHasKey( 'vbfc_processing', $response );
		$item = $response['vbfc_processing'][ $id ];
		foreach ( array( 'status', 'pct', 'ready', 'duration', 'poster', 'error' ) as $key ) {
			$this->assertArrayHasKey( $key, $item );
		}
		$this->assertSame( 'ready', $item['status'] );
		$this->assertTrue( $item['ready'] );
		$this->assertSame( 1, CF_Mock::count( 'GET', '#^/stream/' . CF_Mock::UID_PROCESSING . '$#' ) );
	}

	public function test_heartbeat_skips_recently_synced() {
		$this->login( 'editor' );
		$id = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		update_post_meta( $id, '_vbfc_synced_at', time() );
		CF_Mock::reset();
		$response = apply_filters( 'heartbeat_received', array(), array( 'vbfc_processing' => array( $id ) ), 'upload' );
		$this->assertSame( 0, CF_Mock::count( 'GET' ) );
		$this->assertSame( 'inprogress', $response['vbfc_processing'][ $id ]['status'] );
	}

	public function test_heartbeat_limits_batch_and_checks_capabilities() {
		$ids = array();
		for ( $i = 0; $i < 22; $i++ ) {
			$uid   = substr( md5( 'hb' . $i ), 0, 32 );
			$ids[] = $this->create_stream_attachment( $uid, array(), CF_Mock::video( $uid, 'processing' ) );
		}
		foreach ( $ids as $id ) {
			update_post_meta( $id, '_vbfc_synced_at', 0 );
		}
		$this->login( 'editor' );
		CF_Mock::reset();
		apply_filters( 'heartbeat_received', array(), array( 'vbfc_processing' => $ids ), 'upload' );
		$this->assertLessThanOrEqual( 20, CF_Mock::count( 'GET', '#^/stream/[a-f0-9]{32}$#' ), 'At most 20 attachments per heartbeat' );
		$this->assertLessThanOrEqual( 20, CF_Mock::count( 'GET', '#^/stream/[a-f0-9]{32}/captions$#' ), 'Captions are listed at most once per attachment' );

		$this->login( 'subscriber' );
		CF_Mock::reset();
		$response = apply_filters( 'heartbeat_received', array(), array( 'vbfc_processing' => array( $ids[0] ) ), 'upload' );
		$this->assertSame( 0, CF_Mock::count( 'GET' ) );
		$this->assertTrue( empty( $response['vbfc_processing'][ $ids[0] ] ) );
	}

	public function test_poll_processing_cron() {
		$processing = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		$ready      = $this->create_stream_attachment( CF_Mock::UID_READY );
		update_post_meta( $processing, '_vbfc_synced_at', 0 );
		CF_Mock::reset();
		CF_Mock::set_video( CF_Mock::UID_PROCESSING, 'ready' );

		do_action( 'vbfc_poll_processing' );

		$this->assertSame( 1, CF_Mock::count( 'GET', '#^/stream/' . CF_Mock::UID_PROCESSING . '$#' ) );
		$this->assertSame( 0, CF_Mock::count( 'GET', '#^/stream/' . CF_Mock::UID_READY . '$#' ), 'Final attachments are not polled' );
		$this->assertSame( 'ready', get_post_meta( $processing, '_vbfc_status', true ) );
		$this->assertSame( 'ready', get_post_meta( $ready, '_vbfc_status', true ) );
	}

	public function test_daily_cron_verifies_connection() {
		do_action( 'vbfc_daily' );
		$this->assertNotNull( CF_Mock::last_request( 'GET', '#^/stream$#' ) );
	}

	public function test_on_ready_auto_captions() {
		$this->configure(
			array(
				'auto_captions'     => true,
				'captions_language' => 'en',
			)
		);
		$id = $this->processing_attachment();
		$this->on_ready( $id );
		$this->assertSame( 1, CF_Mock::count( 'POST', '#^/stream/' . CF_Mock::UID_READY . '/captions/en/generate$#' ) );
	}

	public function test_on_ready_auto_captions_language_from_locale() {
		$this->configure(
			array(
				'auto_captions'     => true,
				'captions_language' => '',
			)
		);
		add_filter(
			'locale',
			static function () {
				return 'fr_FR';
			}
		);
		$id = $this->processing_attachment();
		$this->on_ready( $id );
		$this->assertSame( 1, CF_Mock::count( 'POST', '#/captions/fr/generate$#' ) );
	}

	public function test_on_ready_without_auto_captions() {
		$this->configure( array( 'auto_captions' => false ) );
		$id = $this->processing_attachment();
		$this->on_ready( $id );
		$this->assertSame( 0, CF_Mock::count( 'POST', '#/generate$#' ) );
	}

	public function test_on_ready_enables_downloads() {
		$id = $this->processing_attachment();
		update_post_meta( $id, '_vbfc_allow_download', true );
		$this->on_ready( $id );
		$this->assertSame( 1, CF_Mock::count( 'POST', '#^/stream/' . CF_Mock::UID_READY . '/downloads$#' ) );
	}

	public function test_on_ready_pushes_privacy_mismatch() {
		$id = $this->processing_attachment( array( 'privacy' => Privacy::PRIVATE ) );
		update_post_meta( $id, '_vbfc_require_signed', false );
		$this->on_ready( $id );
		$update = CF_Mock::last_request( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#' );
		$this->assertNotNull( $update );
		$this->assertTrue( $update['json']['requireSignedURLs'] );
	}

	public function test_on_ready_fires_action() {
		$id   = $this->processing_attachment();
		$seen = array();
		add_action(
			'vbfc_video_ready',
			static function ( $attachment_id, $uid ) use ( &$seen ) {
				$seen = array( $attachment_id, $uid );
			},
			10,
			2
		);
		$this->on_ready( $id );
		$this->assertSame( array( $id, CF_Mock::UID_READY ), $seen );
	}

	/**
	 * A Cloudflare rate-limit error body.
	 *
	 * @return array
	 */
	private static function rate_limited() {
		return array(
			'success' => false,
			'errors'  => array(
				array(
					'code'    => 10429,
					'message' => 'Rate limited',
				),
			),
		);
	}

	public function test_on_ready_retries_failed_side_effects() {
		$id = $this->processing_attachment( array( 'privacy' => Privacy::PRIVATE ) );
		update_post_meta( $id, '_vbfc_require_signed', false );
		CF_Mock::respond( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#', 429, self::rate_limited(), array( 'Retry-After' => '120' ) );

		$this->on_ready( $id );
		$this->assertSame( '', (string) get_post_meta( $id, '_vbfc_ready_uid', true ), 'A temporary failure is not marked as handled' );
		$this->assertNotFalse( wp_next_scheduled( Attachment_Sync::RETRY_READY_HOOK, array( $id ) ) );
		$this->assertFalse( (bool) get_post_meta( $id, '_vbfc_require_signed', true ) );

		// The retry succeeds once Cloudflare accepts requests again.
		CF_Mock::reset();
		update_post_meta( $id, '_vbfc_status', 'ready' );
		do_action( Attachment_Sync::RETRY_READY_HOOK, $id );
		$update = CF_Mock::last_request( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#' );
		$this->assertNotNull( $update );
		$this->assertTrue( $update['json']['requireSignedURLs'] );
		$this->assertSame( CF_Mock::UID_READY, get_post_meta( $id, '_vbfc_ready_uid', true ) );
	}

	public function test_on_ready_caches_captions_and_polls_pending_ones() {
		$id = $this->processing_attachment();
		$this->on_ready( $id );
		$languages = wp_list_pluck( (array) get_post_meta( $id, '_vbfc_captions', true ), 'language' );
		$this->assertContains( 'en', $languages, 'Captions that already exist on Stream are cached' );
		$this->assertTrue( metadata_exists( 'post', $id, '_vbfc_captions_pending' ), 'The fixture has a caption still in progress' );
		$this->assertNotFalse( wp_next_scheduled( 'vbfc_poll_processing' ) );

		CF_Mock::reset();
		CF_Mock::respond(
			'GET',
			'#^/stream/' . CF_Mock::UID_READY . '/captions$#',
			200,
			array(
				'success' => true,
				'errors'  => array(),
				'result'  => array(
					array(
						'language'  => 'de',
						'label'     => 'Deutsch',
						'generated' => true,
						'status'    => 'ready',
					),
				),
			)
		);
		Attachment_Sync::poll_processing();
		$this->assertFalse( metadata_exists( 'post', $id, '_vbfc_captions_pending' ) );
		$this->assertSame( 'ready', get_post_meta( $id, '_vbfc_captions', true )[0]['status'] );
	}

	public function test_processing_ids_rotate_by_last_sync() {
		$first  = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		$second = $this->create_stream_attachment( CF_Mock::UID_CLIP, array(), CF_Mock::video( CF_Mock::UID_CLIP, 'processing' ) );
		update_post_meta( $first, '_vbfc_synced_at', time() );
		update_post_meta( $second, '_vbfc_synced_at', time() - 600 );
		$this->assertSame( array( $second ), Attachment_Sync::processing_ids( 1 ), 'Least recently synced first' );

		update_post_meta( $second, '_vbfc_synced_at', time() + 10 );
		$this->assertSame( array( $first ), Attachment_Sync::processing_ids( 1 ) );
	}

	public function test_poll_backs_off_when_every_sync_fails() {
		$id = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		update_post_meta( $id, '_vbfc_synced_at', 0 );
		wp_clear_scheduled_hook( 'vbfc_poll_processing' );
		CF_Mock::reset();
		CF_Mock::respond( 'GET', '#^/stream/' . CF_Mock::UID_PROCESSING . '$#', 503, self::rate_limited() );

		Attachment_Sync::poll_processing();
		$next = wp_next_scheduled( 'vbfc_poll_processing' );
		$this->assertNotFalse( $next );
		$this->assertGreaterThanOrEqual( time() + 100, $next, 'Failing polls back off instead of retrying every minute' );
		$this->assertGreaterThan( 0, (int) get_post_meta( $id, '_vbfc_synced_at', true ), 'A failed item moves to the back of the queue' );
	}

	/**
	 * Raw value of the on_ready() mutex row (null when free).
	 *
	 * @param int $id Attachment id.
	 * @return string|null
	 */
	private function ready_lock( $id ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Attachment_Sync::READY_LOCK_PREFIX . $id ) );
	}

	/**
	 * Plant an on_ready() mutex row as another request would.
	 *
	 * @param int $id    Attachment id.
	 * @param int $taken Unix time the lock was taken.
	 */
	private function plant_ready_lock( $id, $taken ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "REPLACE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", Attachment_Sync::READY_LOCK_PREFIX . $id, $taken . ':other' ) );
	}

	public function test_on_ready_releases_lock_and_clears_safety_net_on_success() {
		$id = $this->processing_attachment();
		$this->on_ready( $id );
		$this->assertSame( CF_Mock::UID_READY, get_post_meta( $id, '_vbfc_ready_uid', true ) );
		$this->assertNull( $this->ready_lock( $id ), 'The mutex is released' );
		$this->assertFalse( wp_next_scheduled( Attachment_Sync::RETRY_READY_HOOK, array( $id ) ), 'No retry is left behind after success' );
		$this->assertFalse( metadata_exists( 'post', $id, '_vbfc_ready_attempts' ) );
	}

	public function test_on_ready_busy_lock_schedules_retry_instead_of_dropping_work() {
		$this->configure(
			array(
				'auto_captions'     => true,
				'captions_language' => 'en',
			)
		);
		$id = $this->processing_attachment();
		update_post_meta( $id, '_vbfc_status', 'ready' );
		$this->plant_ready_lock( $id, time() );

		$this->on_ready( $id );
		$this->assertSame( 0, CF_Mock::count(), 'Another request holds the mutex' );
		$this->assertSame( '', (string) get_post_meta( $id, '_vbfc_ready_uid', true ) );
		$next = wp_next_scheduled( Attachment_Sync::RETRY_READY_HOOK, array( $id ) );
		$this->assertNotFalse( $next, 'A retry is queued in case the holder never finishes' );
		$this->assertGreaterThanOrEqual( time() + Attachment_Sync::READY_LOCK_TTL, $next, 'The retry runs after the mutex expires' );

		// The holder died: once its mutex expired the retry does the work.
		$this->plant_ready_lock( $id, time() - Attachment_Sync::READY_LOCK_TTL - 1 );
		do_action( Attachment_Sync::RETRY_READY_HOOK, $id );
		$this->assertSame( 1, CF_Mock::count( 'POST', '#/captions/en/generate$#' ) );
		$this->assertSame( CF_Mock::UID_READY, get_post_meta( $id, '_vbfc_ready_uid', true ) );
		$this->assertNull( $this->ready_lock( $id ) );
	}

	public function test_on_ready_crash_is_recovered_by_safety_net_retry() {
		$this->configure(
			array(
				'auto_captions'     => true,
				'captions_language' => 'en',
			)
		);
		$id = $this->processing_attachment();
		update_post_meta( $id, '_vbfc_status', 'ready' );

		// Simulate the request dying (PHP timeout, fatal) half way through.
		CF_Mock::respond(
			'POST',
			'#/captions/en/generate$#',
			200,
			static function () {
				throw new RuntimeException( 'request killed' );
			},
			array(),
			1
		);
		$fired = 0;
		add_action(
			'vbfc_video_ready',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		try {
			$this->on_ready( $id );
			$this->fail( 'The simulated crash propagates' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'request killed', $e->getMessage() );
		}

		$this->assertSame( '', (string) get_post_meta( $id, '_vbfc_ready_uid', true ) );
		$this->assertNotNull( $this->ready_lock( $id ), 'A crashed holder leaves its mutex behind' );
		$this->assertNotFalse( wp_next_scheduled( Attachment_Sync::RETRY_READY_HOOK, array( $id ) ), 'The retry was queued before the work started' );
		$this->assertSame( 0, $fired );

		// Webhook redelivery while the dead holder's mutex is still fresh: no work, retry kept.
		CF_Mock::reset();
		$this->on_ready( $id );
		$this->assertSame( 0, CF_Mock::count() );
		$this->assertNotFalse( wp_next_scheduled( Attachment_Sync::RETRY_READY_HOOK, array( $id ) ) );

		// The mutex expires; the queued retry completes every side effect.
		global $wpdb;
		$wpdb->update( $wpdb->options, array( 'option_value' => ( time() - Attachment_Sync::READY_LOCK_TTL - 1 ) . ':dead' ), array( 'option_name' => Attachment_Sync::READY_LOCK_PREFIX . $id ) );
		do_action( Attachment_Sync::RETRY_READY_HOOK, $id );

		$this->assertSame( 1, CF_Mock::count( 'POST', '#/captions/en/generate$#' ) );
		$this->assertSame( 1, $fired, 'vbfc_video_ready still fires for the uid' );
		$this->assertSame( CF_Mock::UID_READY, get_post_meta( $id, '_vbfc_ready_uid', true ) );
		$this->assertNull( $this->ready_lock( $id ) );
		$this->assertFalse( wp_next_scheduled( Attachment_Sync::RETRY_READY_HOOK, array( $id ) ) );
	}

	public function test_on_ready_does_not_refire_action_on_retry() {
		$id = $this->processing_attachment( array( 'privacy' => Privacy::PRIVATE ) );
		update_post_meta( $id, '_vbfc_require_signed', false );
		update_post_meta( $id, '_vbfc_status', 'ready' );
		CF_Mock::respond( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#', 429, self::rate_limited(), array( 'Retry-After' => '120' ), 1 );
		$fired = 0;
		add_action(
			'vbfc_video_ready',
			static function () use ( &$fired ) {
				++$fired;
			}
		);

		$this->on_ready( $id );
		$this->assertSame( 1, $fired, 'Fires on the first run even when a remote step must be retried' );
		$next = wp_next_scheduled( Attachment_Sync::RETRY_READY_HOOK, array( $id ) );
		$this->assertNotFalse( $next );
		$this->assertGreaterThanOrEqual( time() + 5 * MINUTE_IN_SECONDS - 5, $next, 'The backoff retry replaces the safety net' );
		$this->assertNull( $this->ready_lock( $id ) );

		do_action( Attachment_Sync::RETRY_READY_HOOK, $id );
		$this->assertSame( 1, $fired );
		$this->assertSame( CF_Mock::UID_READY, get_post_meta( $id, '_vbfc_ready_uid', true ) );
	}

	public function test_on_ready_gives_up_after_repeated_crashes() {
		$id = $this->processing_attachment();
		update_post_meta(
			$id,
			'_vbfc_ready_attempts',
			array(
				'uid'      => CF_Mock::UID_READY,
				'count'    => Attachment_Sync::MAX_READY_ATTEMPTS,
				'notified' => true,
			)
		);
		$this->on_ready( $id );
		$this->assertSame( 0, CF_Mock::count(), 'No more remote calls once the attempts are used up' );
		$this->assertSame( CF_Mock::UID_READY, get_post_meta( $id, '_vbfc_ready_uid', true ) );
		$this->assertFalse( wp_next_scheduled( Attachment_Sync::RETRY_READY_HOOK, array( $id ) ) );
	}

	public function test_poll_backoff_reset_when_no_work_remains() {
		update_option( 'vbfc_poll_backoff', HOUR_IN_SECONDS, false );
		wp_clear_scheduled_hook( 'vbfc_poll_processing' );
		Attachment_Sync::poll_processing();
		$this->assertFalse( get_option( 'vbfc_poll_backoff' ), 'Stopping clears the backoff' );
		$this->assertFalse( wp_next_scheduled( 'vbfc_poll_processing' ) );

		// A later single failure starts from the minimum delay, not an hour.
		$id = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		update_post_meta( $id, '_vbfc_synced_at', 0 );
		wp_clear_scheduled_hook( 'vbfc_poll_processing' );
		CF_Mock::reset();
		CF_Mock::respond( 'GET', '#^/stream/' . CF_Mock::UID_PROCESSING . '$#', 503, self::rate_limited() );
		Attachment_Sync::poll_processing();
		$next = wp_next_scheduled( 'vbfc_poll_processing' );
		$this->assertNotFalse( $next );
		$this->assertLessThanOrEqual( time() + 125, $next );
	}

	public function test_poll_does_not_back_off_when_progress_was_made() {
		$ok   = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		$fail = $this->create_stream_attachment( CF_Mock::UID_CLIP, array(), CF_Mock::video( CF_Mock::UID_CLIP, 'processing' ) );
		update_post_meta( $ok, '_vbfc_synced_at', 0 );
		update_post_meta( $fail, '_vbfc_synced_at', 0 );
		update_option( 'vbfc_poll_backoff', 1800, false );
		wp_clear_scheduled_hook( 'vbfc_poll_processing' );
		CF_Mock::reset();
		CF_Mock::set_video( CF_Mock::UID_PROCESSING, 'processing' );
		CF_Mock::respond( 'GET', '#^/stream/' . CF_Mock::UID_CLIP . '$#', 429, self::rate_limited(), array( 'Retry-After' => '90' ) );

		Attachment_Sync::poll_processing();

		$this->assertFalse( get_option( 'vbfc_poll_backoff' ), 'A poll that made progress resets the backoff' );
		$next = wp_next_scheduled( 'vbfc_poll_processing' );
		$this->assertNotFalse( $next );
		$this->assertGreaterThanOrEqual( time() + 85, $next, 'Retry-After is honoured' );
		$this->assertLessThanOrEqual( time() + 95, $next, 'No exponential backoff while syncs succeed' );
	}

	public function test_processing_timeout_applies_to_every_state() {
		$id = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		update_post_meta( $id, '_vbfc_synced_at', 0 );
		update_post_meta(
			$id,
			'_vbfc_processing_since',
			array(
				'uid'  => CF_Mock::UID_PROCESSING,
				'time' => time() - 3 * DAY_IN_SECONDS,
			)
		);
		CF_Mock::reset();
		CF_Mock::set_video( CF_Mock::UID_PROCESSING, 'processing' );
		Attachment_Sync::poll_processing();
		$this->assertSame( 'error', get_post_meta( $id, '_vbfc_status', true ) );
		$this->assertSame( 'ERR_TIMEOUT', get_post_meta( $id, '_vbfc_error', true ) );
	}

	public function test_site_default_privacy_change_reconciles_existing_videos() {
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::SITE_DEFAULT ) );
		$this->assertFalse( (bool) get_post_meta( $id, '_vbfc_require_signed', true ) );
		wp_clear_scheduled_hook( Attachment_Sync::RECONCILE_HOOK );
		CF_Mock::reset();

		$this->configure( array( 'private_for_site' => true ) );
		$this->assertNotFalse( wp_next_scheduled( Attachment_Sync::RECONCILE_HOOK ), 'Turning on site-wide privacy schedules the reconcile job' );
		$this->assertTrue( Attachment_Sync::privacy_reconcile_state()['running'] );

		do_action( Attachment_Sync::RECONCILE_HOOK );
		$update = CF_Mock::last_request( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#' );
		$this->assertNotNull( $update );
		$this->assertTrue( $update['json']['requireSignedURLs'] );
		$this->assertTrue( (bool) get_post_meta( $id, '_vbfc_require_signed', true ) );
		$this->assertFalse( Attachment_Sync::privacy_reconcile_state()['running'] );
		$this->assertSame( 1, Attachment_Sync::privacy_reconcile_state()['updated'] );
	}

	public function test_private_site_reconciles_existing_videos() {
		$this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::SITE_DEFAULT ) );
		wp_clear_scheduled_hook( Attachment_Sync::RECONCILE_HOOK );
		update_option( 'blog_public', '-1' );
		$this->assertNotFalse( wp_next_scheduled( Attachment_Sync::RECONCILE_HOOK ) );
		update_option( 'blog_public', '1' );
	}
}
