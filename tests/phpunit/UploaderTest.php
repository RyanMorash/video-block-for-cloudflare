<?php
/**
 * Uploader (spec §4.3).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Uploader;
use VideoBlockForCloudflare\Attachment;
use VideoBlockForCloudflare\Privacy;

/**
 * @covers \VideoBlockForCloudflare\Uploader
 */
class UploaderTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Uploader', 'Attachment', 'Privacy' );
	}

	public function test_upload_args_defaults() {
		$user = $this->login( 'author' );
		$args = Uploader::upload_args();
		$this->assertFalse( $args['requireSignedURLs'] );
		$this->assertSame( 'wp-' . get_current_blog_id() . '-' . $user, $args['creator'] );
		$this->assertSame( home_url(), $args['meta']['wp_site'] );
		$this->assertTrue( empty( $args['allowedOrigins'] ), 'No origin restriction by default' );
	}

	public function test_upload_args_private_site() {
		$this->configure( array( 'private_for_site' => true ) );
		$this->assertTrue( Uploader::upload_args()['requireSignedURLs'] );
		$this->assertFalse( Uploader::upload_args( array( 'requireSignedURLs' => false ) )['requireSignedURLs'], 'Overrides win' );
	}

	public function test_upload_args_restrict_origins() {
		$this->configure(
			array(
				'restrict_origins' => true,
				'allowed_origins'  => array( 'cdn.example.net' ),
			)
		);
		$origins = Uploader::upload_args()['allowedOrigins'];
		$host    = wp_parse_url( home_url(), PHP_URL_HOST );
		$this->assertNotEmpty(
			array_filter(
				$origins,
				static function ( $origin ) use ( $host ) {
					return $origin === $host || 0 === strpos( $origin, $host . ':' );
				}
			),
			'The site host (optionally with its port) is allowed'
		);
		$this->assertContains( 'cdn.example.net', $origins );
		$this->assertSame( array_values( array_unique( $origins ) ), array_values( $origins ), 'No duplicates' );
	}

	public function test_upload_args_overrides_meta() {
		$args = Uploader::upload_args( array( 'meta' => array( 'name' => 'Custom' ) ) );
		$this->assertSame( 'Custom', $args['meta']['name'] );
	}

	public function test_promote_via_copy() {
		$this->login();
		add_filter( 'vbfc_use_copy_upload', '__return_true' );
		$id     = $this->create_local_video( array( 'post_title' => 'Holiday' ) );
		$result = Uploader::promote( $id );
		$this->assertIsArray( $result );
		$copy = CF_Mock::last_request( 'POST', '#^/stream/copy$#' );
		$this->assertNotNull( $copy, 'Publicly reachable sites use /stream/copy' );
		$this->assertSame( wp_get_attachment_url( $id ), $copy['json']['url'] );
		$this->assertSame( home_url(), $copy['json']['meta']['wp_site'] );

		$uid = Attachment::get_uid( $id );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $uid );
		$this->assertSame( $uid, $result['uid'] );
		$this->assertSame( 'video/mp4', get_post_mime_type( $id ), 'Promoted attachments keep their mime type' );
		$this->assertSame( $id, Attachment::find_by_uid( $uid ) );
	}

	public function test_promote_via_basic_upload() {
		$this->login();
		add_filter( 'vbfc_use_copy_upload', '__return_false' );
		$id     = $this->create_local_video();
		$result = Uploader::promote( $id );
		$this->assertIsArray( $result );
		$this->assertSame( 0, CF_Mock::count( 'POST', '#^/stream/copy$#' ) );
		$basic = CF_Mock::last_request( 'POST', '#^/stream$#' );
		$this->assertNotNull( $basic );
		$this->assertStringContainsString( 'multipart/form-data', $basic['headers']['content-type'] );
		$this->assertSame( CF_Mock::UID_BASIC, Attachment::get_uid( $id ) );
	}

	public function test_promote_is_idempotent() {
		$this->login();
		add_filter( 'vbfc_use_copy_upload', '__return_true' );
		$id      = $this->create_local_video();
		$first   = Uploader::promote( $id );
		$uploads = CF_Mock::count( 'POST', '#^/stream(/copy)?$#' );
		$this->assertSame( 1, $uploads );
		$again = Uploader::promote( $id );
		$this->assertIsArray( $again );
		$this->assertSame( $first['uid'], $again['uid'] );
		$this->assertSame( $uploads, CF_Mock::count( 'POST', '#^/stream(/copy)?$#' ), 'A second promote() does not upload again' );
	}

	public function test_promote_respects_lock() {
		$this->login();
		$id = $this->create_local_video();
		update_post_meta( $id, '_vbfc_upload_lock', time() );
		$result = Uploader::promote( $id );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 0, CF_Mock::count( 'POST' ) );
	}

	public function test_promote_stale_lock_is_ignored() {
		$this->login();
		add_filter( 'vbfc_use_copy_upload', '__return_true' );
		$id = $this->create_local_video();
		update_post_meta( $id, '_vbfc_upload_lock', time() - 11 * MINUTE_IN_SECONDS );
		$this->assertIsArray( Uploader::promote( $id ) );
	}

	public function test_promote_mutex_is_shared_and_refreshed() {
		$this->login();
		add_filter( 'vbfc_use_copy_upload', '__return_true' );
		$id = $this->create_local_video();

		// Another request holds a fresh lock.
		add_option( 'vbfc_lock_promote_' . $id, (string) time(), '', false );
		$this->assertInstanceOf( 'WP_Error', Uploader::promote( $id ) );
		$this->assertSame( 0, CF_Mock::count( 'POST' ) );

		// A crashed upload's lock expires; a running upload keeps refreshing it.
		update_option( 'vbfc_lock_promote_' . $id, (string) ( time() - 11 * MINUTE_IN_SECONDS ), false );
		$this->assertIsArray( Uploader::promote( $id ) );
		wp_cache_delete( 'vbfc_lock_promote_' . $id, 'options' );
		$this->assertFalse( get_option( 'vbfc_lock_promote_' . $id ), 'The lock is released after the upload' );
	}

	public function test_promote_private_video() {
		$this->login();
		add_filter( 'vbfc_use_copy_upload', '__return_true' );
		$this->configure( array( 'private_for_site' => true ) );
		$id = $this->create_local_video();
		Uploader::promote( $id );
		$this->assertTrue( CF_Mock::last_request( 'POST', '#^/stream/copy$#' )['json']['requireSignedURLs'] );
	}

	public function test_promote_api_error() {
		$this->login();
		add_filter( 'vbfc_use_copy_upload', '__return_true' );
		CF_Mock::respond( 'POST', '#^/stream/copy$#', 400, CF_Mock::error_envelope( 10010, 'Bad url' ) );
		$id     = $this->create_local_video();
		$result = Uploader::promote( $id );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( '', Attachment::get_uid( $id ) );
	}

	public function test_promote_non_video() {
		$this->login();
		$id = self::factory()->attachment->create_object(
			array(
				'file'           => 'image.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$this->assertInstanceOf( 'WP_Error', Uploader::promote( $id ) );
		$this->assertSame( 0, CF_Mock::count( 'POST' ) );
	}
}
