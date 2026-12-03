<?php
/**
 * Rest\Captions_Controller (spec §4.4 captions + chapters routes).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Privacy;

/**
 * @covers \VideoBlockForCloudflare\Rest\Captions_Controller
 */
class CaptionsControllerTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Rest\Captions_Controller', 'Attachment', 'Privacy' );
	}

	/**
	 * Body of a raw (text/vtt) REST response.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return string
	 */
	private function raw_body( $response ) {
		$data = $response->get_data();
		if ( is_string( $data ) ) {
			return $data;
		}
		// Some implementations echo in rest_pre_serve_request; emulate serving.
		ob_start();
		$served = apply_filters( 'rest_pre_serve_request', false, $response, new WP_REST_Request(), $this->rest_server() );
		$out    = ob_get_clean();
		return $served ? $out : wp_json_encode( $data );
	}

	public function test_list_captions_caches_meta() {
		$this->login();
		$id       = $this->create_stream_attachment();
		$response = $this->rest( 'GET', '/vbfc/v1/videos/' . $id . '/captions' );
		$this->assertStatus( 200, $response );
		$this->assertCount( 3, $response->get_data() );
		$this->assertSame( 'en', $response->get_data()[0]['language'] );
		$cached = get_post_meta( $id, '_vbfc_captions', true );
		$this->assertIsArray( $cached );
		$this->assertCount( 3, $cached );
		foreach ( array( 'language', 'label', 'generated', 'status' ) as $key ) {
			$this->assertArrayHasKey( $key, $cached[0] );
		}
	}

	public function test_upload_caption_json() {
		$this->login();
		$id       = $this->create_stream_attachment();
		$vtt      = "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nHello there\n";
		$response = $this->rest( 'POST', '/vbfc/v1/videos/' . $id . '/captions/en', array( 'vtt' => $vtt ) );
		$this->assertStatus( 200, $response );
		$put = CF_Mock::last_request( 'PUT', '#^/stream/' . CF_Mock::UID_READY . '/captions/en$#' );
		$this->assertNotNull( $put );
		$this->assertStringContainsString( 'name="file"', (string) $put['body'] );
		$this->assertStringContainsString( 'Hello there', (string) $put['body'] );
	}

	public function test_upload_caption_srt_file_is_converted() {
		$this->login();
		$id  = $this->create_stream_attachment();
		$srt = "1\r\n00:00:01,000 --> 00:00:03,500\r\nBonjour\r\n\r\n2\r\n00:00:04,000 --> 00:00:06,000\r\nLe soleil\r\n";
		$tmp = wp_tempnam( 'captions.srt' );
		file_put_contents( $tmp, $srt ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$request = new WP_REST_Request( 'POST', '/vbfc/v1/videos/' . $id . '/captions/fr' );
		$request->set_file_params(
			array(
				'file' => array(
					'name'     => 'captions.srt',
					'type'     => 'application/x-subrip',
					'tmp_name' => $tmp,
					'error'    => 0,
					'size'     => strlen( $srt ),
				),
			)
		);
		$response = $this->dispatch( $request );
		$this->assertStatus( 200, $response );
		$put  = CF_Mock::last_request( 'PUT', '#^/stream/' . CF_Mock::UID_READY . '/captions/fr$#' );
		$body = (string) $put['body'];
		$this->assertStringContainsString( 'WEBVTT', $body );
		$this->assertStringContainsString( '00:00:01.000 --> 00:00:03.500', $body );
		$this->assertStringContainsString( 'Le soleil', $body );
		$this->assertStringNotContainsString( '00:00:01,000', $body );
		if ( file_exists( $tmp ) ) {
			unlink( $tmp );
		}
	}

	public function test_upload_caption_rejects_non_vtt() {
		$this->login();
		$id = $this->create_stream_attachment();
		$this->assertErrorStatus( 400, $this->rest( 'POST', '/vbfc/v1/videos/' . $id . '/captions/en', array( 'vtt' => '<html>nope</html>' ) ) );
		$this->assertSame( 0, CF_Mock::count( 'PUT' ) );
	}

	public function test_generate_caption() {
		$this->login();
		$id       = $this->create_stream_attachment();
		$response = $this->rest( 'POST', '/vbfc/v1/videos/' . $id . '/captions/es/generate' );
		$this->assertStatus( 200, $response );
		$this->assertSame( 1, CF_Mock::count( 'POST', '#^/stream/' . CF_Mock::UID_READY . '/captions/es/generate$#' ) );
	}

	public function test_delete_caption() {
		$this->login();
		$id       = $this->create_stream_attachment();
		$response = $this->rest( 'DELETE', '/vbfc/v1/videos/' . $id . '/captions/fr' );
		$this->assertStatus( 200, $response );
		$this->assertSame( 1, CF_Mock::count( 'DELETE', '#^/stream/' . CF_Mock::UID_READY . '/captions/fr$#' ) );
	}

	public function test_caption_routes_require_edit_post() {
		$owner = $this->login( 'author' );
		$id    = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'author' => $owner ) );
		CF_Mock::reset(); // Creating a ready attachment caches its caption list.
		$this->login( 'author' );
		$this->assertForbidden( $this->rest( 'GET', '/vbfc/v1/videos/' . $id . '/captions' ) );
		$this->assertForbidden( $this->rest( 'POST', '/vbfc/v1/videos/' . $id . '/captions/en', array( 'vtt' => "WEBVTT\n" ) ) );
		$this->assertForbidden( $this->rest( 'POST', '/vbfc/v1/videos/' . $id . '/captions/en/generate' ) );
		$this->assertForbidden( $this->rest( 'DELETE', '/vbfc/v1/videos/' . $id . '/captions/en' ) );
		$this->assertSame( 0, CF_Mock::count( null, '#/captions#' ) );
	}

	public function test_public_vtt_route_for_public_video() {
		$this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PUBLIC ) );
		$response = $this->rest( 'GET', '/vbfc/v1/captions/' . CF_Mock::UID_READY . '/en.vtt' );
		$this->assertStatus( 200, $response );
		$this->assertStringContainsString( 'WEBVTT', $this->raw_body( $response ) );
		$headers = array_change_key_case( $response->get_headers(), CASE_LOWER );
		if ( isset( $headers['content-type'] ) ) {
			$this->assertStringContainsString( 'text/vtt', $headers['content-type'] );
		}
		$this->assertSame( 1, CF_Mock::count( 'GET', '#/captions/en/vtt$#' ) );

		// Cached for 12 hours.
		$this->rest( 'GET', '/vbfc/v1/captions/' . CF_Mock::UID_READY . '/en.vtt' );
		$this->assertSame( 1, CF_Mock::count( 'GET', '#/captions/en/vtt$#' ) );
	}

	public function test_public_vtt_only_serves_known_languages() {
		$this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PUBLIC ) );
		CF_Mock::reset();
		foreach ( array( 'aa', 'ab', 'zz-0001', 'de' ) as $lang ) {
			// Unknown languages, and 'de' which is still being generated.
			$this->assertErrorStatus( 404, $this->rest( 'GET', '/vbfc/v1/captions/' . CF_Mock::UID_READY . '/' . $lang . '.vtt' ) );
		}
		$this->assertSame( 0, CF_Mock::count(), 'Unknown languages never cost a Cloudflare API request' );

		// Failures are cached briefly.
		CF_Mock::respond( 'GET', '#/captions/en/vtt$#', 500, array( 'success' => false ) );
		$this->rest( 'GET', '/vbfc/v1/captions/' . CF_Mock::UID_READY . '/en.vtt' );
		$this->rest( 'GET', '/vbfc/v1/captions/' . CF_Mock::UID_READY . '/en.vtt' );
		$this->assertSame( 1, CF_Mock::count( 'GET', '#/captions/en/vtt$#' ) );
	}

	public function test_private_vtt_requires_access() {
		$this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PRIVATE ) );
		$this->assertForbidden( $this->rest( 'GET', '/vbfc/v1/captions/' . CF_Mock::UID_READY . '/en.vtt' ) );

		$post = $this->create_post_with( '<!-- wp:vbfc/video {"uid":"' . CF_Mock::UID_READY . '"} /-->' );
		$this->assertStatus( 200, $this->rest( 'GET', '/vbfc/v1/captions/' . CF_Mock::UID_READY . '/en.vtt', array( 'post_id' => $post ) ) );

		$other = $this->create_post_with( 'Nothing embedded' );
		$this->assertForbidden( $this->rest( 'GET', '/vbfc/v1/captions/' . CF_Mock::UID_READY . '/en.vtt', array( 'post_id' => $other ) ) );
	}

	public function test_chapters_vtt_route() {
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PUBLIC ) );
		update_post_meta( $id, '_vbfc_chapters_vtt', "WEBVTT\n\n1\n00:00:00.000 --> 00:01:00.000\nIntro\n" );
		$response = $this->rest( 'GET', '/vbfc/v1/chapters/' . CF_Mock::UID_READY . '.vtt' );
		$this->assertStatus( 200, $response );
		$this->assertStringContainsString( 'Intro', $this->raw_body( $response ) );
	}

	public function test_private_chapters_requires_access() {
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PRIVATE ) );
		update_post_meta( $id, '_vbfc_chapters_vtt', "WEBVTT\n\n1\n00:00:00.000 --> 00:01:00.000\nSecret chapter\n" );
		$response = $this->rest( 'GET', '/vbfc/v1/chapters/' . CF_Mock::UID_READY . '.vtt' );
		$this->assertForbidden( $response );
		$this->assertStringNotContainsString( 'Secret chapter', wp_json_encode( $response->get_data() ) );
	}

	public function test_vtt_served_as_text_by_pre_serve() {
		$this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PUBLIC ) );
		$request  = new WP_REST_Request( 'GET', '/vbfc/v1/captions/' . CF_Mock::UID_READY . '/en.vtt' );
		$response = $this->dispatch( $request );
		ob_start();
		$served = apply_filters( 'rest_pre_serve_request', false, $response, $request, $this->rest_server() );
		$output = ob_get_clean();
		$this->assertTrue( (bool) $served, 'VTT responses are served raw via rest_pre_serve_request' );
		$this->assertStringStartsWith( 'WEBVTT', ltrim( $output ) );
	}
}
