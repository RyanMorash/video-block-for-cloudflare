<?php
/**
 * Rest\Videos_Controller (spec §4.4 /videos*).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Attachment;
use VideoBlockForCloudflare\Privacy;

/**
 * @covers \VideoBlockForCloudflare\Rest\Videos_Controller
 */
class VideosControllerTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Rest\Videos_Controller', 'Attachment', 'Privacy' );
	}

	/* ----- GET /videos (remote listing) ----- */

	public function test_list_remote_videos() {
		$this->login( 'author' );
		$imported = $this->create_stream_attachment();
		CF_Mock::reset();

		$response = $this->rest(
			'GET',
			'/vbfc/v1/videos',
			array(
				'search' => 'mountain',
				'limit'  => 10,
			)
		);
		$this->assertStatus( 200, $response );
		$request = CF_Mock::last_request( 'GET', '#^/stream$#' );
		$this->assertSame( 'mountain', $request['query']['search'] );

		$data  = $response->get_data();
		$items = isset( $data['videos'] ) ? $data['videos'] : $data;
		$this->assertCount( 1, $items );
		$this->assertSame( CF_Mock::UID_READY, $items[0]['uid'] );
		$this->assertSame( $imported, (int) $items[0]['attachment_id'] );
	}

	public function test_list_caps_limit() {
		$this->login( 'author' );
		$response = $this->rest( 'GET', '/vbfc/v1/videos', array( 'limit' => 5000 ) );
		$request  = CF_Mock::last_request( 'GET', '#^/stream$#' );
		if ( $request ) {
			$this->assertLessThanOrEqual( 100, (int) $request['query']['limit'] );
		} else {
			$this->assertSame( 400, $response->get_status(), 'limit > 100 is clamped or rejected' );
		}
	}

	public function test_list_permissions() {
		$this->assertForbidden( $this->rest( 'GET', '/vbfc/v1/videos' ) );
		$this->login( 'subscriber' );
		$this->assertForbidden( $this->rest( 'GET', '/vbfc/v1/videos' ) );
	}

	/* ----- POST /videos/import ----- */

	public function test_import_by_uid() {
		$this->login( 'author' );
		$response = $this->rest( 'POST', '/vbfc/v1/videos/import', array( 'uid' => CF_Mock::UID_READY ) );
		$this->assertStatus( 200, $response );
		$data = $response->get_data();
		$this->assertSame( CF_Mock::UID_READY, $data['uid'] );
		$this->assertSame( Attachment::find_by_uid( CF_Mock::UID_READY ), (int) $data['id'] );
		$this->assertSame( 'ready', $data['status'] );

		$again = $this->rest( 'POST', '/vbfc/v1/videos/import', array( 'uid' => CF_Mock::UID_READY ) );
		$this->assertSame( (int) $data['id'], (int) $again->get_data()['id'], 'Import is idempotent' );
	}

	public function test_import_by_stream_url() {
		$this->login( 'author' );
		$response = $this->rest( 'POST', '/vbfc/v1/videos/import', array( 'url' => 'https://customer-' . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com/' . CF_Mock::UID_READY . '/watch' ) );
		$this->assertStatus( 200, $response );
		$this->assertSame( CF_Mock::UID_READY, $response->get_data()['uid'] );
		$this->assertSame( 0, CF_Mock::count( 'POST', '#^/stream/copy$#' ) );
	}

	public function test_import_by_other_url_copies() {
		$this->login( 'author' );
		$response = $this->rest( 'POST', '/vbfc/v1/videos/import', array( 'url' => 'https://media.example.net/clip.mp4' ) );
		$this->assertStatus( 200, $response );
		$copy = CF_Mock::last_request( 'POST', '#^/stream/copy$#' );
		$this->assertNotNull( $copy );
		$this->assertSame( 'https://media.example.net/clip.mp4', $copy['json']['url'] );
		$this->assertGreaterThan( 0, Attachment::find_by_uid( $response->get_data()['uid'] ) );
	}

	public function test_import_invalid() {
		$this->login( 'author' );
		$this->assertErrorStatus( 400, $this->rest( 'POST', '/vbfc/v1/videos/import', array( 'uid' => 'nope' ) ) );
		$this->assertErrorStatus( 400, $this->rest( 'POST', '/vbfc/v1/videos/import', array( 'url' => 'javascript:alert(1)' ) ) );
		$this->assertErrorStatus( 400, $this->rest( 'POST', '/vbfc/v1/videos/import', array() ) );
		$this->assertSame( 0, CF_Mock::count( 'POST' ) );
	}

	public function test_import_unknown_remote_uid() {
		$this->login( 'author' );
		CF_Mock::set_video( CF_Mock::UID_CLIP, 'missing' );
		$this->assertErrorStatus( 404, $this->rest( 'POST', '/vbfc/v1/videos/import', array( 'uid' => CF_Mock::UID_CLIP ) ) );
		$this->assertSame( 0, Attachment::find_by_uid( CF_Mock::UID_CLIP ) );
	}

	public function test_import_of_other_sites_video_requires_admin() {
		$other = 'cc22dd33ee44ff5566778899aabbccdd';
		CF_Mock::set_video( $other, 'ready', array( 'meta' => array( 'wp_site' => 'https://another-site.example' ) ) );

		$this->login( 'author' );
		$this->assertErrorStatus( 403, $this->rest( 'POST', '/vbfc/v1/videos/import', array( 'uid' => $other ) ) );
		$this->assertSame( 0, Attachment::find_by_uid( $other ), 'Authors cannot claim videos of other sites on the account' );

		$this->login( 'administrator' );
		$this->assertStatus( 200, $this->rest( 'POST', '/vbfc/v1/videos/import', array( 'uid' => $other ) ) );
	}

	public function test_import_rejects_trimmed_original() {
		$this->login();
		$id = $this->create_stream_attachment();
		update_post_meta( $id, '_vbfc_original_uid', CF_Mock::UID_PROCESSING );
		$this->assertErrorStatus( 409, $this->rest( 'POST', '/vbfc/v1/videos/import', array( 'uid' => CF_Mock::UID_PROCESSING ) ) );
		$this->assertSame( 0, Attachment::find_by_uid( CF_Mock::UID_PROCESSING ) );
	}

	public function test_list_hides_other_sites_videos_from_authors() {
		$this->login( 'author' );
		CF_Mock::respond(
			'GET',
			'#^/stream$#',
			200,
			array(
				'success' => true,
				'errors'  => array(),
				'result'  => array(
					array_merge( CF_Mock::video( CF_Mock::UID_READY ), array( 'meta' => array( 'wp_site' => 'https://another-site.example' ) ) ),
					CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ),
				),
				'total'   => 2,
			)
		);
		$data = $this->rest( 'GET', '/vbfc/v1/videos' )->get_data();
		$this->assertSame( array( CF_Mock::UID_PROCESSING ), wp_list_pluck( $data['videos'], 'uid' ) );

		$this->login( 'administrator' );
		$data = $this->rest( 'GET', '/vbfc/v1/videos' )->get_data();
		$this->assertCount( 2, $data['videos'] );
	}

	public function test_import_not_configured() {
		$this->unconfigure();
		$this->login( 'author' );
		$this->assertErrorStatus( 400, $this->rest( 'POST', '/vbfc/v1/videos/import', array( 'uid' => CF_Mock::UID_READY ) ), 'vbfc_not_configured' );
	}

	/* ----- GET /videos/{id} ----- */

	public function test_get_video_syncs_when_stale() {
		$this->login();
		$id = $this->create_stream_attachment();
		update_post_meta( $id, '_vbfc_synced_at', time() - 120 );
		CF_Mock::reset();
		$response = $this->rest( 'GET', '/vbfc/v1/videos/' . $id );
		$this->assertStatus( 200, $response );
		$this->assertSame( CF_Mock::UID_READY, $response->get_data()['uid'] );
		$this->assertSame( 1, CF_Mock::count( 'GET', '#^/stream/' . CF_Mock::UID_READY . '$#' ) );
	}

	public function test_get_video_fresh_does_not_sync() {
		$this->login();
		$id = $this->create_stream_attachment();
		update_post_meta( $id, '_vbfc_synced_at', time() );
		CF_Mock::reset();
		$this->assertStatus( 200, $this->rest( 'GET', '/vbfc/v1/videos/' . $id ) );
		$this->assertSame( 0, CF_Mock::count( 'GET' ) );
	}

	public function test_get_video_permissions() {
		$owner = $this->login( 'author' );
		$id    = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'author' => $owner ) );
		$this->login( 'author' );
		$this->assertForbidden( $this->rest( 'GET', '/vbfc/v1/videos/' . $id ) );
		wp_set_current_user( 0 );
		$this->assertForbidden( $this->rest( 'GET', '/vbfc/v1/videos/' . $id ) );
	}

	/* ----- POST /videos/{id} ----- */

	public function test_update_pushes_to_stream() {
		$this->login();
		$id = $this->create_stream_attachment();
		CF_Mock::reset();
		$response = $this->rest(
			'POST',
			'/vbfc/v1/videos/' . $id,
			array(
				'title'           => 'Sunrise <b>over</b> the ridge',
				'description'     => "00:00 Intro\n01:00 Summit",
				'privacy'         => Privacy::PRIVATE,
				'display_embed'   => false,
				'rating'          => 'PG-13',
				'thumbnail_time'  => 25.1,
				'allowed_origins' => array( 'example.org', 'cdn.example.org' ),
			)
		);
		$this->assertStatus( 200, $response );
		$data = $response->get_data();

		$post = get_post( $id );
		$this->assertSame( 'Sunrise over the ridge', wp_strip_all_tags( $post->post_title ) );
		$this->assertStringNotContainsString( '<b>', $post->post_title );
		$this->assertSame( "00:00 Intro\n01:00 Summit", $post->post_content );
		$this->assertSame( Privacy::PRIVATE, Attachment::get_privacy( $id ) );
		$this->assertSame( 'PG-13', get_post_meta( $id, '_vbfc_rating', true ) );
		$this->assertFalse( (bool) get_post_meta( $id, '_vbfc_display_embed', true ) );
		$this->assertStringContainsString( 'Summit', get_post_meta( $id, '_vbfc_chapters_vtt', true ), 'Chapters VTT is regenerated from the description' );

		$this->assertSame( Privacy::PRIVATE, $data['privacy'] );
		$this->assertTrue( $data['is_private'] );
		$this->assertSame( 'PG-13', $data['rating'] );
		$this->assertFalse( $data['display_embed'] );
		$this->assertCount( 2, $data['chapters'] );

		$push = CF_Mock::last_request( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#' );
		$this->assertNotNull( $push, 'Changes are pushed to Cloudflare' );
		$this->assertSame( 'Sunrise over the ridge', wp_strip_all_tags( $push['json']['meta']['name'] ) );
		$this->assertSame( "00:00 Intro\n01:00 Summit", $push['json']['meta']['description'] );
		$this->assertTrue( $push['json']['requireSignedURLs'] );
		$this->assertEqualsWithDelta( 25.1 / 125.5, $push['json']['thumbnailTimestampPct'], 0.001 );
		$this->assertEqualsCanonicalizing( array( 'example.org', 'cdn.example.org' ), $push['json']['allowedOrigins'] );
		$this->assertTrue( (bool) get_post_meta( $id, '_vbfc_require_signed', true ) );
	}

	public function test_update_site_default_privacy_resolves_site_setting() {
		$this->login();
		$this->configure( array( 'private_for_site' => true ) );
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PUBLIC ) );
		CF_Mock::reset();
		$this->assertStatus( 200, $this->rest( 'POST', '/vbfc/v1/videos/' . $id, array( 'privacy' => Privacy::SITE_DEFAULT ) ) );
		$this->assertTrue( CF_Mock::last_request( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#' )['json']['requireSignedURLs'] );

		$this->assertStatus( 200, $this->rest( 'POST', '/vbfc/v1/videos/' . $id, array( 'privacy' => Privacy::PUBLIC ) ) );
		$this->assertFalse( CF_Mock::last_request( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#' )['json']['requireSignedURLs'] );
	}

	public function test_update_rejects_invalid_rating() {
		$this->login();
		$id       = $this->create_stream_attachment();
		$response = $this->rest( 'POST', '/vbfc/v1/videos/' . $id, array( 'rating' => 'NC-17<script>' ) );
		if ( 200 === $response->get_status() ) {
			$this->assertNotSame( 'NC-17<script>', get_post_meta( $id, '_vbfc_rating', true ) );
		} else {
			$this->assertSame( 400, $response->get_status() );
		}
		$this->assertContains( (string) get_post_meta( $id, '_vbfc_rating', true ), array( '', 'G', 'PG-13', 'R-17', 'X-18' ) );
	}

	public function test_update_allow_download_toggles_downloads() {
		$this->login();
		$id = $this->create_stream_attachment();
		CF_Mock::reset();
		$this->assertStatus( 200, $this->rest( 'POST', '/vbfc/v1/videos/' . $id, array( 'allow_download' => true ) ) );
		$this->assertSame( 1, CF_Mock::count( 'POST', '#^/stream/' . CF_Mock::UID_READY . '/downloads$#' ) );
		$this->assertTrue( (bool) get_post_meta( $id, '_vbfc_allow_download', true ) );

		$this->assertStatus( 200, $this->rest( 'POST', '/vbfc/v1/videos/' . $id, array( 'allow_download' => false ) ) );
		$this->assertSame( 1, CF_Mock::count( 'DELETE', '#^/stream/' . CF_Mock::UID_READY . '/downloads$#' ) );
		$this->assertFalse( (bool) get_post_meta( $id, '_vbfc_allow_download', true ) );
	}

	public function test_update_allow_download_blocked_by_site_switch() {
		$this->login();
		$this->configure( array( 'download_disabled' => true ) );
		$id = $this->create_stream_attachment();
		CF_Mock::reset();
		$this->rest( 'POST', '/vbfc/v1/videos/' . $id, array( 'allow_download' => true ) );
		$this->assertSame( 0, CF_Mock::count( 'POST', '#/downloads$#' ) );
	}

	public function test_update_poster_id() {
		$this->login();
		$id       = $this->create_stream_attachment();
		$poster   = self::factory()->attachment->create_object(
			array(
				'file'           => 'poster.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$response = $this->rest( 'POST', '/vbfc/v1/videos/' . $id, array( 'poster_id' => $poster ) );
		$this->assertStatus( 200, $response );
		$this->assertSame( $poster, (int) get_post_meta( $id, '_vbfc_poster_id', true ) );
		$this->assertSame( $poster, (int) $response->get_data()['poster_id'] );
	}

	public function test_update_permissions() {
		$owner = $this->login( 'author' );
		$id    = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'author' => $owner ) );
		$this->login( 'contributor' );
		$this->assertForbidden( $this->rest( 'POST', '/vbfc/v1/videos/' . $id, array( 'title' => 'Hacked' ) ) );
		$this->assertNotSame( 'Hacked', get_post( $id )->post_title );
		$this->assertSame( 0, CF_Mock::count( 'POST', '#^/stream/[a-f0-9]{32}$#' ) );
	}

	public function test_update_not_configured() {
		$this->login();
		$id = $this->create_stream_attachment();
		$this->unconfigure();
		$this->assertErrorStatus( 400, $this->rest( 'POST', '/vbfc/v1/videos/' . $id, array( 'title' => 'x' ) ), 'vbfc_not_configured' );
	}

	public function test_update_api_error_is_reported() {
		$this->login();
		$id = $this->create_stream_attachment();
		CF_Mock::respond( 'POST', '#^/stream/[a-f0-9]{32}$#', 403, CF_Mock::fixture( 'error-auth' ) );
		$response = $this->rest( 'POST', '/vbfc/v1/videos/' . $id, array( 'title' => 'x' ) );
		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
	}

	/* ----- DELETE /videos/{id} ----- */

	public function test_delete() {
		$this->login();
		$id = $this->create_stream_attachment();
		CF_Mock::reset();
		$response = $this->rest( 'DELETE', '/vbfc/v1/videos/' . $id );
		$this->assertStatus( 200, $response );
		$this->assertTrue( $response->get_data()['deleted'] );
		$this->assertNull( get_post( $id ) );
		$this->assertSame( 1, CF_Mock::count( 'DELETE', '#^/stream/' . CF_Mock::UID_READY . '$#' ) );
	}

	public function test_delete_permissions() {
		$owner = $this->login( 'author' );
		$id    = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'author' => $owner ) );
		$this->login( 'author' );
		$this->assertForbidden( $this->rest( 'DELETE', '/vbfc/v1/videos/' . $id ) );
		$this->assertNotNull( get_post( $id ) );
	}

	/* ----- GET /videos/{id}/status ----- */

	public function test_status_forces_sync() {
		$this->login();
		$id = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		update_post_meta( $id, '_vbfc_synced_at', time() );
		CF_Mock::reset();
		CF_Mock::set_video( CF_Mock::UID_PROCESSING, 'ready' );

		$response = $this->rest( 'GET', '/vbfc/v1/videos/' . $id . '/status' );
		$this->assertStatus( 200, $response );
		$data = $response->get_data();
		foreach ( array( 'status', 'pct', 'ready', 'error', 'duration', 'poster' ) as $key ) {
			$this->assertArrayHasKey( $key, $data );
		}
		$this->assertSame( 'ready', $data['status'] );
		$this->assertTrue( $data['ready'] );
		$this->assertSame( 1, CF_Mock::count( 'GET', '#^/stream/' . CF_Mock::UID_PROCESSING . '$#' ) );
	}

	/* ----- POST /videos/{id}/promote ----- */

	public function test_promote() {
		$this->login();
		add_filter( 'vbfc_use_copy_upload', '__return_true' );
		$id       = $this->create_local_video();
		$response = $this->rest( 'POST', '/vbfc/v1/videos/' . $id . '/promote' );
		$this->assertStatus( 200, $response );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $response->get_data()['uid'] );
		$this->assertSame( $response->get_data()['uid'], Attachment::get_uid( $id ) );
	}

	public function test_promote_permissions() {
		$owner = $this->login( 'author' );
		$id    = $this->create_local_video( array( 'post_author' => $owner ) );
		$this->login( 'contributor' );
		$this->assertForbidden( $this->rest( 'POST', '/vbfc/v1/videos/' . $id . '/promote' ) );
		$this->assertSame( 0, CF_Mock::count( 'POST' ) );
	}

	/* ----- clip / restore ----- */

	public function test_clip_and_restore() {
		$this->login();
		$id = $this->create_stream_attachment();
		CF_Mock::reset();

		$response = $this->rest(
			'POST',
			'/vbfc/v1/videos/' . $id . '/clip',
			array(
				'start' => 2,
				'end'   => 10,
			)
		);
		$this->assertStatus( 200, $response );
		$clip = CF_Mock::last_request( 'POST', '#^/stream/clip$#' );
		$this->assertSame( CF_Mock::UID_READY, $clip['json']['clippedFromVideoUID'] );
		$this->assertEquals( 2, $clip['json']['startTimeSeconds'] );
		$this->assertEquals( 10, $clip['json']['endTimeSeconds'] );

		$this->assertSame( CF_Mock::UID_CLIP, Attachment::get_uid( $id ) );
		$this->assertSame( CF_Mock::UID_READY, get_post_meta( $id, '_vbfc_original_uid', true ) );
		$this->assertNotSame( 'ready', get_post_meta( $id, '_vbfc_status', true ) );
		$data = $response->get_data();
		$this->assertSame( CF_Mock::UID_CLIP, $data['uid'] );
		$this->assertSame( CF_Mock::UID_READY, $data['original_uid'] );
		$this->assertSame( $id, Attachment::find_by_uid( CF_Mock::UID_CLIP ) );

		// A second trim keeps the very first original.
		$this->rest(
			'POST',
			'/vbfc/v1/videos/' . $id . '/clip',
			array(
				'start' => 3,
				'end'   => 5,
			)
		);
		$this->assertSame( CF_Mock::UID_READY, get_post_meta( $id, '_vbfc_original_uid', true ) );

		CF_Mock::reset();
		$response = $this->rest( 'POST', '/vbfc/v1/videos/' . $id . '/restore' );
		$this->assertStatus( 200, $response );
		$this->assertSame( CF_Mock::UID_READY, Attachment::get_uid( $id ) );
		$this->assertSame( '', (string) get_post_meta( $id, '_vbfc_original_uid', true ) );
		$this->assertSame( 1, CF_Mock::count( 'DELETE', '#^/stream/' . CF_Mock::UID_CLIP . '$#' ), 'The clip is deleted on restore' );
		$this->assertSame( CF_Mock::UID_READY, $response->get_data()['uid'] );
	}

	public function test_trim_protects_original_and_restore_rebuilds_side_effects() {
		$this->login();
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PUBLIC ) );
		update_post_meta( $id, '_vbfc_allow_download', true );
		CF_Mock::reset();

		$this->rest(
			'POST',
			'/vbfc/v1/videos/' . $id . '/clip',
			array(
				'start' => 2,
				'end'   => 10,
			)
		);
		$signed = CF_Mock::last_request( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#' );
		$this->assertNotNull( $signed, 'The untrimmed original is updated on Stream' );
		$this->assertTrue( $signed['json']['requireSignedURLs'], 'The trimmed-out footage is not left publicly playable' );

		// The clip finished processing.
		update_post_meta( $id, '_vbfc_status', 'ready' );
		update_post_meta( $id, '_vbfc_ready', true );
		update_post_meta( $id, '_vbfc_ready_uid', CF_Mock::UID_CLIP );
		CF_Mock::reset();
		CF_Mock::set_video( CF_Mock::UID_READY, 'ready', array( 'requireSignedURLs' => true ) );

		$this->assertStatus( 200, $this->rest( 'POST', '/vbfc/v1/videos/' . $id . '/restore' ) );
		$this->assertSame( CF_Mock::UID_READY, get_post_meta( $id, '_vbfc_ready_uid', true ), 'Restoring runs the ready side effects again' );
		$this->assertNotEmpty( get_post_meta( $id, '_vbfc_captions', true ), 'Captions of the original are cached again' );
		$this->assertSame( 1, CF_Mock::count( 'POST', '#^/stream/' . CF_Mock::UID_READY . '/downloads$#' ), 'Downloads are re-enabled' );
		$unsign = CF_Mock::last_request( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#' );
		$this->assertNotNull( $unsign );
		$this->assertFalse( $unsign['json']['requireSignedURLs'], 'The restored public video is public again' );
	}

	/**
	 * Trim a public video while Cloudflare rejects updates of the original.
	 *
	 * @return int Attachment id.
	 */
	private function trim_with_failing_original_update() {
		$this->login();
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PUBLIC ) );
		CF_Mock::reset();
		CF_Mock::respond( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#', 503, CF_Mock::error_envelope( 10002, 'Service unavailable' ) );

		$response = $this->rest(
			'POST',
			'/vbfc/v1/videos/' . $id . '/clip',
			array(
				'start' => 2,
				'end'   => 10,
			)
		);
		$this->assertStatus( 200, $response, 'The trim itself succeeds' );
		$this->assertSame( CF_Mock::UID_CLIP, Attachment::get_uid( $id ) );
		return $id;
	}

	public function test_trim_original_protection_retries_until_confirmed() {
		$hook = VideoBlockForCloudflare\Rest\Videos_Controller::PROTECT_ORIGINAL_HOOK;
		$meta = VideoBlockForCloudflare\Rest\Videos_Controller::PROTECT_PENDING_META;
		$id   = $this->trim_with_failing_original_update();

		$this->assertGreaterThan( 0, CF_Mock::count( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#' ), 'The lock-down was attempted' );
		$pending = get_post_meta( $id, $meta, true );
		$this->assertSame( CF_Mock::UID_READY, $pending['uid'], 'The failed lock-down is persisted' );
		$this->assertSame( 1, $pending['attempts'] );
		$first = wp_next_scheduled( $hook, array( $id ) );
		$this->assertNotFalse( $first, 'A retry is scheduled' );

		// The retry fails again: it backs off further.
		do_action( $hook, $id );
		$pending = get_post_meta( $id, $meta, true );
		$this->assertSame( 2, $pending['attempts'] );
		$this->assertGreaterThan( $first, wp_next_scheduled( $hook, array( $id ) ), 'Retries back off' );

		// Cloudflare recovers.
		CF_Mock::reset();
		do_action( $hook, $id );
		$signed = CF_Mock::last_request( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#' );
		$this->assertNotNull( $signed );
		$this->assertTrue( $signed['json']['requireSignedURLs'] );
		$this->assertSame( '', get_post_meta( $id, $meta, true ), 'Confirmed lock-down clears the pending flag' );
		$this->assertFalse( wp_next_scheduled( $hook, array( $id ) ), 'No retry left once confirmed' );
	}

	public function test_trim_after_interrupted_trim_still_protects_original() {
		$hook = VideoBlockForCloudflare\Rest\Videos_Controller::PROTECT_ORIGINAL_HOOK;
		$meta = VideoBlockForCloudflare\Rest\Videos_Controller::PROTECT_PENDING_META;
		$this->login();
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PUBLIC ) );

		// A first trim died after recording the original but before the uid
		// switch; its queued lock-down then found nothing to protect.
		update_post_meta( $id, '_vbfc_original_uid', CF_Mock::UID_READY );
		do_action( $hook, $id );
		$this->assertSame( '', get_post_meta( $id, $meta, true ) );

		CF_Mock::reset();
		$response = $this->rest(
			'POST',
			'/vbfc/v1/videos/' . $id . '/clip',
			array(
				'start' => 2,
				'end'   => 10,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertNotSame( CF_Mock::UID_READY, get_post_meta( $id, '_vbfc_uid', true ), 'Switched to the clip' );
		$this->assertSame( CF_Mock::UID_READY, get_post_meta( $id, '_vbfc_original_uid', true ) );
		$this->assertSame( 0, CF_Mock::count( 'DELETE', '#^/stream/' . CF_Mock::UID_READY . '$#' ), 'The original is not deleted as a superseded clip' );
		$signed = CF_Mock::last_request( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#' );
		$this->assertNotNull( $signed, 'The original is locked down' );
		$this->assertTrue( $signed['json']['requireSignedURLs'] );
	}

	public function test_trim_original_protection_requires_confirmation() {
		$hook = VideoBlockForCloudflare\Rest\Videos_Controller::PROTECT_ORIGINAL_HOOK;
		$meta = VideoBlockForCloudflare\Rest\Videos_Controller::PROTECT_PENDING_META;
		$this->login();
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PUBLIC ) );
		CF_Mock::reset();
		$unconfirmed                      = CF_Mock::video( CF_Mock::UID_READY );
		$unconfirmed['requireSignedURLs'] = false;
		CF_Mock::respond( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#', 200, CF_Mock::envelope( $unconfirmed ) );

		$this->rest(
			'POST',
			'/vbfc/v1/videos/' . $id . '/clip',
			array(
				'start' => 2,
				'end'   => 10,
			)
		);
		$this->assertTrue( VideoBlockForCloudflare\Rest\Videos_Controller::protection_pending( $id ), 'An unconfirmed lock-down stays pending' );
		$this->assertNotFalse( wp_next_scheduled( $hook, array( $id ) ) );
		$this->assertSame( CF_Mock::UID_READY, get_post_meta( $id, $meta, true )['uid'] );
	}

	public function test_trim_original_protection_survives_lost_retry_event() {
		$hook = VideoBlockForCloudflare\Rest\Videos_Controller::PROTECT_ORIGINAL_HOOK;
		$id   = $this->trim_with_failing_original_update();

		// The retry event is lost (e.g. plugin deactivated and reactivated).
		wp_clear_scheduled_hook( $hook, array( $id ) );
		do_action( 'vbfc_daily' );
		$this->assertNotFalse( wp_next_scheduled( $hook, array( $id ) ), 'The daily sweep reschedules pending lock-downs' );

		CF_Mock::reset();
		do_action( $hook, $id );
		$this->assertFalse( VideoBlockForCloudflare\Rest\Videos_Controller::protection_pending( $id ) );
	}

	public function test_restore_clears_pending_protection() {
		$hook = VideoBlockForCloudflare\Rest\Videos_Controller::PROTECT_ORIGINAL_HOOK;
		$id   = $this->trim_with_failing_original_update();

		CF_Mock::reset();
		$this->assertStatus( 200, $this->rest( 'POST', '/vbfc/v1/videos/' . $id . '/restore' ) );
		$this->assertFalse( VideoBlockForCloudflare\Rest\Videos_Controller::protection_pending( $id ), 'The restored original is the played video again' );
		$this->assertFalse( wp_next_scheduled( $hook, array( $id ) ) );
	}

	public function test_missing_original_clears_pending_protection() {
		$hook = VideoBlockForCloudflare\Rest\Videos_Controller::PROTECT_ORIGINAL_HOOK;
		$id   = $this->trim_with_failing_original_update();
		CF_Mock::reset();
		CF_Mock::respond( 'POST', '#^/stream/' . CF_Mock::UID_READY . '$#', 404, CF_Mock::error_envelope( 10003, 'Not found' ) );
		do_action( $hook, $id );
		$this->assertFalse( VideoBlockForCloudflare\Rest\Videos_Controller::protection_pending( $id ), 'Nothing to protect once the original is gone' );
		$this->assertFalse( wp_next_scheduled( $hook, array( $id ) ) );
	}

	public function test_clip_validation() {
		$this->login();
		$id = $this->create_stream_attachment();
		$this->assertErrorStatus(
			400,
			$this->rest(
				'POST',
				'/vbfc/v1/videos/' . $id . '/clip',
				array(
					'start' => 10,
					'end'   => 5,
				)
			)
		);
		$this->assertSame( 0, CF_Mock::count( 'POST', '#^/stream/clip$#' ) );
	}

	public function test_restore_without_original() {
		$this->login();
		$id = $this->create_stream_attachment();
		$this->assertErrorStatus( 400, $this->rest( 'POST', '/vbfc/v1/videos/' . $id . '/restore' ) );
	}

	/* ----- GET /videos/{id}/download ----- */

	public function test_download() {
		$this->login();
		$id       = $this->create_stream_attachment();
		$response = $this->rest( 'GET', '/vbfc/v1/videos/' . $id . '/download' );
		$this->assertStatus( 200, $response );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'status', $data );
		$this->assertArrayHasKey( 'url', $data );
		$this->assertStringEndsWith( '/downloads/default.mp4', $data['url'] );
	}

	/* ----- route inventory ----- */

	public function test_routes_registered() {
		$routes = array_keys( $this->rest_server()->get_routes() );
		$paths  = array(
			'/vbfc/v1/videos',
			'/vbfc/v1/videos/import',
			'/vbfc/v1/videos/12',
			'/vbfc/v1/videos/12/status',
			'/vbfc/v1/videos/12/promote',
			'/vbfc/v1/videos/12/clip',
			'/vbfc/v1/videos/12/restore',
			'/vbfc/v1/videos/12/download',
		);
		foreach ( $paths as $path ) {
			$matched = false;
			foreach ( $routes as $route ) {
				if ( preg_match( '@^' . $route . '$@i', $path ) ) {
					$matched = true;
					break;
				}
			}
			$this->assertTrue( $matched, "A route matches $path" );
		}
	}
}
