<?php
/**
 * wp-config constant overrides (spec §0, §3.3, §3.9): VBFC_ACCOUNT_ID and
 * VBFC_API_TOKEN win over stored options and are reported by the settings
 * endpoint.
 *
 * Constants cannot be undefined, so each test runs in its own PHP process.
 * The wp-codebox managed harness boots WordPress itself and cannot re-run that
 * bootstrap in a child process, so these tests only run under the classic WP
 * test library (VBFC_TESTS_MODE === 'classic').
 *
 * @package VideoBlockForCloudflare\Tests
 */

/**
 * @covers \VideoBlockForCloudflare\Options
 * @covers \VideoBlockForCloudflare\Rest\Settings_Controller
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ConstantsTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		if ( ! defined( 'VBFC_TESTS_MODE' ) || 'classic' !== VBFC_TESTS_MODE ) {
			$this->markTestSkipped( 'Constant overrides need process isolation (classic WP test library only).' );
		}
		$this->require_classes( 'Options', 'Status', 'Rest\Settings_Controller' );
	}

	public function test_constants_override_options() {
		$this->configure( array( 'account_id' => 'from-option' ), 'token-from-option' );
		define( 'VBFC_ACCOUNT_ID', 'from-constant' );
		define( 'VBFC_API_TOKEN', 'token-from-constant' );

		$this->assertSame( 'from-constant', VideoBlockForCloudflare\Options::get_account_id() );
		$this->assertSame( 'token-from-constant', VideoBlockForCloudflare\Options::get_api_token() );
		$this->assertTrue( VideoBlockForCloudflare\Status::has_credentials() );
	}

	public function test_settings_endpoint_reports_constants_and_hides_token() {
		define( 'VBFC_ACCOUNT_ID', CF_Mock::ACCOUNT_ID );
		define( 'VBFC_API_TOKEN', 'constant-secret-token' );
		$this->login();

		$data = $this->rest( 'GET', '/vbfc/v1/settings' )->get_data();
		$this->assertTrue( $data['api_token_from_constant'] );
		$this->assertTrue( $data['account_id_from_constant'] );
		$this->assertTrue( $data['api_token_set'] );
		$this->assertSame( CF_Mock::ACCOUNT_ID, $data['account_id'] );
		$this->assertStringNotContainsString( 'constant-secret-token', wp_json_encode( $data ) );

		// Saving a token while the constant is defined does not replace the constant.
		$this->rest( 'POST', '/vbfc/v1/settings', array( 'api_token' => 'ignored' ) );
		$this->assertSame( 'constant-secret-token', VideoBlockForCloudflare\Options::get_api_token() );
	}
}
