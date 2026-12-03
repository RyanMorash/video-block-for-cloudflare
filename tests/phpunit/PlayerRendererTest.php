<?php
/**
 * Player_Renderer markup contract (spec §5.3).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Player_Renderer;
use VideoBlockForCloudflare\Privacy;
use VideoBlockForCloudflare\Utils;

/**
 * @covers \VideoBlockForCloudflare\Player_Renderer
 */
class PlayerRendererTest extends VBFC_TestCase {

	const UID = CF_Mock::UID_READY;

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Player_Renderer', 'Utils', 'Privacy' );
		if ( function_exists( 'wp_dequeue_script' ) ) {
			wp_dequeue_script( 'vbfc-player' );
			wp_dequeue_style( 'vbfc-player' );
		}
	}

	/**
	 * Render a block with attributes.
	 *
	 * @param array $attrs Attributes.
	 * @return string
	 */
	private function render( array $attrs ) {
		return Player_Renderer::render_block( array_merge( array( 'uid' => self::UID ), $attrs ) );
	}

	public function test_markup_structure() {
		$id   = $this->create_stream_attachment( self::UID, array( 'title' => 'Sunrise' ) );
		$html = $this->render(
			array(
				'id'    => $id,
				'title' => 'Sunrise',
			)
		);
		$x    = $this->xpath( $html );

		$figures = $x->query( '/html/body/figure' );
		$this->assertSame( 1, $figures->length, 'Single <figure> root' );
		$classes = $this->classes_of( $html, '//figure' );
		$this->assertContains( 'wp-block-vbfc-video', $classes );
		$this->assertContains( 'vbfc-player', $classes );

		$this->assertSame( 1, $x->query( '//figure/div[contains(concat(" ",@class," ")," vbfc-player__wrapper ")]' )->length );
		$wrapper_style = $x->query( '//div[contains(@class,"vbfc-player__wrapper")]' )->item( 0 )->getAttribute( 'style' );
		$this->assertStringContainsString( 'aspect-ratio', $wrapper_style );
		$this->assertMatchesRegularExpression( '/aspect-ratio:\s*1920\s*\/\s*1080/', $wrapper_style );

		$facade = $x->query( '//div[contains(@class,"vbfc-player__wrapper")]/div[contains(concat(" ",@class," ")," vbfc-player__facade ")]' );
		$this->assertSame( 1, $facade->length );
		$this->assertTrue( $facade->item( 0 )->hasAttribute( 'data-vbfc-player' ) );

		$poster = $x->query( '//img[contains(@class,"vbfc-player__poster")]' );
		$this->assertSame( 1, $poster->length );
		$this->assertSame( '', $poster->item( 0 )->getAttribute( 'alt' ) );
		$this->assertSame( 'lazy', $poster->item( 0 )->getAttribute( 'loading' ) );
		$this->assertStringContainsString( '/thumbnails/', $poster->item( 0 )->getAttribute( 'src' ) );

		$button = $x->query( '//button[contains(@class,"vbfc-player__play")]' );
		$this->assertSame( 1, $button->length );
		$this->assertSame( 'button', $button->item( 0 )->getAttribute( 'type' ) );
		$this->assertStringContainsString( 'Sunrise', $button->item( 0 )->getAttribute( 'aria-label' ) );

		$this->assertStringContainsString( '<noscript>', $html );
		$this->assertStringContainsString( esc_url( Utils::watch_url( self::UID ) ), $html );
		$this->assertSame( 0, $x->query( '//figcaption' )->length, 'No figcaption without caption' );
	}

	public function test_player_config_contract() {
		$post            = self::factory()->post->create();
		$id              = $this->create_stream_attachment( self::UID, array( 'title' => 'Sunrise' ) );
		$GLOBALS['post'] = get_post( $post ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );
		$config = $this->player_config_from( $this->render( array( 'id' => $id ) ) );
		wp_reset_postdata();

		$keys = array( 'uid', 'postId', 'needsToken', 'sources', 'poster', 'title', 'description', 'autoplay', 'controls', 'loop', 'muted', 'playsinline', 'preload', 'startTime', 'tracks', 'chapters', 'showCaptions', 'playbackRates', 'download', 'qualityMenu', 'showTitle', 'previewOnHover', 'rating', 'i18n' );
		foreach ( $keys as $key ) {
			$this->assertArrayHasKey( $key, $config, "player config has $key" );
		}
		$this->assertSame( self::UID, $config['uid'] );
		$this->assertFalse( $config['needsToken'] );
		$this->assertSame(
			array(
				array(
					'src'  => Utils::hls_url( self::UID ),
					'type' => 'application/x-mpegURL',
				),
			),
			$config['sources']
		);
		$this->assertStringContainsString( 'customer-' . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com', $config['sources'][0]['src'] );
		$this->assertFalse( $config['autoplay'] );
		$this->assertTrue( $config['controls'] );
		$this->assertFalse( $config['loop'] );
		$this->assertFalse( $config['muted'] );
		$this->assertTrue( $config['playsinline'] );
		$this->assertSame( 'metadata', $config['preload'] );
		$this->assertEquals( 0, $config['startTime'] );
		$this->assertTrue( $config['qualityMenu'] );
		$this->assertFalse( $config['showTitle'] );
		$this->assertNull( $config['previewOnHover'] );
		$this->assertNull( $config['download'] );
		$this->assertNull( $config['chapters'] );
		$this->assertIsArray( $config['tracks'] );
		$this->assertContains( 1.0, array_map( 'floatval', $config['playbackRates'] ) );
		$this->assertIsArray( $config['i18n'] );
		$this->assertArrayHasKey( 'privateError', $config['i18n'] );
	}

	public function test_player_config_reports_processing_state() {
		$id     = $this->create_stream_attachment( self::UID, array(), CF_Mock::video( self::UID, 'processing' ) );
		$config = Player_Renderer::player_config(
			array(
				'uid' => self::UID,
				'id'  => $id,
			)
		);
		$this->assertFalse( $config['ready'] );
		$this->assertSame( 'inprogress', $config['status'] );
		$this->assertArrayHasKey( 'processingError', $config['i18n'] );

		update_post_meta( $id, '_vbfc_status', 'ready' );
		update_post_meta( $id, '_vbfc_ready', true );
		$this->assertTrue(
			Player_Renderer::player_config(
				array(
					'uid' => self::UID,
					'id'  => $id,
				)
			)['ready']
		);
	}

	public function test_template_render_records_playback_grant() {
		$id   = $this->create_stream_attachment( self::UID, array( 'privacy' => Privacy::PRIVATE ) );
		$post = $this->create_post_with( 'Footer video lives in a template part' );

		// Post content never records grants.
		Player_Renderer::player_config(
			array(
				'uid'    => self::UID,
				'id'     => $id,
				'postId' => $post,
			)
		);
		$this->assertEmpty( get_post_meta( $post, \VideoBlockForCloudflare\Access_Control::RENDER_META, true ) );

		$GLOBALS['_wp_current_template_content'] = '<!-- wp:template-part {"slug":"footer"} /-->';
		Player_Renderer::player_config(
			array(
				'uid'    => self::UID,
				'id'     => $id,
				'postId' => $post,
			)
		);
		unset( $GLOBALS['_wp_current_template_content'] );

		$this->assertArrayHasKey( self::UID, (array) get_post_meta( $post, \VideoBlockForCloudflare\Access_Control::RENDER_META, true ) );
		$this->assertTrue( \VideoBlockForCloudflare\Access_Control::can_view_uid( self::UID, $post ) );
	}

	public function test_player_config_matches_markup() {
		$args   = array(
			'uid'      => self::UID,
			'autoplay' => false,
			'loop'     => true,
		);
		$config = Player_Renderer::player_config( Player_Renderer::normalize_args( $args ) );
		$this->assertSame( self::UID, $config['uid'] );
		$this->assertTrue( $config['loop'] );
		$this->assertEquals( $config, $this->player_config_from( Player_Renderer::render( $args ) ) );
	}

	public function test_normalize_args_defaults() {
		$args = Player_Renderer::normalize_args( array( 'uid' => strtoupper( self::UID ) ) );
		$this->assertSame( self::UID, $args['uid'] );
		$this->assertTrue( $args['controls'] );
		$this->assertTrue( $args['playsinline'] );
		$this->assertFalse( $args['autoplay'] );
		$this->assertFalse( $args['loop'] );
		$this->assertFalse( $args['muted'] );
		$this->assertSame( 'metadata', $args['preload'] );
		$this->assertSame( 2, $args['privacySetting'] );
		$this->assertTrue( $args['playbackRates'] );
		$this->assertTrue( $args['qualityMenu'] );
		$this->assertTrue( $args['chapters'] );
	}

	public function test_missing_uid_renders_nothing_on_front_end() {
		$this->assertSame( '', Player_Renderer::render_block( array() ) );
		$this->assertSame( '', Player_Renderer::render_block( array( 'uid' => 'bogus' ) ) );
		$this->assertSame( '', Player_Renderer::render( array( 'uid' => '' ) ) );
	}

	public function test_private_video_needs_token() {
		$id     = $this->create_stream_attachment( self::UID, array( 'privacy' => Privacy::PRIVATE ) );
		$html   = $this->render( array( 'id' => $id ) );
		$config = $this->player_config_from( $html );
		$this->assertTrue( $config['needsToken'] );
		$this->assertSame( array(), $config['sources'] );
		$this->assertStringNotContainsString( '/manifest/video.m3u8', $html );
		$this->assertStringNotContainsString( 'eyJ', $html, 'Tokens are never printed into HTML' );
		$this->assertStringNotContainsString( '/' . self::UID . '/thumbnails/', $html, 'No Stream frame poster for private videos' );
	}

	public function test_private_via_block_privacy_setting() {
		$this->create_stream_attachment( self::UID, array( 'privacy' => Privacy::PUBLIC ) );
		$config = $this->player_config_from( $this->render( array( 'privacySetting' => Privacy::PRIVATE ) ) );
		$this->assertTrue( $config['needsToken'] );
		$this->assertSame( array(), $config['sources'] );
	}

	public function test_private_via_require_signed_meta() {
		$id = $this->create_stream_attachment( self::UID, array( 'privacy' => Privacy::PUBLIC ) );
		update_post_meta( $id, '_vbfc_require_signed', true );
		$this->assertTrue( $this->player_config_from( $this->render( array( 'id' => $id ) ) )['needsToken'] );
	}

	public function test_private_with_media_library_poster() {
		$id     = $this->create_stream_attachment( self::UID, array( 'privacy' => Privacy::PRIVATE ) );
		$config = $this->player_config_from(
			$this->render(
				array(
					'id'         => $id,
					'posterData' => array(
						'type' => 'media-library',
						'id'   => 5,
						'url'  => 'https://example.org/wp-content/uploads/poster.jpg',
					),
					'poster'     => 'https://example.org/wp-content/uploads/poster.jpg',
				)
			)
		);
		$this->assertSame( 'https://example.org/wp-content/uploads/poster.jpg', $config['poster'] );
	}

	public function test_autoplay_forces_muted_and_playsinline() {
		$config = $this->player_config_from(
			$this->render(
				array(
					'autoplay'    => true,
					'muted'       => false,
					'playsinline' => false,
				)
			)
		);
		$this->assertTrue( $config['autoplay'] );
		$this->assertTrue( $config['muted'] );
		$this->assertTrue( $config['playsinline'] );
	}

	public function test_preload_disabled() {
		$this->configure( array( 'preload_disabled' => true ) );
		$this->assertSame( 'none', $this->player_config_from( $this->render( array( 'preload' => 'auto' ) ) )['preload'] );
	}

	public function test_download() {
		$id = $this->create_stream_attachment();
		update_post_meta( $id, '_vbfc_allow_download', true );
		update_post_meta( $id, '_vbfc_download_url', Utils::download_url( self::UID ) );
		$config = $this->player_config_from(
			$this->render(
				array(
					'id'            => $id,
					'allowDownload' => true,
				)
			)
		);
		$this->assertSame( Utils::download_url( self::UID ), $config['download'] );

		$this->configure( array( 'download_disabled' => true ) );
		$config = $this->player_config_from(
			$this->render(
				array(
					'id'            => $id,
					'allowDownload' => true,
				)
			)
		);
		$this->assertNull( $config['download'], 'Site kill switch wins' );
	}

	public function test_caption() {
		$html = $this->render( array( 'caption' => 'A <strong>sunrise</strong> <script>alert(1)</script>' ) );
		$x    = $this->xpath( $html );
		$cap  = $x->query( '//figure/figcaption[contains(@class,"wp-element-caption")]' );
		$this->assertSame( 1, $cap->length );
		$this->assertStringContainsString( 'sunrise', $cap->item( 0 )->textContent );
		$this->assertSame( 1, $x->query( '//figcaption/strong' )->length );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
	}

	public function test_colors_and_width() {
		$html  = $this->render(
			array(
				'seekbarColor'        => '#ff0000',
				'seekbarLoadingColor' => '#00ff00',
				'seekbarPlayedColor'  => '#0000ff',
				'maxWidth'            => '640px',
			)
		);
		$style = $this->xpath( $html )->query( '//figure' )->item( 0 )->getAttribute( 'style' );
		$this->assertMatchesRegularExpression( '/--vbfc-seekbar:\s*#ff0000/', $style );
		$this->assertMatchesRegularExpression( '/--vbfc-loaded:\s*#00ff00/', $style );
		$this->assertMatchesRegularExpression( '/--vbfc-played:\s*#0000ff/', $style );
		$this->assertMatchesRegularExpression( '/max-width:\s*640px/', $style );
	}

	public function test_style_injection_is_escaped() {
		$html = $this->render( array( 'seekbarColor' => 'red;}</style><script>alert(1)</script>' ) );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$style = $this->xpath( $html )->query( '//figure' )->item( 0 )->getAttribute( 'style' );
		$this->assertStringNotContainsString( '<', $style );
	}

	public function test_align_anchor_class() {
		$html    = $this->render(
			array(
				'align'     => 'wide',
				'anchor'    => 'my-video',
				'className' => 'is-style-rounded extra',
			)
		);
		$classes = $this->classes_of( $html, '//figure' );
		$this->assertContains( 'alignwide', $classes );
		$this->assertContains( 'is-style-rounded', $classes );
		$this->assertContains( 'extra', $classes );
		$this->assertSame( 'my-video', $this->xpath( $html )->query( '//figure' )->item( 0 )->getAttribute( 'id' ) );
	}

	public function test_title_is_escaped() {
		$html = $this->render( array( 'title' => '"><img src=x onerror=alert(1)>' ) );
		$this->assertSame( 0, $this->xpath( $html )->query( '//img[@onerror]' )->length );
		$this->assertStringNotContainsString( '<img src=x', $html );
	}

	public function test_video_ratio() {
		$html  = $this->render( array( 'videoRatio' => 75 ) );
		$style = $this->xpath( $html )->query( '//div[contains(@class,"vbfc-player__wrapper")]' )->item( 0 )->getAttribute( 'style' );
		$this->assertMatchesRegularExpression( '/aspect-ratio:\s*100\s*\/\s*75/', $style );
	}

	public function test_tracks_from_ready_captions() {
		$id = $this->create_stream_attachment();
		update_post_meta(
			$id,
			'_vbfc_captions',
			array(
				array(
					'language'  => 'en',
					'label'     => 'English',
					'generated' => false,
					'status'    => 'ready',
				),
				array(
					'language'  => 'de',
					'label'     => 'Deutsch',
					'generated' => true,
					'status'    => 'inprogress',
				),
			)
		);
		$config = $this->player_config_from(
			$this->render(
				array(
					'id'           => $id,
					'showCaptions' => true,
					'tracks'       => array(
						array(
							'src'     => 'https://example.org/extra.vtt',
							'kind'    => 'subtitles',
							'srcLang' => 'es',
							'label'   => 'Español',
						),
					),
				)
			)
		);
		$langs  = wp_list_pluck( $config['tracks'], 'srclang' );
		$this->assertContains( 'en', $langs );
		$this->assertNotContains( 'de', $langs, 'Only ready captions become tracks' );
		$this->assertContains( 'es', $langs );
		foreach ( $config['tracks'] as $track ) {
			foreach ( array( 'src', 'kind', 'srclang', 'label' ) as $key ) {
				$this->assertArrayHasKey( $key, $track );
			}
			if ( 'en' === $track['srclang'] ) {
				$this->assertStringContainsString( 'vbfc/v1/captions/' . self::UID . '/en.vtt', $track['src'] );
				$this->assertSame( 'captions', $track['kind'] );
			}
		}
		$this->assertTrue( $config['showCaptions'] );
	}

	public function test_chapters_url_only_when_vtt_exists() {
		$id = $this->create_stream_attachment();
		$this->assertNull( $this->player_config_from( $this->render( array( 'id' => $id ) ) )['chapters'] );

		update_post_meta( $id, '_vbfc_chapters_vtt', "WEBVTT\n\n1\n00:00:00.000 --> 00:01:00.000\nIntro\n" );
		$chapters = $this->player_config_from( $this->render( array( 'id' => $id ) ) )['chapters'];
		$this->assertIsString( $chapters );
		$this->assertStringContainsString( 'vbfc/v1/chapters/' . self::UID . '.vtt', $chapters );

		$this->assertNull(
			$this->player_config_from(
				$this->render(
					array(
						'id'       => $id,
						'chapters' => false,
					)
				)
			)['chapters']
		);
	}

	public function test_playback_rates_toggle() {
		$this->assertSame( array(), $this->player_config_from( $this->render( array( 'playbackRates' => false ) ) )['playbackRates'] );
		$rates = $this->player_config_from( $this->render( array( 'playbackRates' => true ) ) )['playbackRates'];
		$this->assertNotEmpty( $rates );
		$this->assertContains( 1.0, array_map( 'floatval', $rates ) );
	}

	public function test_start_time_and_preview_on_hover() {
		$config = $this->player_config_from(
			$this->render(
				array(
					'startTime'  => 12.5,
					'posterData' => array(
						'type'                => 'video-frame',
						'atTime'              => 3000,
						'previewOnHover'      => true,
						'previewAtTime'       => 2000,
						'previewLoopDuration' => 4000,
					),
				)
			)
		);
		$this->assertEquals( 12.5, $config['startTime'] );
		$this->assertIsArray( $config['previewOnHover'] );
		$this->assertArrayHasKey( 'atTime', $config['previewOnHover'] );
		$this->assertArrayHasKey( 'duration', $config['previewOnHover'] );
	}

	public function test_rating_from_attachment() {
		$id = $this->create_stream_attachment();
		update_post_meta( $id, '_vbfc_rating', 'R-17' );
		$this->assertSame( 'R-17', $this->player_config_from( $this->render( array( 'id' => $id ) ) )['rating'] );
	}

	public function test_render_enqueues_player() {
		$this->render( array() );
		$this->assertTrue( wp_script_is( 'vbfc-player', 'enqueued' ) );
	}

	public function test_rest_context_notice_for_missing_uid() {
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$this->assertTrue( wp_is_json_request() );
		$html = Player_Renderer::render_block( array() );
		unset( $_SERVER['HTTP_ACCEPT'] );
		$this->assertNotSame( '', $html, 'Editor/REST context shows a notice' );
		$this->assertStringNotContainsString( 'data-vbfc-player', $html );
	}

	public function test_render_block_through_core() {
		$this->require_classes( 'Blocks' );
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'vbfc/video' ) ) {
			$this->markTestSkipped( 'vbfc/video is registered from build/blocks; run `npm run build` first.' );
		}
		$html = do_blocks( '<!-- wp:vbfc/video {"uid":"' . self::UID . '","align":"wide"} /-->' );
		$this->assertStringContainsString( 'data-vbfc-player', $html );
		$this->assertContains( 'alignwide', $this->classes_of( $html, '//figure' ) );
	}
}
