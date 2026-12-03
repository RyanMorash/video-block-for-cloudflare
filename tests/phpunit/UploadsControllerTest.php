<?php
/**
 * Rest\Uploads_Controller (spec §4.4: /uploads/direct, /uploads/tus, /uploads/{id}/complete).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Attachment;
use VideoBlockForCloudflare\Privacy;

/**
 * @covers \VideoBlockForCloudflare\Rest\Uploads_Controller
 */
class UploadsControllerTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Rest\Uploads_Controller', 'Attachment', 'Privacy' );
	}

	/**
	 * Build a tus Upload-Metadata header.
	 *
	 * @param array $pairs key => value.
	 * @return string
	 */
	private static function tus_metadata( array $pairs ) {
		$out = array();
		foreach ( $pairs as $key => $value ) {
			$out[] = $key . ' ' . base64_encode( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		return implode( ',', $out );
	}

	/**
	 * Parse a tus Upload-Metadata header.
	 *
	 * @param string $header Header.
	 * @return array
	 */
	private static function parse_metadata( $header ) {
		$out = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', (string) $header ) ) ) as $pair ) {
			$parts            = explode( ' ', $pair, 2 );
			$out[ $parts[0] ] = isset( $parts[1] ) ? base64_decode( $parts[1] ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		}
		return $out;
	}

	/**
	 * Dispatch a tus creation request.
	 *
	 * @param array $headers Extra headers.
	 * @param array $query   Query params.
	 * @return WP_REST_Response
	 */
	private function tus( array $headers = array(), array $query = array() ) {
		$request = new WP_REST_Request( 'POST', '/vbfc/v1/uploads/tus' );
		$headers = array_merge(
			array(
				'Tus-Resumable'   => '1.0.0',
				'Upload-Length'   => '734003200',
				'Upload-Metadata' => self::tus_metadata(
					array(
						'name'     => 'holiday-2026.mp4',
						'filename' => 'holiday-2026.mp4',
						'filetype' => 'video/mp4',
					)
				),
			),
			$headers
		);
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$request->set_query_params( $query );
		return $this->dispatch( $request );
	}

	/* ----- /uploads/direct ----- */

	public function test_direct_requires_upload_files() {
		$this->assertForbidden(
			$this->rest(
				'POST',
				'/vbfc/v1/uploads/direct',
				array(
					'name' => 'a.mp4',
					'size' => 10,
				)
			)
		);
		$this->login( 'subscriber' );
		$this->assertForbidden(
			$this->rest(
				'POST',
				'/vbfc/v1/uploads/direct',
				array(
					'name' => 'a.mp4',
					'size' => 10,
				)
			)
		);
		$this->assertSame( 0, CF_Mock::count() );
	}

	public function test_direct_requires_credentials() {
		$this->unconfigure();
		$this->login( 'author' );
		$this->assertErrorStatus(
			400,
			$this->rest(
				'POST',
				'/vbfc/v1/uploads/direct',
				array(
					'name' => 'a.mp4',
					'size' => 10,
				)
			),
			'vbfc_not_configured'
		);
	}

	public function test_direct_upload() {
		$user     = $this->login( 'author' );
		$response = $this->rest(
			'POST',
			'/vbfc/v1/uploads/direct',
			array(
				'name' => 'clip.mp4',
				'size' => 1048576,
			)
		);
		$this->assertStatus( 200, $response );
		$data = $response->get_data();
		$this->assertSame( CF_Mock::UID_DIRECT, $data['uid'] );
		$this->assertSame( 'https://upload.cloudflarestream.com/' . CF_Mock::UID_DIRECT, $data['upload_url'] );
		$this->assertGreaterThan( 0, $data['attachment_id'] );

		$request = CF_Mock::last_request( 'POST', '#^/stream/direct_upload$#' );
		// Sized per upload (storage is reserved until the upload completes): a 1 MB
		// file reserves the 10-minute minimum, not 6 hours.
		$this->assertSame( 600, (int) $request['json']['maxDurationSeconds'] );
		$this->assertFalse( $request['json']['requireSignedURLs'] );
		$this->assertSame( 'wp-' . get_current_blog_id() . '-' . $user, $request['json']['creator'] );
		$this->assertSame( home_url(), $request['json']['meta']['wp_site'] );

		$id = (int) $data['attachment_id'];
		$this->assertSame( CF_Mock::UID_DIRECT, Attachment::get_uid( $id ) );
		$this->assertSame( 'pendingupload', get_post_meta( $id, '_vbfc_status', true ) );
		$this->assertSame( VBFC_MIME_TYPE, get_post_mime_type( $id ) );
		$this->assertSame( $user, (int) get_post( $id )->post_author );
	}

	public function test_direct_upload_private_and_parent() {
		$this->login( 'editor' );
		$post     = self::factory()->post->create();
		$response = $this->rest(
			'POST',
			'/vbfc/v1/uploads/direct',
			array(
				'name'    => 'secret.mp4',
				'size'    => 100,
				'privacy' => Privacy::PRIVATE,
				'post_id' => $post,
			)
		);
		$this->assertStatus( 200, $response );
		$this->assertTrue( CF_Mock::last_request( 'POST', '#^/stream/direct_upload$#' )['json']['requireSignedURLs'] );
		$id = (int) $response->get_data()['attachment_id'];
		$this->assertSame( Privacy::PRIVATE, Attachment::get_privacy( $id ) );
		$this->assertSame( $post, (int) get_post( $id )->post_parent );
	}

	public function test_direct_upload_api_error() {
		$this->login( 'author' );
		CF_Mock::respond( 'POST', '#^/stream/direct_upload$#', 403, CF_Mock::fixture( 'error-auth' ) );
		$response = $this->rest(
			'POST',
			'/vbfc/v1/uploads/direct',
			array(
				'name' => 'a.mp4',
				'size' => 10,
			)
		);
		$this->assertErrorStatus( 403, $response, 'vbfc_api_error' );
	}

	/* ----- /uploads/tus ----- */

	public function test_tus_creation_proxy() {
		$this->login( 'author' );
		$response = $this->tus();
		$this->assertStatus( 201, $response );

		$headers = array_change_key_case( $response->get_headers(), CASE_LOWER );
		$this->assertSame( CF_Mock::fixture( 'tus-create' )['headers']['location'], $headers['location'] );
		$this->assertSame( '1.0.0', $headers['tus-resumable'] );
		$this->assertSame( CF_Mock::UID_TUS, $headers['stream-media-id'] );
		$expose = array_map( 'trim', array_map( 'strtolower', explode( ',', $headers['access-control-expose-headers'] ) ) );
		foreach ( array( 'location', 'stream-media-id', 'x-vbfc-attachment-id' ) as $h ) {
			$this->assertContains( $h, $expose );
		}

		$data = $response->get_data();
		$this->assertSame( CF_Mock::UID_TUS, $data['uid'] );
		$this->assertSame( (string) $data['attachment_id'], (string) $headers['x-vbfc-attachment-id'] );

		$id = (int) $data['attachment_id'];
		$this->assertSame( CF_Mock::UID_TUS, Attachment::get_uid( $id ) );
		$this->assertSame( 'pendingupload', get_post_meta( $id, '_vbfc_status', true ) );
		$this->assertStringContainsString( 'holiday', strtolower( get_post( $id )->post_title ) );
	}

	public function test_tus_upstream_request() {
		$this->login( 'author' );
		$this->tus();
		$request = CF_Mock::last_request( 'POST', '#^/stream$#' );
		$this->assertNotNull( $request );
		$this->assertSame( 'true', $request['query']['direct_user'] );
		$this->assertSame( '1.0.0', $request['headers']['tus-resumable'] );
		$this->assertSame( '734003200', $request['headers']['upload-length'] );

		$meta = self::parse_metadata( $request['headers']['upload-metadata'] );
		// 700 MB estimated at 200 kbit/s.
		$this->assertSame( '29361', $meta['maxdurationseconds'] );
		$this->assertContains( 'holiday-2026.mp4', array( isset( $meta['name'] ) ? $meta['name'] : '', isset( $meta['filename'] ) ? $meta['filename'] : '' ) );
		$this->assertArrayNotHasKey( 'requiresignedurls', $meta, 'Public uploads do not require signed URLs' );
	}

	public function test_tus_private_upload_injects_requiresignedurls() {
		$this->login( 'author' );
		$this->tus( array(), array( 'privacy' => Privacy::PRIVATE ) );
		$meta = self::parse_metadata( CF_Mock::last_request( 'POST', '#^/stream$#' )['headers']['upload-metadata'] );
		$this->assertArrayHasKey( 'requiresignedurls', $meta );
	}

	public function test_tus_site_private_upload_injects_requiresignedurls() {
		$this->configure( array( 'private_for_site' => true ) );
		$this->login( 'author' );
		$this->tus();
		$meta = self::parse_metadata( CF_Mock::last_request( 'POST', '#^/stream$#' )['headers']['upload-metadata'] );
		$this->assertArrayHasKey( 'requiresignedurls', $meta );
	}

	public function test_tus_allowed_origins() {
		$this->configure(
			array(
				'restrict_origins' => true,
				'allowed_origins'  => array( 'cdn.example.net' ),
			)
		);
		$this->login( 'author' );
		$this->tus();
		$meta = self::parse_metadata( CF_Mock::last_request( 'POST', '#^/stream$#' )['headers']['upload-metadata'] );
		$this->assertArrayHasKey( 'allowedorigins', $meta );
		$this->assertStringContainsString( 'cdn.example.net', $meta['allowedorigins'] );
	}

	public function test_tus_drops_unknown_metadata() {
		$this->login( 'author' );
		$this->tus(
			array(
				'Upload-Metadata' => self::tus_metadata(
					array(
						'filename'           => 'a.mp4',
						'filetype'           => 'video/mp4',
						'requiresignedurls'  => '',
						'watermark'          => 'abc',
						'maxdurationseconds' => '999999',
					)
				),
			)
		);
		$meta = self::parse_metadata( CF_Mock::last_request( 'POST', '#^/stream$#' )['headers']['upload-metadata'] );
		$this->assertArrayNotHasKey( 'watermark', $meta );
		$this->assertArrayNotHasKey( 'requiresignedurls', $meta, 'Client cannot choose privacy through metadata' );
		$this->assertSame( '29361', $meta['maxdurationseconds'], 'Client cannot raise the duration limit through metadata' );
	}

	public function test_duration_hint_sizes_reservation() {
		$this->login( 'author' );
		$this->rest(
			'POST',
			'/vbfc/v1/uploads/direct',
			array(
				'name'     => 'talk.mp4',
				'size'     => 1048576,
				'duration' => 3600,
			)
		);
		$request = CF_Mock::last_request( 'POST', '#^/stream/direct_upload$#' );
		$this->assertSame( 4620, (int) $request['json']['maxDurationSeconds'], 'Duration + 25% + 2 minutes headroom' );

		// Long recordings may use Cloudflare's 10 hour maximum.
		$this->tus( array(), array( 'duration' => 8 * HOUR_IN_SECONDS ) );
		$meta = self::parse_metadata( CF_Mock::last_request( 'POST', '#^/stream$#' )['headers']['upload-metadata'] );
		$this->assertSame( '36000', $meta['maxdurationseconds'] );
	}

	public function test_tus_post_parent() {
		$this->login( 'editor' );
		$post = self::factory()->post->create();
		$id   = (int) $this->tus( array(), array( 'post_id' => $post ) )->get_data()['attachment_id'];
		$this->assertSame( $post, (int) get_post( $id )->post_parent );
	}

	public function test_tus_requires_upload_length() {
		$this->login( 'author' );
		$request = new WP_REST_Request( 'POST', '/vbfc/v1/uploads/tus' );
		$request->set_header( 'Tus-Resumable', '1.0.0' );
		$request->set_header( 'Upload-Metadata', self::tus_metadata( array( 'filename' => 'a.mp4' ) ) );
		$this->assertErrorStatus( 400, $this->dispatch( $request ) );
		$this->assertSame( 0, CF_Mock::count( 'POST' ) );
	}

	public function test_tus_permissions() {
		$this->assertForbidden( $this->tus() );
		$this->login( 'subscriber' );
		$this->assertForbidden( $this->tus() );
		$this->assertSame( 0, CF_Mock::count() );
	}

	public function test_tus_not_configured() {
		$this->unconfigure();
		$this->login( 'author' );
		$this->assertErrorStatus( 400, $this->tus(), 'vbfc_not_configured' );
	}

	public function test_tus_answers_options() {
		$this->login( 'author' );
		$response = $this->rest( 'OPTIONS', '/vbfc/v1/uploads/tus' );
		$this->assertContains( $response->get_status(), array( 200, 204 ) );
	}

	public function test_tus_schedules_polling() {
		$this->login( 'author' );
		$this->tus();
		$this->assertNotFalse( wp_next_scheduled( 'vbfc_poll_processing' ) );
	}

	/* ----- /uploads/{id}/complete ----- */

	public function test_complete() {
		$this->login( 'author' );
		$id = (int) $this->tus()->get_data()['attachment_id'];
		wp_clear_scheduled_hook( 'vbfc_poll_processing' );
		CF_Mock::set_video( CF_Mock::UID_TUS, 'processing' );

		$response = $this->rest( 'POST', '/vbfc/v1/uploads/' . $id . '/complete' );
		$this->assertStatus( 200, $response );
		$this->assertSame( $id, (int) $response->get_data()['id'] );
		$this->assertSame( CF_Mock::UID_TUS, $response->get_data()['uid'] );
		$this->assertNotSame( 'pendingupload', get_post_meta( $id, '_vbfc_status', true ) );
		$this->assertNotFalse( wp_next_scheduled( 'vbfc_poll_processing' ) );
	}

	public function test_complete_sets_queued() {
		$this->login( 'author' );
		$id = (int) $this->tus()->get_data()['attachment_id'];
		// Cloudflare still reports the upload as pending.
		CF_Mock::set_video(
			CF_Mock::UID_TUS,
			'processing',
			array(
				'status'        => array(
					'state'       => 'pendingupload',
					'pctComplete' => '0',
				),
				'readyToStream' => false,
			)
		);
		$response = $this->rest( 'POST', '/vbfc/v1/uploads/' . $id . '/complete' );
		$this->assertStatus( 200, $response );
		$this->assertSame( 'queued', get_post_meta( $id, '_vbfc_status', true ) );
	}

	public function test_complete_requires_edit_post() {
		$this->login( 'author' );
		$id = (int) $this->tus()->get_data()['attachment_id'];
		$this->login( 'author' );
		$this->assertForbidden( $this->rest( 'POST', '/vbfc/v1/uploads/' . $id . '/complete' ) );
	}

	public function test_complete_unknown_attachment() {
		$this->login();
		$response = $this->rest( 'POST', '/vbfc/v1/uploads/999999/complete' );
		$this->assertContains( $response->get_status(), array( 403, 404 ) );
	}
}
