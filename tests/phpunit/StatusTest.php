<?php
/**
 * Status (spec §3.4).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Status;
use VideoBlockForCloudflare\Options;

/**
 * @covers \VideoBlockForCloudflare\Status
 */
class StatusTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Status', 'Options' );
	}

	public function test_has_credentials() {
		$this->assertTrue( Status::has_credentials() );

		$this->configure( array(), '' );
		$this->assertFalse( Status::has_credentials() );

		$this->configure( array( 'account_id' => '' ) );
		$this->assertFalse( Status::has_credentials() );
	}

	public function test_is_configured_requires_customer_code_and_ok_connection() {
		$this->assertTrue( Status::is_configured() );

		$this->configure( array( 'customer_code' => '' ) );
		$this->assertFalse( Status::is_configured() );

		$this->configure(
			array(
				'customer_code' => CF_Mock::CUSTOMER_CODE,
				'connection'    => array(
					'ok'         => false,
					'checked_at' => time(),
					'error'      => 'x',
				),
			)
		);
		$this->assertFalse( Status::is_configured() );

		$this->unconfigure();
		$this->assertFalse( Status::is_configured() );
	}

	public function test_can_sign() {
		delete_option( 'vbfc_signing_key' );
		$this->assertFalse( Status::can_sign() );
		$this->install_signing_key();
		$this->assertTrue( Status::can_sign() );
	}

	public function test_verify_connection_detects_customer_code() {
		$this->configure(
			array(
				'customer_code' => '',
				'connection'    => array(
					'ok'         => false,
					'checked_at' => 0,
					'error'      => '',
				),
			)
		);
		$connection = Status::verify_connection();

		$this->assertTrue( $connection['ok'] );
		$this->assertGreaterThan( 0, $connection['checked_at'] );
		$this->assertSame( '', $connection['error'] );
		$this->assertSame( CF_Mock::CUSTOMER_CODE, Options::get_customer_code(), 'customer code is auto-detected from playback.hls' );
		$this->assertTrue( Options::get( 'connection' )['ok'] );
		$this->assertTrue( Status::is_configured() );

		$request = CF_Mock::last_request( 'GET', '#^/stream$#' );
		$this->assertNotNull( $request, 'verify_connection lists videos' );
		$this->assertSame( CF_Mock::ACCOUNT_ID, $request['account'] );
		$this->assertSame( 'Bearer ' . CF_Mock::API_TOKEN, $request['headers']['authorization'] );
		$this->assertSame( '1', (string) $request['query']['limit'] );
	}

	public function test_verify_connection_failure() {
		$this->configure( array(), CF_Mock::INVALID_TOKEN );
		$connection = Status::verify_connection();
		$this->assertFalse( $connection['ok'] );
		$this->assertNotSame( '', $connection['error'] );
		$this->assertFalse( Options::get( 'connection' )['ok'] );
		$this->assertFalse( Status::is_configured() );
	}

	public function test_verify_connection_without_credentials_does_not_call_api() {
		$this->unconfigure();
		$connection = Status::verify_connection();
		$this->assertFalse( $connection['ok'] );
		$this->assertSame( 0, CF_Mock::count( null, '#^/stream#' ) );
	}
}
