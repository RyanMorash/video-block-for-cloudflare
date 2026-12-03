<?php
/**
 * Access_Control (spec §4.5) and the playback token endpoint (spec §4.4 /token).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Access_Control;
use VideoBlockForCloudflare\Privacy;

/**
 * @covers \VideoBlockForCloudflare\Access_Control
 * @covers \VideoBlockForCloudflare\Rest\Token_Controller
 */
class AccessControlTest extends VBFC_TestCase {

	const UID = CF_Mock::UID_READY;

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Access_Control', 'Attachment', 'Privacy' );
		update_option( 'blog_public', 1 );
	}

	/**
	 * Block markup embedding a uid.
	 *
	 * @param string $uid Uid.
	 * @return string
	 */
	private static function block( $uid = self::UID ) {
		return '<!-- wp:vbfc/video {"uid":"' . $uid . '","id":0} /-->';
	}

	/**
	 * A private Stream attachment for UID.
	 *
	 * @return int
	 */
	private function private_video() {
		return $this->create_stream_attachment( self::UID, array( 'privacy' => Privacy::PRIVATE ) );
	}

	/* ----- get_post_uids ----- */

	public function test_get_post_uids_from_blocks_shortcodes_and_urls() {
		$second  = 'aa11bb22cc33dd44ee55ff6677889900';
		$third   = 'bb11bb22cc33dd44ee55ff6677889900';
		$fourth  = 'cc11bb22cc33dd44ee55ff6677889900';
		$fifth   = 'dd11bb22cc33dd44ee55ff6677889900';
		$content = self::block()
			. "\n[vbfc $second]\n"
			. '[cloudflare_stream uid="' . $third . '"]' . "\n"
			. "<p>https://customer-abc.cloudflarestream.com/$fourth/watch</p>\n"
			. '<!-- wp:vbfc/playlist {"entries":[{"uid":"' . $fifth . '","title":"Five"}]} /-->';
		$post    = $this->create_post_with( $content );
		$uids    = Access_Control::get_post_uids( $post );
		foreach ( array( self::UID, $second, $third, $fourth, $fifth ) as $uid ) {
			$this->assertContains( $uid, $uids );
		}
	}

	public function test_get_post_uids_resolves_reusable_blocks() {
		$reusable = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => self::block(),
			)
		);
		$post     = $this->create_post_with( '<!-- wp:block {"ref":' . $reusable . '} /-->' );
		$this->assertContains( self::UID, Access_Control::get_post_uids( $post ) );
	}

	public function test_get_post_uids_is_cached_and_invalidated_on_save() {
		$post = $this->create_post_with( 'nothing' );
		$this->assertSame( array(), array_values( Access_Control::get_post_uids( $post ) ) );
		$this->assertNotFalse( get_transient( 'vbfc_uids_' . $post ) );

		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => self::block(),
			)
		);
		$this->assertContains( self::UID, Access_Control::get_post_uids( $post ), 'save_post clears the cache' );
	}

	/* ----- can_view_uid ----- */

	public function test_public_video_is_viewable_by_anyone() {
		$this->create_stream_attachment( self::UID, array( 'privacy' => Privacy::PUBLIC ) );
		$this->assertTrue( Access_Control::can_view_uid( self::UID ) );
		$this->assertFalse( Access_Control::is_uid_private( self::UID ) );
	}

	public function test_private_video_denied_to_anonymous_without_post() {
		$this->private_video();
		$this->assertTrue( Access_Control::is_uid_private( self::UID ) );
		$this->assertFalse( Access_Control::can_view_uid( self::UID ) );
	}

	public function test_private_video_allowed_for_uploaders() {
		$this->private_video();
		$this->login( 'author' );
		$this->assertTrue( Access_Control::can_view_uid( self::UID ) );
		$this->login( 'subscriber' );
		$this->assertFalse( Access_Control::can_view_uid( self::UID ) );
	}

	public function test_private_video_allowed_via_published_embedding_post() {
		$this->private_video();
		$post = $this->create_post_with( self::block() );
		$this->assertTrue( Access_Control::can_view_uid( self::UID, $post ) );
	}

	public function test_private_video_denied_when_post_does_not_embed_it() {
		$this->private_video();
		$post = $this->create_post_with( self::block( 'aa11bb22cc33dd44ee55ff6677889900' ) );
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $post ) );
	}

	public function test_private_video_denied_for_unpublished_post() {
		$this->private_video();
		$post = $this->create_post_with( self::block(), array( 'post_status' => 'draft' ) );
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $post ) );

		$private = $this->create_post_with( self::block(), array( 'post_status' => 'private' ) );
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $private ) );

		// A user who can read the private post may watch.
		$this->login( 'editor' );
		$this->assertTrue( Access_Control::can_view_uid( self::UID, $private ) );
	}

	public function test_private_video_denied_for_password_protected_post() {
		$this->private_video();
		$post = $this->create_post_with( self::block(), array( 'post_password' => 'hunter2' ) );
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $post ) );
	}

	public function test_unknown_uid_uses_site_default() {
		$unknown = 'ee11bb22cc33dd44ee55ff6677889900';
		$this->configure( array( 'private_for_site' => false ) );
		$this->assertFalse( Access_Control::is_uid_private( $unknown ) );
		$this->assertTrue( Access_Control::can_view_uid( $unknown ) );

		$this->configure( array( 'private_for_site' => true ) );
		$this->assertTrue( Access_Control::is_uid_private( $unknown ) );
		$this->assertFalse( Access_Control::can_view_uid( $unknown ) );
	}

	public function test_site_default_attachment_follows_site_setting() {
		$this->create_stream_attachment( self::UID, array( 'privacy' => Privacy::SITE_DEFAULT ) );
		$this->configure( array( 'private_for_site' => true ) );
		$this->assertTrue( Access_Control::is_uid_private( self::UID ) );
		$this->configure( array( 'private_for_site' => false ) );
		$this->assertFalse( Access_Control::is_uid_private( self::UID ) );
	}

	public function test_filter() {
		$this->private_video();
		$args = null;
		add_filter(
			'vbfc_can_view_video',
			static function ( $can, $uid, $post_id ) use ( &$args ) {
				$args = array( $can, $uid, $post_id );
				return true;
			},
			10,
			3
		);
		$this->assertTrue( Access_Control::can_view_uid( self::UID, 0 ) );
		$this->assertSame( array( false, self::UID, 0 ), $args );
	}

	/* ----- POST /token ----- */

	public function test_token_for_private_video_via_post() {
		$this->require_classes( 'Rest\Token_Controller' );
		$this->install_signing_key();
		$this->private_video();
		$post = $this->create_post_with( self::block() );

		$response = $this->rest(
			'POST',
			'/vbfc/v1/token',
			array(
				'uid'     => self::UID,
				'post_id' => $post,
			)
		);
		$this->assertStatus( 200, $response );
		$data = $response->get_data();
		foreach ( array( 'token', 'expires', 'hls', 'poster', 'thumbnail' ) as $key ) {
			$this->assertArrayHasKey( $key, $data );
		}

		$jwt = $this->decode_jwt( $data['token'] );
		$this->assertSame( self::UID, $jwt['claims']['sub'] );
		$this->assertSame( CF_Mock::SIGNING_KEY_ID, $jwt['header']['kid'] );
		$this->assertSame( 1, openssl_verify( $jwt['input'], $jwt['signature'], self::fixture_public_key(), OPENSSL_ALGO_SHA256 ) );
		$this->assertEquals( $jwt['claims']['exp'], $data['expires'] );

		$this->assertStringContainsString( $data['token'] . '/manifest/video.m3u8', $data['hls'] );
		$this->assertStringNotContainsString( '/' . self::UID . '/manifest', $data['hls'], 'Private HLS uses the token in place of the uid' );
		$this->assertStringContainsString( $data['token'], $data['thumbnail'] );
		$this->assertSame( 0, CF_Mock::count( 'POST', '#/token$#' ), 'Tokens are self-signed, not fetched from Cloudflare' );
	}

	public function test_token_denied_without_access() {
		$this->require_classes( 'Rest\Token_Controller' );
		$this->install_signing_key();
		$this->private_video();
		$other    = $this->create_post_with( 'nothing here' );
		$response = $this->rest(
			'POST',
			'/vbfc/v1/token',
			array(
				'uid'     => self::UID,
				'post_id' => $other,
			)
		);
		$this->assertErrorStatus( 403, $response );
		$this->assertArrayNotHasKey( 'token', (array) $response->get_data() );
	}

	public function test_token_denied_for_password_protected_post() {
		$this->require_classes( 'Rest\Token_Controller' );
		$this->install_signing_key();
		$this->private_video();
		$post = $this->create_post_with( self::block(), array( 'post_password' => 'secret' ) );
		$this->assertErrorStatus(
			403,
			$this->rest(
				'POST',
				'/vbfc/v1/token',
				array(
					'uid'     => self::UID,
					'post_id' => $post,
				)
			)
		);
	}

	public function test_token_for_editor_without_post() {
		$this->require_classes( 'Rest\Token_Controller' );
		$this->install_signing_key();
		$this->private_video();
		$this->login( 'author' );
		$this->assertStatus( 200, $this->rest( 'POST', '/vbfc/v1/token', array( 'uid' => self::UID ) ) );
	}

	public function test_token_rejects_invalid_uid() {
		$this->require_classes( 'Rest\Token_Controller' );
		$this->install_signing_key();
		$this->assertErrorStatus( 400, $this->rest( 'POST', '/vbfc/v1/token', array( 'uid' => '../../etc/passwd' ) ) );
	}

	public function test_token_rate_limited_per_ip() {
		$this->require_classes( 'Rest\Token_Controller' );
		$this->install_signing_key();
		$this->create_stream_attachment( self::UID, array( 'privacy' => Privacy::PUBLIC ) );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		$statuses               = array();
		for ( $i = 0; $i < 62; $i++ ) {
			$statuses[] = $this->rest( 'POST', '/vbfc/v1/token', array( 'uid' => self::UID ) )->get_status();
		}
		$this->assertNotContains( 429, array_slice( $statuses, 0, 60 ), 'The first 60 requests per minute are allowed' );
		$this->assertSame( 429, end( $statuses ) );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
		$this->assertNotSame( 429, $this->rest( 'POST', '/vbfc/v1/token', array( 'uid' => self::UID ) )->get_status(), 'Limits are per IP' );
		unset( $_SERVER['REMOTE_ADDR'] );
	}
}
