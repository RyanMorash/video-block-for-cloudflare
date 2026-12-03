<?php
/**
 * Rest\Webhook_Controller (spec §4.4 /webhook).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Attachment;

/**
 * @covers \VideoBlockForCloudflare\Rest\Webhook_Controller
 */
class WebhookControllerTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Rest\Webhook_Controller', 'Attachment' );
		$this->install_webhook_secret();
	}

	/**
	 * Post a webhook delivery.
	 *
	 * @param string      $body      Raw body.
	 * @param string|null $signature Header value; null = valid signature, '' = none.
	 * @return WP_REST_Response
	 */
	private function deliver( $body, $signature = null ) {
		$request = new WP_REST_Request( 'POST', '/vbfc/v1/webhook' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( $body );
		if ( null === $signature ) {
			$signature = CF_Mock::webhook_signature( $body );
		}
		if ( '' !== $signature ) {
			$request->set_header( 'Webhook-Signature', $signature );
		}
		return $this->dispatch( $request );
	}

	public function test_valid_signature_updates_attachment() {
		$id   = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		$body = wp_json_encode( CF_Mock::video( CF_Mock::UID_PROCESSING, 'ready' ) );

		$fired = 0;
		add_action(
			'vbfc_video_ready',
			static function () use ( &$fired ) {
				++$fired;
			}
		);

		$response = $this->deliver( $body );
		$this->assertStatus( 200, $response );
		$this->assertTrue( $response->get_data()['ok'] );
		$this->assertSame( 'ready', get_post_meta( $id, '_vbfc_status', true ) );
		$this->assertTrue( (bool) get_post_meta( $id, '_vbfc_ready', true ) );
		$this->assertEquals( 125.5, get_post_meta( $id, '_vbfc_duration', true ) );
		$this->assertSame( 1, $fired, 'Becoming ready runs on_ready()' );
	}

	public function test_error_delivery() {
		$id    = $this->create_stream_attachment( CF_Mock::UID_ERROR, array(), CF_Mock::video( CF_Mock::UID_ERROR, 'processing' ) );
		$video = CF_Mock::video( CF_Mock::UID_ERROR, 'error' );
		$this->assertStatus( 200, $this->deliver( wp_json_encode( $video ) ) );
		$this->assertSame( 'error', get_post_meta( $id, '_vbfc_status', true ) );
		$this->assertStringContainsString( 'ERR_NON_VIDEO', get_post_meta( $id, '_vbfc_error', true ) );
	}

	public function test_missing_signature_rejected() {
		$id = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		$this->assertErrorStatus( 401, $this->deliver( wp_json_encode( CF_Mock::video( CF_Mock::UID_PROCESSING ) ), '' ) );
		$this->assertSame( 'inprogress', get_post_meta( $id, '_vbfc_status', true ) );
	}

	public function test_bad_signature_rejected() {
		$id   = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		$body = wp_json_encode( CF_Mock::video( CF_Mock::UID_PROCESSING ) );
		$this->assertErrorStatus( 401, $this->deliver( $body, CF_Mock::webhook_signature( $body, 'wrong-secret' ) ) );
		$this->assertErrorStatus( 401, $this->deliver( $body, 'time=' . time() . ',sig1=deadbeef' ) );
		$this->assertErrorStatus( 401, $this->deliver( $body, 'garbage' ) );
		$this->assertSame( 'inprogress', get_post_meta( $id, '_vbfc_status', true ) );
	}

	public function test_signature_over_modified_body_rejected() {
		$this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		$body      = wp_json_encode( CF_Mock::video( CF_Mock::UID_PROCESSING ) );
		$signature = CF_Mock::webhook_signature( $body );
		$this->assertErrorStatus( 401, $this->deliver( $body . ' ', $signature ) );
	}

	public function test_expired_signature_rejected() {
		$this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		$body = wp_json_encode( CF_Mock::video( CF_Mock::UID_PROCESSING ) );
		$this->assertErrorStatus( 401, $this->deliver( $body, CF_Mock::webhook_signature( $body, CF_Mock::WEBHOOK_SECRET, time() - 301 - 10 ) ) );
	}

	public function test_tolerance_filter() {
		$id   = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		$body = wp_json_encode( CF_Mock::video( CF_Mock::UID_PROCESSING ) );
		add_filter(
			'vbfc_webhook_tolerance',
			static function () {
				return 3600;
			}
		);
		$this->assertStatus( 200, $this->deliver( $body, CF_Mock::webhook_signature( $body, CF_Mock::WEBHOOK_SECRET, time() - 900 ) ) );
		$this->assertSame( 'ready', get_post_meta( $id, '_vbfc_status', true ) );
	}

	public function test_no_secret_configured_rejects() {
		delete_option( 'vbfc_webhook_secret' );
		$body = wp_json_encode( CF_Mock::video( CF_Mock::UID_PROCESSING ) );
		$this->assertErrorStatus( 401, $this->deliver( $body, CF_Mock::webhook_signature( $body, '' ) ) );
	}

	public function test_unknown_uid_for_this_site_creates_attachment() {
		$uid                      = 'aa11bb22cc33dd44ee55ff6677889900';
		$video                    = CF_Mock::video( $uid );
		$video['meta']['wp_site'] = home_url();
		$this->assertSame( 0, Attachment::find_by_uid( $uid ) );
		$this->assertStatus( 200, $this->deliver( wp_json_encode( $video ) ) );
		$id = Attachment::find_by_uid( $uid );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( 'ready', get_post_meta( $id, '_vbfc_status', true ) );
	}

	public function test_unknown_uid_for_other_site_is_ignored() {
		$uid                      = 'aa11bb22cc33dd44ee55ff6677889901';
		$video                    = CF_Mock::video( $uid );
		$video['meta']['wp_site'] = 'https://another-site.example';
		$this->assertStatus( 200, $this->deliver( wp_json_encode( $video ) ) );
		$this->assertSame( 0, Attachment::find_by_uid( $uid ) );
	}

	public function test_route_is_public() {
		$routes = $this->rest_server()->get_routes();
		$this->assertArrayHasKey( '/vbfc/v1/webhook', $routes );
	}
}
