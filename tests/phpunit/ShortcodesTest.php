<?php
/**
 * Shortcodes (spec §5.5).
 *
 * @package VideoBlockForCloudflare\Tests
 */

/**
 * @covers \VideoBlockForCloudflare\Shortcodes
 */
class ShortcodesTest extends VBFC_TestCase {

	const UID = CF_Mock::UID_READY;

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Shortcodes', 'Player_Renderer' );
	}

	public function test_registered() {
		$this->assertTrue( shortcode_exists( 'vbfc' ) );
		$this->assertTrue( shortcode_exists( 'cloudflare_stream' ) );
	}

	public function test_positional_uid() {
		$config = $this->player_config_from( do_shortcode( '[vbfc ' . self::UID . ']' ) );
		$this->assertSame( self::UID, $config['uid'] );
	}

	public function test_uid_and_id_attributes() {
		$this->assertSame( self::UID, $this->player_config_from( do_shortcode( '[vbfc uid="' . self::UID . '"]' ) )['uid'] );
		$this->assertSame( self::UID, $this->player_config_from( do_shortcode( '[vbfc id="' . self::UID . '"]' ) )['uid'] );
	}

	public function test_alias_with_url() {
		$url    = 'https://customer-' . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com/' . self::UID . '/watch';
		$config = $this->player_config_from( do_shortcode( '[cloudflare_stream ' . $url . ']' ) );
		$this->assertSame( self::UID, $config['uid'] );
	}

	public function test_attributes() {
		$html   = do_shortcode( '[vbfc ' . self::UID . ' w="640" h="360" at="42" loop="yes" controls="false" preload="none" caption="Hello world"]' );
		$config = $this->player_config_from( $html );
		$this->assertEquals( 42, $config['startTime'] );
		$this->assertTrue( $config['loop'] );
		$this->assertFalse( $config['controls'] );
		$this->assertSame( 'none', $config['preload'] );
		$this->assertMatchesRegularExpression( '/max-width:\s*640px/', $this->xpath( $html )->query( '//figure' )->item( 0 )->getAttribute( 'style' ) );
		$this->assertStringContainsString( 'Hello world', $this->xpath( $html )->query( '//figcaption' )->item( 0 )->textContent );
	}

	public function test_boolean_forms() {
		foreach ( array( '1', 'true', 'yes' ) as $truthy ) {
			$this->assertTrue( $this->player_config_from( do_shortcode( '[vbfc ' . self::UID . ' loop="' . $truthy . '"]' ) )['loop'], "loop=$truthy" );
		}
		$this->assertFalse( $this->player_config_from( do_shortcode( '[vbfc ' . self::UID . ' loop="0"]' ) )['loop'] );
	}

	public function test_autoplay_mutes() {
		$config = $this->player_config_from( do_shortcode( '[vbfc ' . self::UID . ' autoplay="1"]' ) );
		$this->assertTrue( $config['autoplay'] );
		$this->assertTrue( $config['muted'] );
		$this->assertTrue( $config['playsinline'] );
	}

	public function test_defaults() {
		$config = $this->player_config_from( do_shortcode( '[vbfc ' . self::UID . ']' ) );
		$this->assertTrue( $config['controls'] );
		$this->assertTrue( $config['playsinline'] );
		$this->assertFalse( $config['loop'] );
		$this->assertFalse( $config['autoplay'] );
	}

	public function test_poster_attribute() {
		$config = $this->player_config_from( do_shortcode( '[vbfc ' . self::UID . ' poster="https://example.org/p.jpg"]' ) );
		$this->assertSame( 'https://example.org/p.jpg', $config['poster'] );
	}

	public function test_cover_is_ignored() {
		$this->assertSame( self::UID, $this->player_config_from( do_shortcode( '[vbfc ' . self::UID . ' cover="false"]' ) )['uid'] );
	}

	public function test_invalid_uid_renders_nothing() {
		$visible = static function ( $html ) {
			return trim( preg_replace( '/<!--.*?-->/s', '', $html ) );
		};
		$this->assertSame( '', $visible( do_shortcode( '[vbfc nope]' ) ) );
		$this->assertSame( '', $visible( do_shortcode( '[vbfc]' ) ) );
		$this->assertSame( '', $visible( do_shortcode( '[cloudflare_stream https://example.com/video.mp4]' ) ) );
	}

	public function test_attribute_injection_is_escaped() {
		$html = do_shortcode( '[vbfc ' . self::UID . ' caption="<script>alert(1)</script>" poster="javascript:alert(1)"]' );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringNotContainsString( 'javascript:alert', $html );
	}
}
