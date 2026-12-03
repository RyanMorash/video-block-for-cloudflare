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

	public function test_revision_and_autosave_ids_do_not_grant_access() {
		$this->private_video();
		$post = $this->create_post_with( 'Nothing yet' );
		// An autosave / revision holding a private video that was never published.
		$revision = self::factory()->post->create(
			array(
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => $post,
				'post_name'    => $post . '-autosave-v1',
				'post_content' => self::block(),
			)
		);
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $revision ) );
		$this->login( 'subscriber' );
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $revision ), 'read_post on a revision maps to the parent: must not be enough' );
	}

	public function test_revision_of_password_protected_post_does_not_bypass_password() {
		$this->private_video();
		$post     = $this->create_post_with( self::block(), array( 'post_password' => 'hunter2' ) );
		$revision = self::factory()->post->create(
			array(
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => $post,
				'post_content' => self::block(),
			)
		);
		$this->login( 'subscriber' );
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $revision ) );
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $post ) );
	}

	public function test_contributor_draft_does_not_grant_access() {
		$this->private_video();
		$contributor = $this->login( 'contributor' );
		$draft       = $this->create_post_with(
			self::block(),
			array(
				'post_status' => 'draft',
				'post_author' => $contributor,
			)
		);
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $draft ), 'A contributor cannot authorise a private video by embedding it' );
	}

	public function test_untrusted_author_content_does_not_grant_access_until_approved() {
		$this->private_video();
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$post       = $this->create_post_with( self::block(), array( 'post_author' => $subscriber ) );
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $post ), 'Front-end submissions cannot publish private videos' );

		// An editor who edits (approves) the post makes it trusted.
		update_post_meta( $post, '_edit_last', self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( Access_Control::can_view_uid( self::UID, $post ) );

		// Sites can widen or narrow the trust model.
		delete_post_meta( $post, '_edit_last' );
		add_filter( 'vbfc_trust_post_content', '__return_true' );
		$this->assertTrue( Access_Control::can_view_uid( self::UID, $post ) );
	}

	public function test_draft_requires_edit_rights() {
		$this->private_video();
		$draft = $this->create_post_with( self::block(), array( 'post_status' => 'draft' ) );
		$this->login( 'subscriber' );
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $draft ) );
		$this->login( 'editor' );
		$this->assertTrue( Access_Control::can_view_uid( self::UID, $draft ) );
	}

	public function test_render_time_grant_for_template_embeds() {
		$this->private_video();
		$post = $this->create_post_with( 'A page whose footer template part shows a private video.' );
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $post ) );

		Access_Control::record_rendered_uids( $post, self::UID );
		$this->assertTrue( Access_Control::can_view_uid( self::UID, $post ), 'A trusted template render authorises the page' );

		// No embedding post (e.g. a 404 template): site-wide grant.
		$this->assertFalse( Access_Control::can_view_uid( self::UID, 0 ) );
		Access_Control::record_rendered_uids( 0, self::UID );
		$this->assertTrue( Access_Control::can_view_uid( self::UID, 0 ) );

		// Grants expire.
		update_post_meta( $post, Access_Control::RENDER_META, array( self::UID => time() - Access_Control::RENDER_GRANT_TTL - 10 ) );
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $post ) );

		// The visibility of the page still applies.
		$draft = $this->create_post_with( '', array( 'post_status' => 'draft' ) );
		Access_Control::record_rendered_uids( $draft, self::UID );
		$this->assertFalse( Access_Control::can_view_uid( self::UID, $draft ) );
	}

	public function test_post_content_render_is_not_a_trusted_context() {
		$GLOBALS['_wp_current_template_content'] = '<!-- wp:template-part {"slug":"footer"} /-->';
		$this->assertTrue( Access_Control::is_trusted_render_context() );

		$inside = null;
		add_filter(
			'the_content',
			static function ( $content ) use ( &$inside ) {
				$inside = Access_Control::is_trusted_render_context();
				return $content;
			}
		);
		apply_filters( 'the_content', 'x' );
		unset( $GLOBALS['_wp_current_template_content'] );

		$this->assertFalse( $inside, 'Post content is user-authored: no render-time grants' );
		$this->assertFalse( Access_Control::is_trusted_render_context(), 'Classic themes outside widget areas' );
	}

	public function test_published_template_part_grants_access() {
		$this->private_video();
		$part = self::factory()->post->create(
			array(
				'post_type'    => 'wp_template_part',
				'post_status'  => 'publish',
				'post_name'    => 'footer',
				'post_content' => self::block(),
			)
		);
		wp_set_post_terms( $part, array( get_stylesheet() ), 'wp_theme' );
		$this->assertTrue( Access_Control::can_view_uid( self::UID, $part ) );
	}

	public function test_synced_pattern_edits_apply_without_clearing_every_user() {
		$pattern = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => self::block(),
			)
		);
		$post    = $this->create_post_with( '<!-- wp:block {"ref":' . $pattern . '} /-->' );
		$this->assertContains( self::UID, Access_Control::get_post_uids( $post ) );

		wp_update_post(
			array(
				'ID'           => $pattern,
				'post_content' => 'No video any more',
			)
		);
		$this->assertNotContains( self::UID, Access_Control::get_post_uids( $post ), 'Pattern refs are resolved at lookup time' );
	}

	public function test_saved_playlist_edits_apply_immediately() {
		$this->require_classes( 'Playlists' );
		$playlist = \VideoBlockForCloudflare\Playlists::save(
			array(
				'title'   => 'Mine',
				'entries' => array( array( 'uid' => self::UID ) ),
			)
		);
		$post     = $this->create_post_with( '<!-- wp:vbfc/playlist {"source":"index","playlistId":"' . $playlist['id'] . '"} /-->' );
		$this->assertContains( self::UID, Access_Control::get_post_uids( $post ) );

		\VideoBlockForCloudflare\Playlists::save(
			array(
				'id'      => $playlist['id'],
				'entries' => array(),
			)
		);
		$this->assertNotContains( self::UID, Access_Control::get_post_uids( $post ), 'A video removed from a saved playlist stops being authorised' );
	}

	public function test_get_post_uids_media_text_and_video_shortcode() {
		$id      = $this->private_video();
		$content = '<!-- wp:media-text {"mediaId":' . $id . ',"mediaType":"video"} --><div class="wp-block-media-text"></div><!-- /wp:media-text -->';
		$post    = $this->create_post_with( $content );
		$this->assertContains( self::UID, Access_Control::get_post_uids( $post ) );

		$second = $this->create_post_with( '[video id="' . $id . '"]' );
		$this->assertContains( self::UID, Access_Control::get_post_uids( $second ) );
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

	public function test_token_for_unknown_uid_requires_admin() {
		$this->require_classes( 'Rest\Token_Controller' );
		$this->install_signing_key();
		$this->configure( array( 'private_for_site' => true ) );
		$unknown = 'ee11bb22cc33dd44ee55ff6677889900';

		// Videos outside this site's library (shared account) are hidden from non-admins.
		$this->login( 'author' );
		$this->assertErrorStatus( 404, $this->rest( 'POST', '/vbfc/v1/token', array( 'uid' => $unknown ) ), 'vbfc_not_found' );

		$this->login( 'administrator' );
		$this->assertStatus( 200, $this->rest( 'POST', '/vbfc/v1/token', array( 'uid' => $unknown ) ) );
	}

	/**
	 * POST /token for a uid and post id.
	 *
	 * @param string $uid     Uid.
	 * @param int    $post_id Post id.
	 * @return WP_REST_Response
	 */
	private function token_request( $uid, $post_id = 0 ) {
		return $this->rest(
			'POST',
			'/vbfc/v1/token',
			array(
				'uid'     => $uid,
				'post_id' => $post_id,
			)
		);
	}

	public function test_token_for_remote_playlist_entry_embedded_in_post() {
		$this->require_classes( 'Rest\Token_Controller' );
		$this->install_signing_key();
		$remote = 'ee11bb22cc33dd44ee55ff6677889900';
		$post   = $this->create_post_with( '<!-- wp:vbfc/playlist {"entries":[{"uid":"' . $remote . '"}]} /-->' );

		// Remote entries with requireSignedURLs get a signed token whatever the
		// site default, for anonymous visitors and logged-in users alike.
		foreach ( array( true, false ) as $private_for_site ) {
			$this->configure( array( 'private_for_site' => $private_for_site ) );
			wp_set_current_user( 0 );
			$response = $this->token_request( $remote, $post );
			$this->assertStatus( 200, $response );
			$data = $response->get_data();
			$this->assertNotSame( '', $data['token'] );
			$this->assertSame( $remote, $this->decode_jwt( $data['token'] )['claims']['sub'] );
			$this->assertNull( $data['download'], 'Remote videos are never downloadable' );

			$this->login( 'subscriber' );
			$this->assertStatus( 200, $this->token_request( $remote, $post ) );
		}
	}

	public function test_token_for_remote_entry_of_saved_playlist() {
		$this->require_classes( 'Rest\Token_Controller', 'Playlists' );
		$this->install_signing_key();
		$this->configure( array( 'private_for_site' => true ) );
		$remote   = 'ee11bb22cc33dd44ee55ff6677889900';
		$playlist = \VideoBlockForCloudflare\Playlists::save(
			array(
				'title'   => 'Remote',
				'entries' => array( array( 'uid' => $remote ) ),
			)
		);
		$post     = $this->create_post_with( '<!-- wp:vbfc/playlist {"source":"index","playlistId":"' . $playlist['id'] . '"} /-->' );
		$this->assertStatus( 200, $this->token_request( $remote, $post ) );

		\VideoBlockForCloudflare\Playlists::save(
			array(
				'id'      => $playlist['id'],
				'entries' => array(),
			)
		);
		$this->assertErrorStatus( 404, $this->token_request( $remote, $post ), 'vbfc_not_found' );
	}

	public function test_token_for_remote_uid_denied_without_trusted_viewable_embed() {
		$this->require_classes( 'Rest\Token_Controller' );
		$this->install_signing_key();
		$this->configure( array( 'private_for_site' => false ) );
		$remote   = 'ee11bb22cc33dd44ee55ff6677889900';
		$playlist = '<!-- wp:vbfc/playlist {"entries":[{"uid":"' . $remote . '"}]} /-->';

		// Even with a public site default, unknown uids need a trusted embed.
		$this->assertErrorStatus( 404, $this->token_request( $remote ), 'vbfc_not_found' );
		$other = $this->create_post_with( '<!-- wp:vbfc/playlist {"entries":[{"uid":"ff11bb22cc33dd44ee55ff6677889900"}]} /-->' );
		$this->assertErrorStatus( 404, $this->token_request( $remote, $other ), 'vbfc_not_found' );

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$untrusted  = $this->create_post_with( $playlist, array( 'post_author' => $subscriber ) );
		$this->assertErrorStatus( 404, $this->token_request( $remote, $untrusted ), 'vbfc_not_found' );

		$protected = $this->create_post_with( $playlist, array( 'post_password' => 'secret' ) );
		$this->assertErrorStatus( 404, $this->token_request( $remote, $protected ), 'vbfc_not_found' );

		$draft = $this->create_post_with( $playlist, array( 'post_status' => 'draft' ) );
		$this->assertErrorStatus( 404, $this->token_request( $remote, $draft ), 'vbfc_not_found' );

		// Uploaders get no blanket access to videos outside the library.
		$this->login( 'author' );
		$this->assertErrorStatus( 404, $this->token_request( $remote ), 'vbfc_not_found' );
		$this->assertErrorStatus( 404, $this->token_request( $remote, $other ), 'vbfc_not_found' );

		// Editors may preview the draft they can edit.
		$this->login( 'editor' );
		$this->assertStatus( 200, $this->token_request( $remote, $draft ) );
	}

	public function test_token_for_remote_uid_respects_view_filter() {
		$this->require_classes( 'Rest\Token_Controller' );
		$this->install_signing_key();
		$remote = 'ee11bb22cc33dd44ee55ff6677889900';
		$post   = $this->create_post_with( '<!-- wp:vbfc/playlist {"entries":[{"uid":"' . $remote . '"}]} /-->' );
		add_filter( 'vbfc_can_view_video', '__return_false' );
		$this->assertErrorStatus( 403, $this->token_request( $remote, $post ) );
	}

	public function test_is_embedded_for_post() {
		$remote = 'ee11bb22cc33dd44ee55ff6677889900';
		$post   = $this->create_post_with( '<!-- wp:vbfc/playlist {"entries":[{"uid":"' . $remote . '"}]} /-->' );
		$this->assertTrue( Access_Control::is_embedded_for_post( $remote, $post ) );
		$this->assertFalse( Access_Control::is_embedded_for_post( $remote, 0 ) );
		$this->assertFalse( Access_Control::is_embedded_for_post( 'not-a-uid', $post ) );
		$this->assertFalse( Access_Control::is_embedded_for_post( self::UID, $post ) );
	}

	public function test_token_denied_for_revision_id() {
		$this->require_classes( 'Rest\Token_Controller' );
		$this->install_signing_key();
		$this->private_video();
		$post     = $this->create_post_with( 'Published without the video' );
		$revision = self::factory()->post->create(
			array(
				'post_type'    => 'revision',
				'post_status'  => 'inherit',
				'post_parent'  => $post,
				'post_content' => self::block(),
			)
		);
		$this->login( 'subscriber' );
		$this->assertErrorStatus(
			403,
			$this->rest(
				'POST',
				'/vbfc/v1/token',
				array(
					'uid'     => self::UID,
					'post_id' => $revision,
				)
			)
		);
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
