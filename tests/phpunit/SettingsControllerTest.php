<?php
/**
 * Rest\Settings_Controller (spec §3.9).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Options;

/**
 * @covers \VideoBlockForCloudflare\Rest\Settings_Controller
 */
class SettingsControllerTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Rest\Settings_Controller', 'Options', 'Status' );
	}

	public function test_get_requires_manage_options() {
		$this->assertErrorStatus( 401, $this->rest( 'GET', '/vbfc/v1/settings' ) );
		$this->login( 'editor' );
		$this->assertErrorStatus( 403, $this->rest( 'GET', '/vbfc/v1/settings' ) );
	}

	public function test_get_never_returns_secrets() {
		$this->install_signing_key();
		$this->install_webhook_secret();
		$this->login();

		$response = $this->rest( 'GET', '/vbfc/v1/settings' );
		$this->assertStatus( 200, $response );
		$data = $response->get_data();
		$json = wp_json_encode( $data );

		$this->assertStringNotContainsString( CF_Mock::API_TOKEN, $json );
		$this->assertStringNotContainsString( CF_Mock::WEBHOOK_SECRET, $json );
		$fixture = CF_Mock::fixture( 'signing-key' );
		$this->assertStringNotContainsString( substr( $fixture['result']['pem'], 0, 40 ), $json );
		$this->assertArrayNotHasKey( 'api_token', $data );

		$this->assertTrue( $data['api_token_set'] );
		$this->assertSame( defined( 'VBFC_API_TOKEN' ), $data['api_token_from_constant'] );
		$this->assertSame( defined( 'VBFC_ACCOUNT_ID' ), $data['account_id_from_constant'] );
		$this->assertSame( CF_Mock::SIGNING_KEY_ID, $data['signing_key_id'] );
		$this->assertIsBool( $data['can_sign'] );
		$this->assertSame( rest_url( 'vbfc/v1/webhook' ), $data['webhook_url'] );
		$this->assertTrue( $data['is_configured'] );
		$this->assertSame( CF_Mock::ACCOUNT_ID, $data['account_id'] );
		foreach ( array_keys( Options::defaults() ) as $key ) {
			$this->assertArrayHasKey( $key, $data, "settings response includes $key" );
		}
	}

	public function test_post_updates_settings() {
		$this->login();
		$response = $this->rest(
			'POST',
			'/vbfc/v1/settings',
			array(
				'private_for_site' => true,
				'token_ttl'        => 900,
				'allowed_origins'  => array( 'cdn.example.com' ),
			)
		);
		$this->assertStatus( 200, $response );
		$data = $response->get_data();
		$this->assertTrue( $data['private_for_site'] );
		$this->assertSame( 900, $data['token_ttl'] );
		$this->assertTrue( Options::get( 'private_for_site' ) );
		$this->assertSame( CF_Mock::API_TOKEN, Options::get_api_token(), 'Omitted token is unchanged' );
	}

	public function test_post_empty_token_keeps_existing_token() {
		$this->login();
		$this->assertStatus( 200, $this->rest( 'POST', '/vbfc/v1/settings', array( 'api_token' => '' ) ) );
		$this->assertSame( CF_Mock::API_TOKEN, Options::get_api_token() );
	}

	public function test_post_new_credentials_verifies_connection() {
		$this->unconfigure();
		$this->login();
		$response = $this->rest(
			'POST',
			'/vbfc/v1/settings',
			array(
				'account_id' => CF_Mock::ACCOUNT_ID,
				'api_token'  => 'brand-new-token',
			)
		);
		$this->assertStatus( 200, $response );
		$this->assertSame( 'brand-new-token', Options::get_api_token() );
		$this->assertStringNotContainsString( 'brand-new-token', wp_json_encode( $response->get_data() ) );

		$request = CF_Mock::last_request( 'GET', '#^/stream$#' );
		$this->assertNotNull( $request, 'Saving credentials verifies the connection' );
		$this->assertSame( 'Bearer brand-new-token', $request['headers']['authorization'] );
		$this->assertTrue( $response->get_data()['is_configured'] );
		$this->assertSame( CF_Mock::CUSTOMER_CODE, Options::get_customer_code() );
	}

	public function test_post_requires_manage_options() {
		$this->login( 'editor' );
		$this->assertErrorStatus( 403, $this->rest( 'POST', '/vbfc/v1/settings', array( 'private_for_site' => true ) ) );
		$this->assertNotTrue( Options::get( 'private_for_site' ) );
	}

	public function test_verify_route() {
		$this->login();
		$response = $this->rest( 'POST', '/vbfc/v1/settings/verify' );
		$this->assertStatus( 200, $response );
		$this->assertTrue( $response->get_data()['ok'] );

		$this->configure( array(), CF_Mock::INVALID_TOKEN );
		$data = $this->rest( 'POST', '/vbfc/v1/settings/verify' )->get_data();
		$this->assertFalse( $data['ok'] );
		$this->assertNotEmpty( $data['error'] );
	}

	public function test_verify_route_permissions() {
		$this->login( 'author' );
		$this->assertErrorStatus( 403, $this->rest( 'POST', '/vbfc/v1/settings/verify' ) );
	}

	public function test_signing_key_route() {
		delete_option( 'vbfc_signing_key' );
		$this->login();
		$response = $this->rest( 'POST', '/vbfc/v1/settings/signing-key' );
		$this->assertStatus( 200, $response );
		$this->assertSame( CF_Mock::SIGNING_KEY_ID, $response->get_data()['signing_key_id'] );
		$this->assertSame( 1, CF_Mock::count( 'POST', '#^/stream/keys$#' ) );
		$this->assertSame( CF_Mock::SIGNING_KEY_ID, Options::get_signing_key()['id'] );
		$this->assertStringNotContainsString( 'BEGIN', wp_json_encode( $response->get_data() ) );
		$this->assertStringNotContainsString( CF_Mock::fixture( 'signing-key' )['result']['pem'], wp_json_encode( $response->get_data() ) );

		$this->login( 'editor' );
		$this->assertErrorStatus( 403, $this->rest( 'POST', '/vbfc/v1/settings/signing-key' ) );
	}

	public function test_webhook_register_and_unregister() {
		$this->login();
		$response = $this->rest( 'POST', '/vbfc/v1/settings/webhook' );
		$this->assertStatus( 200, $response );
		$this->assertSame( rest_url( 'vbfc/v1/webhook' ), $response->get_data()['webhook_url'] );

		$put = CF_Mock::last_request( 'PUT', '#^/stream/webhook$#' );
		$this->assertNotNull( $put );
		$this->assertSame( rest_url( 'vbfc/v1/webhook' ), $put['json']['notificationUrl'] );
		$this->assertSame( CF_Mock::WEBHOOK_SECRET, Options::get_webhook_secret() );
		$this->assertTrue( Options::get( 'webhook_registered' ) );
		$this->assertStringNotContainsString( CF_Mock::WEBHOOK_SECRET, wp_json_encode( $response->get_data() ) );

		$response = $this->rest( 'DELETE', '/vbfc/v1/settings/webhook' );
		$this->assertStatus( 200, $response );
		$this->assertSame( 1, CF_Mock::count( 'DELETE', '#^/stream/webhook$#' ) );
		$this->assertFalse( Options::get( 'webhook_registered' ) );
	}

	public function test_webhook_requires_manage_options() {
		$this->login( 'editor' );
		$this->assertErrorStatus( 403, $this->rest( 'POST', '/vbfc/v1/settings/webhook' ) );
		$this->assertErrorStatus( 403, $this->rest( 'DELETE', '/vbfc/v1/settings/webhook' ) );
		$this->assertSame( 0, CF_Mock::count( null, '#^/stream/webhook$#' ) );
	}

	public function test_storage_is_cached() {
		delete_transient( 'vbfc_storage_usage' );
		$this->login( 'author' );
		$first = $this->rest( 'GET', '/vbfc/v1/settings/storage' );
		$this->assertStatus( 200, $first );
		$this->assertStringContainsString( '321.5', wp_json_encode( $first->get_data() ) );

		$second = $this->rest( 'GET', '/vbfc/v1/settings/storage' );
		$this->assertStatus( 200, $second );
		$this->assertSame( 1, CF_Mock::count( 'GET', '#^/stream/storage-usage$#' ), 'Storage usage is cached in a transient' );
		$this->assertNotFalse( get_transient( 'vbfc_storage_usage' ) );
	}

	public function test_storage_requires_upload_files() {
		$this->login( 'contributor' );
		$this->assertErrorStatus( 403, $this->rest( 'GET', '/vbfc/v1/settings/storage' ) );
	}
}
