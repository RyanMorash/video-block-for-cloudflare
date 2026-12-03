<?php
/**
 * Options (spec §3.3).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Options;

/**
 * @covers \VideoBlockForCloudflare\Options
 */
class OptionsTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Options' );
	}

	public function test_option_name() {
		$this->assertSame( 'vbfc_settings', Options::OPTION );
	}

	public function test_defaults() {
		$d        = Options::defaults();
		$expected = array(
			'account_id'         => '',
			'customer_code'      => '',
			'private_for_site'   => false,
			'auto_captions'      => false,
			'captions_language'  => '',
			'preload_disabled'   => false,
			'download_disabled'  => false,
			'restrict_origins'   => false,
			'allowed_origins'    => array(),
			'delete_remote'      => true,
			'auto_upload'        => false,
			'token_ttl'          => 3600,
			'webhook_registered' => false,
			'db_version'         => 1,
		);
		foreach ( $expected as $key => $value ) {
			$this->assertArrayHasKey( $key, $d );
			$this->assertSame( $value, $d[ $key ], "Default for $key" );
		}
		$this->assertArrayHasKey( 'connection', $d );
		$this->assertFalse( $d['connection']['ok'] );
		$this->assertSame( 0, $d['connection']['checked_at'] );
		$this->assertSame( '', $d['connection']['error'] );
		foreach ( array( 'api_token', 'signing_key', 'webhook_secret' ) as $secret ) {
			$this->assertArrayNotHasKey( $secret, $d );
		}
	}

	public function test_all_merges_with_defaults() {
		update_option( Options::OPTION, array( 'account_id' => 'abc' ) );
		$all = Options::all();
		$this->assertSame( 'abc', $all['account_id'] );
		$this->assertTrue( $all['delete_remote'] );
		$this->assertSame( 3600, $all['token_ttl'] );

		delete_option( Options::OPTION );
		$this->assertEquals( Options::defaults(), Options::all() );
	}

	public function test_get() {
		$this->configure( array( 'auto_upload' => true ) );
		$this->assertTrue( Options::get( 'auto_upload' ) );
		$this->assertSame( 'fallback', Options::get( 'no_such_key', 'fallback' ) );
		$this->assertNull( Options::get( 'no_such_key' ) );
	}

	public function test_update_sanitizes_and_ignores_unknown_keys() {
		delete_option( Options::OPTION );
		$result = Options::update(
			array(
				'account_id'        => ' 023e105f4ecef8ad9ca31a8372d0c353 ',
				'private_for_site'  => '1',
				'download_disabled' => 'yes',
				'delete_remote'     => '',
				'token_ttl'         => '1200',
				'allowed_origins'   => array( 'cdn.example.com', '<b>bad</b>', '' ),
				'captions_language' => 'fr',
				'evil_key'          => 'x',
			)
		);
		$this->assertIsArray( $result );
		$this->assertEquals( Options::all(), $result );
		$this->assertSame( '023e105f4ecef8ad9ca31a8372d0c353', $result['account_id'] );
		$this->assertTrue( $result['private_for_site'] );
		$this->assertTrue( $result['download_disabled'] );
		$this->assertFalse( $result['delete_remote'] );
		$this->assertSame( 1200, $result['token_ttl'] );
		$this->assertSame( 'fr', $result['captions_language'] );
		$this->assertIsArray( $result['allowed_origins'] );
		$this->assertContains( 'cdn.example.com', $result['allowed_origins'] );
		foreach ( $result['allowed_origins'] as $origin ) {
			$this->assertIsString( $origin );
			$this->assertStringNotContainsString( '<', $origin );
			$this->assertNotSame( '', $origin );
		}
		$this->assertArrayNotHasKey( 'evil_key', $result );
		$this->assertArrayNotHasKey( 'evil_key', get_option( Options::OPTION ) );
	}

	public function test_update_clamps_token_ttl() {
		$this->assertSame( 300, Options::update( array( 'token_ttl' => 10 ) )['token_ttl'] );
		$this->assertSame( 86400, Options::update( array( 'token_ttl' => 999999 ) )['token_ttl'] );
	}

	public function test_update_sanitizes_customer_code() {
		$this->assertSame( CF_Mock::CUSTOMER_CODE, Options::update( array( 'customer_code' => CF_Mock::CUSTOMER_CODE ) )['customer_code'] );
		$code = Options::update( array( 'customer_code' => '<script>alert(1)</script>' ) )['customer_code'];
		$this->assertMatchesRegularExpression( '/^[a-z0-9]*$/', $code );
	}

	public function test_update_keeps_existing_values() {
		$this->configure( array( 'account_id' => 'keepme' ) );
		Options::update( array( 'auto_captions' => true ) );
		$this->assertSame( 'keepme', Options::get( 'account_id' ) );
		$this->assertTrue( Options::get( 'auto_captions' ) );
	}

	public function test_account_id_and_customer_code() {
		$this->configure();
		$this->assertSame( CF_Mock::ACCOUNT_ID, Options::get_account_id() );
		$this->assertSame( CF_Mock::CUSTOMER_CODE, Options::get_customer_code() );
	}

	public function test_api_token_is_stored_separately_and_not_autoloaded() {
		Options::set_api_token( 'secret-token-value' );
		$this->assertSame( 'secret-token-value', Options::get_api_token() );
		$this->assertSame( 'secret-token-value', get_option( 'vbfc_api_token' ) );
		$this->assertStringNotContainsString( 'secret-token-value', wp_json_encode( Options::all() ) );
		$this->assertStringNotContainsString( 'secret-token-value', wp_json_encode( get_option( Options::OPTION ) ) );

		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayNotHasKey( 'vbfc_api_token', wp_load_alloptions(), 'Secrets must not be autoloaded' );
	}

	public function test_signing_key_round_trip() {
		Options::set_signing_key( 'kid123', 'cGVt' );
		$key = Options::get_signing_key();
		$this->assertSame( 'kid123', $key['id'] );
		$this->assertSame( 'cGVt', $key['pem'] );
		$this->assertStringNotContainsString( 'cGVt', wp_json_encode( Options::all() ) );

		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayNotHasKey( 'vbfc_signing_key', wp_load_alloptions() );

		delete_option( 'vbfc_signing_key' );
		$empty = Options::get_signing_key();
		$this->assertIsArray( $empty );
		$this->assertEmpty( isset( $empty['id'] ) ? $empty['id'] : '' );
	}

	public function test_webhook_secret_round_trip() {
		Options::set_webhook_secret( 'whsec' );
		$this->assertSame( 'whsec', Options::get_webhook_secret() );
		$this->assertStringNotContainsString( 'whsec', wp_json_encode( Options::all() ) );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayNotHasKey( 'vbfc_webhook_secret', wp_load_alloptions() );
	}
}
