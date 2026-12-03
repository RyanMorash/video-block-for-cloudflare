<?php
/**
 * Playlists + Rest\Playlists_Controller (spec §5.7).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Playlists;
use VideoBlockForCloudflare\Privacy;

/**
 * @covers \VideoBlockForCloudflare\Playlists
 * @covers \VideoBlockForCloudflare\Rest\Playlists_Controller
 */
class PlaylistsTest extends VBFC_TestCase {

	const SECOND = 'aa11bb22cc33dd44ee55ff6677889900';

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Playlists', 'Player_Renderer', 'Privacy' );
		delete_option( 'vbfc_playlist_index' );
	}

	/**
	 * Save a two-entry playlist.
	 *
	 * @return array
	 */
	private function playlist() {
		return Playlists::save(
			array(
				'title'       => 'Trail series',
				'description' => 'All the trail videos',
				'entries'     => array(
					array( 'uid' => CF_Mock::UID_READY ),
					array(
						'uid'   => self::SECOND,
						'title' => 'Second <em>video</em>',
					),
				),
			)
		);
	}

	/* ----- storage ----- */

	public function test_save_creates_id_and_sanitizes() {
		$saved = Playlists::save(
			array(
				'title'   => '<script>x</script>Trail series',
				'entries' => array(
					array( 'uid' => strtoupper( CF_Mock::UID_READY ) ),
					array( 'uid' => 'not-a-uid' ),
					array( 'uid' => self::SECOND ),
				),
			)
		);
		$this->assertMatchesRegularExpression( '/^[a-z0-9]+$/', $saved['id'] );
		$this->assertStringNotContainsString( '<script>', $saved['title'] );
		$this->assertStringContainsString( 'Trail series', $saved['title'] );
		$this->assertSame( array( CF_Mock::UID_READY, self::SECOND ), wp_list_pluck( $saved['entries'], 'uid' ) );
		$this->assertArrayHasKey( 'updated', $saved );

		$index = get_option( 'vbfc_playlist_index' );
		$this->assertArrayHasKey( $saved['id'], $index['playlists'] );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayNotHasKey( 'vbfc_playlist_index', wp_load_alloptions(), 'Playlist index is not autoloaded' );
	}

	public function test_crud() {
		$saved = $this->playlist();
		$this->assertSame( $saved, Playlists::get( $saved['id'] ) );
		$this->assertContains( $saved['id'], wp_list_pluck( array_values( Playlists::all() ), 'id' ) );

		$saved['title'] = 'Renamed';
		$updated        = Playlists::save( $saved );
		$this->assertSame( $saved['id'], $updated['id'] );
		$this->assertSame( 'Renamed', Playlists::get( $saved['id'] )['title'] );
		$this->assertCount( 1, Playlists::all() );

		$this->assertTrue( Playlists::delete( $saved['id'] ) );
		$this->assertNull( Playlists::get( $saved['id'] ) );
		$this->assertFalse( Playlists::delete( $saved['id'] ) );
	}

	public function test_entry_data_from_attachment() {
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'title' => 'Sunrise' ) );
		CF_Mock::reset();
		$data = Playlists::entry_data( CF_Mock::UID_READY );
		$this->assertSame( CF_Mock::UID_READY, $data['uid'] );
		$this->assertSame( 'Sunrise', $data['title'] );
		$this->assertEquals( 125.5, $data['duration'] );
		$this->assertStringContainsString( '/thumbnails/', $data['poster'] );
		$this->assertFalse( $data['is_private'] );
		$this->assertSame( 0, CF_Mock::count(), 'No remote call when the attachment exists' );
		unset( $id );
	}

	public function test_entry_data_remote_fallback_is_cached() {
		$data = Playlists::entry_data( self::SECOND );
		$this->assertSame( self::SECOND, $data['uid'] );
		$this->assertSame( 'Mountain sunrise timelapse', $data['title'] );
		$this->assertSame( 1, CF_Mock::count( 'GET', '#^/stream/' . self::SECOND . '$#' ) );
		Playlists::entry_data( self::SECOND );
		$this->assertSame( 1, CF_Mock::count( 'GET', '#^/stream/' . self::SECOND . '$#' ), 'Remote lookups are cached' );
		$this->assertNotFalse( get_transient( 'vbfc_video_' . self::SECOND ) );
	}

	/* ----- REST ----- */

	public function test_rest_crud() {
		$this->login( 'author' );
		$create = $this->rest(
			'POST',
			'/vbfc/v1/playlists',
			array(
				'title'   => 'From REST',
				'entries' => array( array( 'uid' => CF_Mock::UID_READY ) ),
			)
		);
		$this->assertContains( $create->get_status(), array( 200, 201 ) );
		$id = $create->get_data()['id'];

		$list = $this->rest( 'GET', '/vbfc/v1/playlists' );
		$this->assertStatus( 200, $list );
		$this->assertContains( $id, wp_list_pluck( array_values( (array) $list->get_data() ), 'id' ) );

		$one = $this->rest( 'GET', '/vbfc/v1/playlists/' . $id );
		$this->assertStatus( 200, $one );
		$this->assertSame( 'From REST', $one->get_data()['title'] );

		$update = $this->rest( 'POST', '/vbfc/v1/playlists/' . $id, array( 'title' => 'Updated' ) );
		$this->assertStatus( 200, $update );
		$this->assertSame( 'Updated', Playlists::get( $id )['title'] );

		$delete = $this->rest( 'DELETE', '/vbfc/v1/playlists/' . $id );
		$this->assertStatus( 200, $delete );
		$this->assertNull( Playlists::get( $id ) );

		$this->assertErrorStatus( 404, $this->rest( 'GET', '/vbfc/v1/playlists/' . $id ) );
	}

	public function test_rest_permissions() {
		$saved = $this->playlist();
		$this->assertForbidden( $this->rest( 'GET', '/vbfc/v1/playlists' ) );

		$this->login( 'subscriber' );
		$this->assertForbidden( $this->rest( 'GET', '/vbfc/v1/playlists' ) );
		$this->assertForbidden( $this->rest( 'POST', '/vbfc/v1/playlists', array( 'title' => 'x' ) ) );
		$this->assertForbidden( $this->rest( 'DELETE', '/vbfc/v1/playlists/' . $saved['id'] ) );

		$this->login( 'contributor' );
		$this->assertStatus( 200, $this->rest( 'GET', '/vbfc/v1/playlists' ) );
		$this->assertForbidden( $this->rest( 'POST', '/vbfc/v1/playlists', array( 'title' => 'x' ) ) );
		$this->assertNotNull( Playlists::get( $saved['id'] ) );
	}

	public function test_rest_cannot_change_other_users_playlists() {
		$owner = $this->login( 'author' );
		$id    = $this->rest( 'POST', '/vbfc/v1/playlists', array( 'title' => 'Mine' ) )->get_data()['id'];
		$this->assertSame( $owner, Playlists::get( $id )['author'] );

		$this->login( 'author' );
		$this->assertForbidden( $this->rest( 'POST', '/vbfc/v1/playlists/' . $id, array( 'title' => 'Hijacked' ) ) );
		$this->assertForbidden( $this->rest( 'DELETE', '/vbfc/v1/playlists/' . $id ) );
		$this->assertSame( 'Mine', Playlists::get( $id )['title'] );

		$this->login( 'editor' );
		$this->assertStatus( 200, $this->rest( 'POST', '/vbfc/v1/playlists/' . $id, array( 'title' => 'Edited' ) ) );
	}

	public function test_rest_rejects_private_videos_the_user_cannot_edit() {
		$owner = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->create_stream_attachment(
			CF_Mock::UID_READY,
			array(
				'privacy' => \VideoBlockForCloudflare\Privacy::PRIVATE,
				'author'  => $owner,
			)
		);
		$this->login( 'author' );
		$this->assertErrorStatus(
			403,
			$this->rest(
				'POST',
				'/vbfc/v1/playlists',
				array(
					'title'   => 'Leak',
					'entries' => array( array( 'uid' => CF_Mock::UID_READY ) ),
				)
			)
		);
	}

	/* ----- render ----- */

	public function test_render_block_own_entries() {
		$this->create_stream_attachment( CF_Mock::UID_READY, array( 'title' => 'Sunrise' ) );
		$html = Playlists::render_block(
			array(
				'source'        => 'own',
				'entries'       => array(
					array( 'uid' => CF_Mock::UID_READY ),
					array(
						'uid'   => self::SECOND,
						'title' => 'Second',
					),
				),
				'title'         => 'My list',
				'layout'        => 'grid',
				'autoplayNext'  => true,
				'loop'          => true,
				'showTitles'    => true,
				'showDurations' => true,
			)
		);
		$x    = $this->xpath( $html );

		$root = $x->query( '/html/body/div' );
		$this->assertSame( 1, $root->length );
		$classes = $this->classes_of( $html, '/html/body/div' );
		$this->assertContains( 'wp-block-vbfc-playlist', $classes );
		$this->assertContains( 'vbfc-playlist', $classes );
		$this->assertContains( 'is-layout-grid', $classes );

		$settings = json_decode( $root->item( 0 )->getAttribute( 'data-vbfc-playlist' ), true );
		$this->assertTrue( $settings['autoplayNext'] );
		$this->assertTrue( $settings['loop'] );

		$this->assertSame( 'My list', trim( $x->query( '//*[contains(@class,"vbfc-playlist__title")]' )->item( 0 )->textContent ) );

		$stage = $x->query( '//div[contains(@class,"vbfc-playlist__stage")]//*[@data-vbfc-player]' );
		$this->assertSame( 1, $stage->length, 'Stage holds one player' );
		$this->assertSame( CF_Mock::UID_READY, json_decode( $stage->item( 0 )->getAttribute( 'data-vbfc-player' ), true )['uid'] );

		$entries = $x->query( '//ol[contains(@class,"vbfc-playlist__entries")]/li[contains(@class,"vbfc-playlist__entry")]' );
		$this->assertSame( 2, $entries->length );
		$this->assertContains( 'is-active', preg_split( '/\s+/', $entries->item( 0 )->getAttribute( 'class' ) ) );
		$this->assertNotContains( 'is-active', preg_split( '/\s+/', $entries->item( 1 )->getAttribute( 'class' ) ) );
		$second = json_decode( $entries->item( 1 )->getAttribute( 'data-vbfc-entry' ), true );
		$this->assertSame( self::SECOND, $second['uid'] );
		$this->assertArrayHasKey( 'sources', $second );

		$buttons = $x->query( '//li/button[@type="button" and contains(@class,"vbfc-playlist__entry-button")]' );
		$this->assertSame( 2, $buttons->length );
		$this->assertSame( 'Sunrise', trim( $x->query( '//span[contains(@class,"vbfc-playlist__entry-title")]' )->item( 0 )->textContent ) );
		$this->assertSame( '2:05', trim( $x->query( '//span[contains(@class,"vbfc-playlist__entry-duration")]' )->item( 0 )->textContent ) );
	}

	public function test_render_block_hides_titles_and_durations() {
		$html = Playlists::render_block(
			array(
				'entries'       => array( array( 'uid' => CF_Mock::UID_READY ), array( 'uid' => self::SECOND ) ),
				'showTitles'    => false,
				'showDurations' => false,
			)
		);
		$x    = $this->xpath( $html );
		$this->assertSame( 0, $x->query( '//span[contains(@class,"vbfc-playlist__entry-title")]' )->length );
		$this->assertSame( 0, $x->query( '//span[contains(@class,"vbfc-playlist__entry-duration")]' )->length );
		$this->assertContains( 'is-layout-list', $this->classes_of( $html, '/html/body/div' ), 'list is the default layout' );
	}

	public function test_render_block_from_index() {
		$saved = $this->playlist();
		$html  = Playlists::render_block(
			array(
				'source'     => 'index',
				'playlistId' => $saved['id'],
			)
		);
		$this->assertSame( 2, $this->xpath( $html )->query( '//li[contains(@class,"vbfc-playlist__entry")]' )->length );
	}

	public function test_render_block_empty() {
		$this->assertStringNotContainsString(
			'data-vbfc-player',
			Playlists::render_block(
				array(
					'source'     => 'index',
					'playlistId' => 'doesnotexist',
				)
			)
		);
		$this->assertStringNotContainsString( 'data-vbfc-player', Playlists::render_block( array( 'entries' => array() ) ) );
	}

	public function test_render_latest_block() {
		$older = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'title' => 'Older' ) );
		wp_update_post(
			array(
				'ID'        => $older,
				'post_date' => '2026-01-01 10:00:00',
			)
		);
		$newer_uid = 'bb22cc33dd44ee55ff66778899001122';
		$this->create_stream_attachment( $newer_uid, array( 'title' => 'Newer' ) );
		$this->create_stream_attachment( CF_Mock::UID_PROCESSING, array( 'title' => 'Processing' ), CF_Mock::video( CF_Mock::UID_PROCESSING, 'processing' ) );
		$private_uid = 'cc22cc33dd44ee55ff66778899001122';
		$this->create_stream_attachment(
			$private_uid,
			array(
				'title'   => 'Private',
				'privacy' => Privacy::PRIVATE,
			)
		);

		$html    = Playlists::render_latest_block( array( 'count' => 5 ) );
		$entries = $this->xpath( $html )->query( '//li[contains(@class,"vbfc-playlist__entry")]' );
		$uids    = array();
		foreach ( $entries as $entry ) {
			$uids[] = json_decode( $entry->getAttribute( 'data-vbfc-entry' ), true )['uid'];
		}
		$this->assertSame( array( $newer_uid, CF_Mock::UID_READY ), $uids, 'Newest ready, viewable videos first' );
		$this->assertContains( 'vbfc-playlist', $this->classes_of( $html, '/html/body/div' ), 'Latest videos reuse the playlist markup' );

		$one = Playlists::render_latest_block( array( 'count' => 1 ) );
		$this->assertSame( 1, $this->xpath( $one )->query( '//li[contains(@class,"vbfc-playlist__entry")]' )->length );
	}

	public function test_render_latest_block_includes_private_for_uploaders() {
		$this->create_stream_attachment(
			CF_Mock::UID_READY,
			array(
				'title'   => 'Private',
				'privacy' => Privacy::PRIVATE,
			)
		);
		$this->assertSame( 0, $this->xpath( Playlists::render_latest_block( array( 'count' => 5 ) ) )->query( '//li[contains(@class,"vbfc-playlist__entry")]' )->length );
		$this->login( 'author' );
		$this->assertSame( 1, $this->xpath( Playlists::render_latest_block( array( 'count' => 5 ) ) )->query( '//li[contains(@class,"vbfc-playlist__entry")]' )->length );
	}
}
