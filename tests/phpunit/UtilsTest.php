<?php
/**
 * Utils (spec §3.6).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Utils;

/**
 * @covers \VideoBlockForCloudflare\Utils
 */
class UtilsTest extends VBFC_TestCase {

	const UID = 'ea95132c15732412d22c1476fa83f27a';

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Utils' );
	}

	public function test_is_valid_uid() {
		$this->assertTrue( Utils::is_valid_uid( self::UID ) );
		$this->assertTrue( Utils::is_valid_uid( strtoupper( self::UID ) ), 'Upper-case uids are valid (lower-cased before use).' );
		$this->assertFalse( Utils::is_valid_uid( substr( self::UID, 0, 31 ) ) );
		$this->assertFalse( Utils::is_valid_uid( self::UID . 'a' ) );
		$this->assertFalse( Utils::is_valid_uid( 'zz95132c15732412d22c1476fa83f27a' ) );
		$this->assertFalse( Utils::is_valid_uid( '' ) );
		$this->assertFalse( Utils::is_valid_uid( null ) );
		$this->assertFalse( Utils::is_valid_uid( array( self::UID ) ) );
		$this->assertFalse( Utils::is_valid_uid( ' ' . self::UID . "\n<script>" ) );
	}

	public function test_sanitize_uid() {
		$this->assertSame( self::UID, Utils::sanitize_uid( self::UID ) );
		$this->assertSame( self::UID, Utils::sanitize_uid( strtoupper( self::UID ) ) );
		$this->assertSame( self::UID, Utils::sanitize_uid( '  ' . self::UID . '  ' ) );
		$this->assertSame( '', Utils::sanitize_uid( 'not-a-uid' ) );
		$this->assertSame( '', Utils::sanitize_uid( null ) );
		$this->assertSame( '', Utils::sanitize_uid( 123 ) );
	}

	/**
	 * Every URL form listed in spec §3.6.
	 *
	 * @return array
	 */
	public function data_urls() {
		$u = self::UID;
		return array(
			'bare uid'                  => array( $u ),
			'bare uppercase uid'        => array( strtoupper( $u ) ),
			'customer watch'            => array( "https://customer-f33zs165nr7gyfy4.cloudflarestream.com/$u/watch" ),
			'customer iframe'           => array( "https://customer-f33zs165nr7gyfy4.cloudflarestream.com/$u/iframe" ),
			'customer iframe w/ query'  => array( "https://customer-f33zs165nr7gyfy4.cloudflarestream.com/$u/iframe?autoplay=true&muted=true" ),
			'customer hls'              => array( "https://customer-f33zs165nr7gyfy4.cloudflarestream.com/$u/manifest/video.m3u8" ),
			'customer dash'             => array( "https://customer-f33zs165nr7gyfy4.cloudflarestream.com/$u/manifest/video.mpd" ),
			'customer thumbnail'        => array( "https://customer-f33zs165nr7gyfy4.cloudflarestream.com/$u/thumbnails/thumbnail.jpg?time=2s" ),
			'customer download'         => array( "https://customer-f33zs165nr7gyfy4.cloudflarestream.com/$u/downloads/default.mp4" ),
			'watch.cloudflarestream'    => array( "https://watch.cloudflarestream.com/$u" ),
			'iframe.videodelivery'      => array( "https://iframe.videodelivery.net/$u" ),
			'videodelivery manifest'    => array( "https://videodelivery.net/$u/manifest/video.m3u8" ),
			'videodelivery thumbnail'   => array( "https://videodelivery.net/$u/thumbnails/thumbnail.jpg" ),
			'cloudflarestream.com root' => array( "https://cloudflarestream.com/$u/manifest/video.m3u8" ),
			'http scheme'               => array( "http://customer-abc123.cloudflarestream.com/$u/watch" ),
			'trailing slash'            => array( "https://watch.cloudflarestream.com/$u/" ),
		);
	}

	/**
	 * @dataProvider data_urls
	 *
	 * @param string $url URL.
	 */
	public function test_parse_uid_from_url( $url ) {
		$this->assertSame( self::UID, Utils::parse_uid_from_url( $url ) );
	}

	public function data_bad_urls() {
		$u = self::UID;
		return array(
			'empty'             => array( '' ),
			'other host'        => array( "https://example.com/$u/watch" ),
			'youtube'           => array( 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ),
			'short uid'         => array( 'https://watch.cloudflarestream.com/' . substr( $u, 0, 20 ) ),
			'lookalike host'    => array( "https://cloudflarestream.com.evil.example/$u/watch" ),
			'uid in query only' => array( "https://example.com/?v=$u" ),
			'garbage'           => array( 'not a url' ),
		);
	}

	/**
	 * @dataProvider data_bad_urls
	 *
	 * @param string $url URL.
	 */
	public function test_parse_uid_from_url_rejects( $url ) {
		$this->assertSame( '', Utils::parse_uid_from_url( $url ) );
	}

	public function test_url_regex_matches_stream_urls_and_captures_uid() {
		$regex = Utils::url_regex();
		$this->assertIsString( $regex );
		$this->assertNotFalse( @preg_match( $regex, '' ), 'url_regex() must be a valid PCRE' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$u = self::UID;
		foreach ( array(
			"https://customer-f33zs165nr7gyfy4.cloudflarestream.com/$u/watch",
			"https://watch.cloudflarestream.com/$u",
			"https://iframe.videodelivery.net/$u",
			"https://customer-f33zs165nr7gyfy4.cloudflarestream.com/$u/iframe",
		) as $url ) {
			$this->assertSame( 1, preg_match( $regex, $url, $m ), "url_regex should match $url" );
			$this->assertSame( $u, strtolower( $m[1] ), "Group 1 must be the uid for $url" );
		}
		$this->assertSame( 0, preg_match( $regex, 'https://www.youtube.com/watch?v=abc' ) );
	}

	public function test_customer_host() {
		$this->configure( array( 'customer_code' => CF_Mock::CUSTOMER_CODE ) );
		$this->assertSame( 'customer-' . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com', Utils::customer_host() );

		$this->configure( array( 'customer_code' => '' ) );
		$this->assertSame( 'videodelivery.net', Utils::customer_host() );
	}

	public function test_playback_urls() {
		$this->configure( array( 'customer_code' => CF_Mock::CUSTOMER_CODE ) );
		$host = 'https://customer-' . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com/';
		$u    = self::UID;

		$this->assertSame( $host . $u . '/manifest/video.m3u8', Utils::hls_url( $u ) );
		$this->assertSame( $host . $u . '/manifest/video.mpd', Utils::dash_url( $u ) );
		$this->assertSame( $host . $u . '/watch', Utils::watch_url( $u ) );
		$this->assertSame( $host . $u . '/iframe', Utils::iframe_url( $u ) );
		$this->assertSame( $host . $u . '/downloads/default.mp4', Utils::download_url( $u ) );

		// Tokens are used in place of the uid.
		$token = 'eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiJ4In0.c2ln';
		$this->assertSame( $host . $token . '/manifest/video.m3u8', Utils::hls_url( $token ) );
		$this->assertSame( $host . $token . '/iframe', Utils::iframe_url( $token ) );
	}

	public function test_urls_fall_back_to_videodelivery_without_customer_code() {
		$this->configure( array( 'customer_code' => '' ) );
		$this->assertSame( 'https://videodelivery.net/' . self::UID . '/manifest/video.m3u8', Utils::hls_url( self::UID ) );
	}

	public function test_thumbnail_url() {
		$this->configure( array( 'customer_code' => CF_Mock::CUSTOMER_CODE ) );
		$base = 'https://customer-' . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com/' . self::UID . '/thumbnails/thumbnail.jpg';

		$this->assertSame( $base, strtok( Utils::thumbnail_url( self::UID ), '?' ) );

		$url = Utils::thumbnail_url(
			self::UID,
			array(
				'time'   => 12.5,
				'height' => 180,
				'width'  => 320,
				'fit'    => 'crop',
			)
		);
		$this->assertSame( $base, strtok( $url, '?' ) );
		$query = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( '12.5s', $query['time'] );
		$this->assertSame( '180', $query['height'] );
		$this->assertSame( '320', $query['width'] );
		$this->assertSame( 'crop', $query['fit'] );

		$url = Utils::thumbnail_url( self::UID, array( 'time' => 3 ) );
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertMatchesRegularExpression( '/^3(\.0+)?s$/', $query['time'] );
	}

	public function test_format_duration() {
		$this->assertSame( '0:00', Utils::format_duration( 0 ) );
		$this->assertSame( '0:09', Utils::format_duration( 9.4 ) );
		$this->assertSame( '1:05', Utils::format_duration( 65 ) );
		$this->assertSame( '10:00', Utils::format_duration( 600 ) );
		$this->assertSame( '1:00:00', Utils::format_duration( 3600 ) );
		$this->assertSame( '1:02:05', Utils::format_duration( 3725 ) );
	}

	public function test_bool_attr() {
		foreach ( array( true, 1, '1', 'true', 'yes' ) as $truthy ) {
			$this->assertTrue( Utils::bool_attr( $truthy ), var_export( $truthy, true ) . ' should be true' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		}
		foreach ( array( false, 0, '0', '', 'false', 'no', null ) as $falsy ) {
			$this->assertFalse( Utils::bool_attr( $falsy ), var_export( $falsy, true ) . ' should be false' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		}
	}
}
