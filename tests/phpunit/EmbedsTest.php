<?php
/**
 * Embeds (spec §5.6).
 *
 * @package VideoBlockForCloudflare\Tests
 */

/**
 * @covers \VideoBlockForCloudflare\Embeds
 */
class EmbedsTest extends VBFC_TestCase {

	const UID = CF_Mock::UID_READY;

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Embeds', 'Player_Renderer', 'Utils' );
	}

	/**
	 * Stream watch URL.
	 *
	 * @return string
	 */
	private static function watch() {
		return 'https://customer-' . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com/' . self::UID . '/watch';
	}

	public function test_embed_handler_registered() {
		global $wp_embed;
		$this->assertArrayHasKey( 'vbfc', call_user_func_array( 'array_merge', array_values( $wp_embed->handlers ) ) );
	}

	public function test_url_on_its_own_line_becomes_player() {
		global $wp_embed;
		$post            = $this->create_post_with( '' );
		$GLOBALS['post'] = get_post( $post ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$html            = $wp_embed->autoembed( "Intro\n\n" . self::watch() . "\n\nOutro" );
		$this->assertSame( self::UID, $this->player_config_from( $html )['uid'] );
		$this->assertSame( 0, CF_Mock::count( null, '#oembed#' ) );
	}

	public function test_iframe_url_embed() {
		global $wp_embed;
		$html = $wp_embed->autoembed( "\nhttps://iframe.videodelivery.net/" . self::UID . "\n" );
		$this->assertSame( self::UID, $this->player_config_from( $html )['uid'] );
	}

	public function test_core_embed_block() {
		$html = do_blocks( '<!-- wp:embed {"url":"' . self::watch() . '","type":"video","providerNameSlug":"cloudflare-stream"} --><figure class="wp-block-embed is-type-video is-provider-cloudflare-stream wp-block-embed-cloudflare-stream"><div class="wp-block-embed__wrapper">' . "\n" . self::watch() . "\n" . '</div></figure><!-- /wp:embed -->' );
		$this->assertSame( self::UID, $this->player_config_from( $html )['uid'] );
	}

	public function test_core_embed_block_other_provider_untouched() {
		$markup = '<!-- wp:embed {"url":"https://example.com/watch/1"} --><figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.com/watch/1</div></figure><!-- /wp:embed -->';
		$this->assertStringNotContainsString( 'data-vbfc-player', do_blocks( $markup ) );
	}

	public function test_video_shortcode_override_for_stream_url() {
		$html   = do_shortcode( '[video src="https://customer-' . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com/' . self::UID . '/manifest/video.m3u8"]' );
		$config = $this->player_config_from( $html );
		$this->assertSame( self::UID, $config['uid'] );
	}

	public function test_video_shortcode_for_regular_file_untouched() {
		$html = do_shortcode( '[video src="https://example.org/wp-content/uploads/movie.mp4"]' );
		$this->assertStringNotContainsString( 'data-vbfc-player', $html );
		$this->assertStringContainsString( 'movie.mp4', $html );
	}


	public function test_core_video_block_with_stream_attachment() {
		$id     = $this->create_stream_attachment();
		$html   = do_blocks( '<!-- wp:video {"id":' . $id . '} --><figure class="wp-block-video"><video controls loop src="' . esc_url( get_post( $id )->guid ) . '"></video><figcaption class="wp-element-caption">My caption</figcaption></figure><!-- /wp:video -->' );
		$config = $this->player_config_from( $html );
		$this->assertSame( self::UID, $config['uid'] );
		$this->assertStringContainsString( 'My caption', $html );
	}

	public function test_core_video_block_with_local_file_untouched() {
		$id   = $this->create_local_video();
		$src  = wp_get_attachment_url( $id );
		$html = do_blocks( '<!-- wp:video {"id":' . $id . '} --><figure class="wp-block-video"><video controls src="' . esc_url( $src ) . '"></video></figure><!-- /wp:video -->' );
		$this->assertStringNotContainsString( 'data-vbfc-player', $html );
	}

	public function test_default_content_prefill() {
		$this->login( 'author' );
		$id                   = $this->create_stream_attachment();
		$_GET['vbfc_uid']     = self::UID;
		$_GET['_wpnonce']     = wp_create_nonce( 'vbfc-new-post' );
		$_REQUEST['_wpnonce'] = $_GET['_wpnonce']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post                 = get_default_post_to_edit( 'post' );
		$content              = apply_filters( 'default_content', '', $post );
		unset( $_GET['vbfc_uid'], $_GET['_wpnonce'], $_REQUEST['_wpnonce'] );

		$this->assertStringContainsString( '<!-- wp:vbfc/video', $content );
		$blocks = parse_blocks( $content );
		$this->assertSame( 'vbfc/video', $blocks[0]['blockName'] );
		$this->assertSame( self::UID, $blocks[0]['attrs']['uid'] );
		$this->assertSame( $id, (int) $blocks[0]['attrs']['id'] );

		$title = apply_filters( 'default_title', '', $post );
		$this->assertIsString( $title );
	}

	public function test_default_content_requires_valid_nonce() {
		$this->login( 'author' );
		$_GET['vbfc_uid']     = self::UID;
		$_GET['_wpnonce']     = 'bad';
		$_REQUEST['_wpnonce'] = 'bad'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$content              = apply_filters( 'default_content', '', get_default_post_to_edit( 'post' ) );
		unset( $_GET['vbfc_uid'], $_GET['_wpnonce'], $_REQUEST['_wpnonce'] );
		$this->assertStringNotContainsString( 'wp:vbfc/video', $content );
	}

	public function test_default_content_rejects_invalid_uid() {
		$this->login( 'author' );
		$_GET['vbfc_uid']     = '"} /--><script>';
		$_GET['_wpnonce']     = wp_create_nonce( 'vbfc-new-post' );
		$_REQUEST['_wpnonce'] = $_GET['_wpnonce']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$content              = apply_filters( 'default_content', '', get_default_post_to_edit( 'post' ) );
		unset( $_GET['vbfc_uid'], $_GET['_wpnonce'], $_REQUEST['_wpnonce'] );
		$this->assertStringNotContainsString( '<script>', $content );
		$this->assertStringNotContainsString( 'wp:vbfc/video', $content );
	}

	public function test_preconnect_resource_hint() {
		$host = 'customer-' . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com';
		wp_dequeue_script( 'vbfc-player' );
		wp_scripts()->done = array_values( array_diff( (array) wp_scripts()->done, array( 'vbfc-player' ) ) );
		$this->assertStringNotContainsString( $host, wp_json_encode( apply_filters( 'wp_resource_hints', array(), 'preconnect' ) ), 'No connection to Cloudflare on pages without a video' );

		\VideoBlockForCloudflare\Player_Renderer::enqueue();
		$hints = apply_filters( 'wp_resource_hints', array(), 'preconnect' );
		wp_dequeue_script( 'vbfc-player' );
		$this->assertStringContainsString( $host, wp_json_encode( $hints ) );
	}
}
