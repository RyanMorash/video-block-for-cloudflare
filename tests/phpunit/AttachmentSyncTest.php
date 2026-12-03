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
		$this->assertLessThanOrEqual( 20, CF_Mock::count( 'GET' ), 'At most 20 attachments per heartbeat' );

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
}
