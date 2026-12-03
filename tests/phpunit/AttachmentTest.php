<?php
/**
 * Attachment data model (spec §4.1).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Attachment;
use VideoBlockForCloudflare\Privacy;
use VideoBlockForCloudflare\Utils;

/**
 * @covers \VideoBlockForCloudflare\Attachment
 */
class AttachmentTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Attachment', 'Utils', 'Privacy' );
	}

	public function test_mime_constant() {
		$this->assertSame( 'video/cloudflare-stream', VBFC_MIME_TYPE );
	}

	public function test_create_for_uid() {
		$id   = $this->create_stream_attachment(
			CF_Mock::UID_READY,
			array(
				'title'       => 'Trail run',
				'description' => 'Morning trail run.',
			)
		);
		$post = get_post( $id );
		$this->assertSame( 'attachment', $post->post_type );
		$this->assertSame( VBFC_MIME_TYPE, $post->post_mime_type );
		$this->assertSame( Utils::watch_url( CF_Mock::UID_READY ), $post->guid );
		$this->assertSame( 'Trail run', $post->post_title );
		$this->assertSame( 'Morning trail run.', $post->post_content );
		$this->assertSame( CF_Mock::UID_READY, get_post_meta( $id, '_vbfc_uid', true ) );
		$this->assertSame( CF_Mock::UID_READY, Attachment::get_uid( $id ) );
		$this->assertSame( $id, Attachment::find_by_uid( CF_Mock::UID_READY ) );
		$this->assertSame( Privacy::SITE_DEFAULT, Attachment::get_privacy( $id ) );
	}

	public function test_create_for_uid_uses_remote_name_when_no_title() {
		$id = $this->create_stream_attachment( CF_Mock::UID_READY );
		$this->assertSame( 'Mountain sunrise timelapse', get_post( $id )->post_title );
	}

	public function test_create_for_uid_args() {
		$parent = self::factory()->post->create();
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$id     = $this->create_stream_attachment(
			CF_Mock::UID_READY,
			array(
				'post_parent' => $parent,
				'privacy'     => Privacy::PRIVATE,
				'author'      => $author,
			)
		);
		$post   = get_post( $id );
		$this->assertSame( $parent, (int) $post->post_parent );
		$this->assertSame( $author, (int) $post->post_author );
		$this->assertSame( Privacy::PRIVATE, Attachment::get_privacy( $id ) );
		$this->assertTrue( Attachment::is_private( $id ) );
	}

	public function test_find_by_uid_unknown() {
		$this->assertSame( 0, Attachment::find_by_uid( CF_Mock::UID_CLIP ) );
		$this->assertSame( 0, Attachment::find_by_uid( 'not-a-uid' ) );
	}

	public function test_get_uid_for_non_stream_attachment() {
		$this->assertSame( '', Attachment::get_uid( $this->create_local_video() ) );
	}

	public function test_apply_remote_ready() {
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'title' => 'Keep me' ), CF_Mock::video( CF_Mock::UID_READY, 'processing' ) );
		Attachment::apply_remote( $id, CF_Mock::video( CF_Mock::UID_READY ) );

		$this->assertSame( 'ready', get_post_meta( $id, '_vbfc_status', true ) );
		$this->assertEquals( 100, get_post_meta( $id, '_vbfc_pct', true ) );
		$this->assertTrue( (bool) get_post_meta( $id, '_vbfc_ready', true ) );
		$this->assertEquals( 125.5, get_post_meta( $id, '_vbfc_duration', true ) );
		$this->assertEquals( 1920, get_post_meta( $id, '_vbfc_width', true ) );
		$this->assertEquals( 1080, get_post_meta( $id, '_vbfc_height', true ) );
		$this->assertEquals( 48123456, get_post_meta( $id, '_vbfc_size', true ) );
		$this->assertEquals( 0.1, get_post_meta( $id, '_vbfc_thumbnail_pct', true ) );
		$this->assertFalse( (bool) get_post_meta( $id, '_vbfc_require_signed', true ) );
		$this->assertEqualsWithDelta( time(), (int) get_post_meta( $id, '_vbfc_synced_at', true ), 5 );
		$this->assertSame( 'Keep me', get_post( $id )->post_title, 'meta.name only fills an empty title' );

		$meta = wp_get_attachment_metadata( $id );
		$this->assertEquals( 1920, $meta['width'] );
		$this->assertEquals( 1080, $meta['height'] );
		$this->assertEqualsWithDelta( 125.5, $meta['length'], 1 );
		$this->assertSame( '2:05', $meta['length_formatted'] );
	}

	public function test_apply_remote_processing() {
		$id = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array(), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		$this->assertSame( 'inprogress', get_post_meta( $id, '_vbfc_status', true ) );
		$this->assertEquals( 42.5, get_post_meta( $id, '_vbfc_pct', true ) );
		$this->assertFalse( (bool) get_post_meta( $id, '_vbfc_ready', true ) );
		$this->assertEquals( -1, get_post_meta( $id, '_vbfc_duration', true ) );
	}

	public function test_apply_remote_error() {
		$id = $this->create_stream_attachment( CF_Mock::UID_ERROR, array(), CF_Mock::video( CF_Mock::UID_ERROR, 'error' ) );
		$this->assertSame( 'error', get_post_meta( $id, '_vbfc_status', true ) );
		$this->assertStringContainsString( 'ERR_NON_VIDEO', get_post_meta( $id, '_vbfc_error', true ) );
	}

	public function test_apply_remote_fills_empty_title() {
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'title' => 'x' ) );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => '',
			)
		);
		Attachment::apply_remote( $id, CF_Mock::video( CF_Mock::UID_READY ) );
		$this->assertSame( 'Mountain sunrise timelapse', get_post( $id )->post_title );
	}

	public function test_sync() {
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array(), CF_Mock::video( CF_Mock::UID_READY, 'processing' ) );
		CF_Mock::reset();
		$result = Attachment::sync( $id );
		$this->assertIsArray( $result );
		$this->assertSame( 1, CF_Mock::count( 'GET', '#^/stream/' . CF_Mock::UID_READY . '$#' ) );
		$this->assertSame( 'ready', get_post_meta( $id, '_vbfc_status', true ) );
	}

	public function test_sync_error() {
		$id = $this->create_stream_attachment( CF_Mock::UID_READY );
		CF_Mock::set_video( CF_Mock::UID_READY, 'missing' );
		$this->assertWPErrorStatus( 404, Attachment::sync( $id ) );
	}

	public function test_to_rest_shape() {
		$this->login();
		$id   = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'description' => "00:00 Intro\n01:00 Middle" ) );
		$data = Attachment::to_rest( $id );

		$keys = array( 'id', 'uid', 'title', 'description', 'status', 'pct', 'error', 'ready', 'duration', 'width', 'height', 'size', 'privacy', 'is_private', 'allow_download', 'display_embed', 'rating', 'poster', 'poster_id', 'thumbnail_pct', 'hls', 'watch_url', 'allowed_origins', 'captions', 'chapters', 'original_uid', 'created', 'author', 'is_local' );
		foreach ( $keys as $key ) {
			$this->assertArrayHasKey( $key, $data, "to_rest() has $key" );
		}
		$this->assertSame( $id, $data['id'] );
		$this->assertSame( CF_Mock::UID_READY, $data['uid'] );
		$this->assertSame( 'ready', $data['status'] );
		$this->assertTrue( $data['ready'] );
		$this->assertSame( Privacy::SITE_DEFAULT, $data['privacy'] );
		$this->assertFalse( $data['is_private'] );
		$this->assertTrue( $data['display_embed'], 'display_embed defaults to true' );
		$this->assertSame( 0, $data['poster_id'] );
		$this->assertStringContainsString( '/thumbnails/', $data['poster'] );
		$this->assertSame( Utils::hls_url( CF_Mock::UID_READY ), $data['hls'] );
		$this->assertSame( Utils::watch_url( CF_Mock::UID_READY ), $data['watch_url'] );
		$this->assertFalse( $data['is_local'] );
		$this->assertIsArray( $data['captions'] );
		$this->assertIsArray( $data['allowed_origins'] );
		$this->assertSame( '', $data['original_uid'] );
		$this->assertIsArray( $data['chapters'] );
	}

	public function test_to_rest_private_has_no_hls() {
		$id   = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PRIVATE ) );
		$data = Attachment::to_rest( $id );
		$this->assertTrue( $data['is_private'] );
		$this->assertSame( Privacy::PRIVATE, $data['privacy'] );
		$this->assertSame( '', $data['hls'] );
	}

	public function test_to_rest_local_promoted() {
		$id = $this->create_local_video();
		update_post_meta( $id, '_vbfc_uid', CF_Mock::UID_READY );
		$data = Attachment::to_rest( $id );
		$this->assertTrue( $data['is_local'] );
		$this->assertSame( CF_Mock::UID_READY, $data['uid'] );
	}

	public function test_rest_field_on_media_endpoint() {
		$this->login();
		$id       = $this->create_stream_attachment();
		$response = $this->rest( 'GET', '/wp/v2/media/' . $id, array( 'context' => 'edit' ) );
		$this->assertStatus( 200, $response );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'vbfc', $data );
		$this->assertSame( CF_Mock::UID_READY, $data['vbfc']['uid'] );
	}

	public function test_rest_field_is_limited_for_visitors() {
		$private = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'privacy' => Privacy::PRIVATE ) );
		update_post_meta( $private, '_vbfc_original_uid', CF_Mock::UID_CLIP );
		$public = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array( 'privacy' => Privacy::PUBLIC ), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );

		$response = $this->rest( 'GET', '/wp/v2/media/' . $private );
		$this->assertStatus( 200, $response );
		$data = $response->get_data()['vbfc'];
		$this->assertSame( '', $data['uid'], 'Private uids are not published' );
		$this->assertTrue( $data['is_private'] );
		foreach ( array( 'original_uid', 'download_url', 'allowed_origins', 'captions', 'description', 'error', 'author' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $data );
		}

		$data = $this->rest( 'GET', '/wp/v2/media/' . $public )->get_data()['vbfc'];
		$this->assertSame( CF_Mock::UID_PROCESSING, $data['uid'] );

		// The Stream filters are ignored for visitors (no enumeration of private videos).
		$ids = wp_list_pluck(
			$this->rest(
				'GET',
				'/wp/v2/media',
				array(
					'vbfc_only'    => 1,
					'vbfc_privacy' => Privacy::PRIVATE,
				)
			)->get_data(),
			'id'
		);
		$this->assertContains( $public, array_map( 'intval', $ids ) );
	}

	public function test_edit_link_points_to_plugin_screen() {
		$id = $this->create_stream_attachment();
		$this->login();
		$this->assertStringContainsString( 'page=vbfc#/video/' . $id, (string) get_edit_post_link( $id, 'raw' ) );
	}

	public function test_rest_query_filters() {
		$this->login();
		$ready      = $this->create_stream_attachment( CF_Mock::UID_READY );
		$processing = $this->create_stream_attachment( CF_Mock::UID_PROCESSING, array( 'privacy' => Privacy::PRIVATE ), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		$local      = $this->create_local_video();

		$ids = function ( $params ) {
			$response = $this->rest( 'GET', '/wp/v2/media', array_merge( array( 'per_page' => 50 ), $params ) );
			$this->assertStatus( 200, $response );
			return array_map( 'intval', wp_list_pluck( $response->get_data(), 'id' ) );
		};

		$only = $ids( array( 'vbfc_only' => 1 ) );
		$this->assertContains( $ready, $only );
		$this->assertContains( $processing, $only );
		$this->assertNotContains( $local, $only );

		$locals = $ids( array( 'vbfc_local' => 1 ) );
		$this->assertContains( $local, $locals );
		$this->assertNotContains( $ready, $locals );

		$private = $ids(
			array(
				'vbfc_only'    => 1,
				'vbfc_privacy' => 1,
			)
		);
		$this->assertSame( array( $processing ), $private );

		$ready_only = $ids(
			array(
				'vbfc_only'   => 1,
				'vbfc_status' => 'ready',
			)
		);
		$this->assertSame( array( $ready ), $ready_only );

		$processing_only = $ids(
			array(
				'vbfc_only'   => 1,
				'vbfc_status' => 'processing',
			)
		);
		$this->assertSame( array( $processing ), $processing_only );
	}

	public function test_ajax_query_expands_video_type() {
		$args = apply_filters( 'ajax_query_attachments_args', array( 'post_mime_type' => 'video' ) );
		$this->assertContains( 'video', (array) $args['post_mime_type'] );
		$this->assertContains( VBFC_MIME_TYPE, (array) $args['post_mime_type'] );
	}

	public function test_ajax_query_vbfc_only() {
		$ready = $this->create_stream_attachment();
		$local = $this->create_local_video();
		// Core whitelists the query keys before the filter runs, so the flag is
		// available both in the args and in the raw request.
		$_REQUEST['query'] = array( 'vbfc_only' => 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$args              = apply_filters(
			'ajax_query_attachments_args',
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'vbfc_only'   => 1,
			)
		);
		unset( $_REQUEST['query'] );
		$query = new WP_Query(
			array_merge(
				$args,
				array(
					'fields'         => 'ids',
					'posts_per_page' => -1,
				)
			)
		);
		$ids   = array_map( 'intval', $query->posts );
		$this->assertContains( $ready, $ids );
		$this->assertNotContains( $local, $ids );
	}

	public function test_prepare_attachment_for_js() {
		$id   = $this->create_stream_attachment();
		$data = wp_prepare_attachment_for_js( $id );
		$this->assertSame( 'video', $data['type'] );
		$this->assertSame( 'cloudflare-stream', $data['subtype'] );
		$this->assertArrayHasKey( 'vbfc', $data );
		$this->assertSame( CF_Mock::UID_READY, $data['vbfc']['uid'] );
		$this->assertStringContainsString( '/thumbnails/', $data['image']['src'] );
		$this->assertStringContainsString( '/thumbnails/', $data['thumb']['src'] );
	}

	public function test_meta_is_registered() {
		// WP_UnitTestCase unregisters all meta keys after every test, so run the
		// init callbacks a fresh Attachment::register() adds.
		global $wp_filter;
		$before = isset( $wp_filter['init'] ) ? $wp_filter['init']->callbacks : array();
		( new Attachment() )->register();
		$after = isset( $wp_filter['init'] ) ? $wp_filter['init']->callbacks : array();
		foreach ( $after as $priority => $callbacks ) {
			foreach ( $callbacks as $key => $callback ) {
				if ( ! isset( $before[ $priority ][ $key ] ) ) {
					call_user_func( $callback['function'] );
					remove_action( 'init', $callback['function'], $priority );
				}
			}
		}
		$registered = get_registered_meta_keys( 'post', 'attachment' );
		foreach ( array( '_vbfc_uid', '_vbfc_status', '_vbfc_privacy', '_vbfc_duration', '_vbfc_rating', '_vbfc_chapters_vtt', '_vbfc_original_uid', '_vbfc_captions' ) as $key ) {
			$this->assertArrayHasKey( $key, $registered, "$key is registered" );
		}
	}
}
