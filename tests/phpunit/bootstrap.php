<?php
/**
 * PHPUnit bootstrap for Video Block for Cloudflare Stream.
 *
 * Works in two modes:
 *
 * (a) wp-codebox `wordpress.phpunit` (bootstrap-mode=managed). The harness has
 *     already loaded WordPress + the WP test library fixtures (WP_UnitTestCase,
 *     factories, REST test cases), loaded the plugin's main file on
 *     `muplugins_loaded`, activated it and replayed `plugins_loaded`/`init`.
 *     It then requires this file via `bootstrap-files-json`. Detected through
 *     `defined( 'ABSPATH' ) && function_exists( 'add_action' )`.
 *
 * (b) Classic WordPress test library (wp-env, `bin/install-wp-tests.sh`, CI):
 *     `WP_TESTS_DIR` (or `WP_PHPUNIT__DIR`, or /tmp/wordpress-tests-lib) points
 *     at the test library. We load its functions.php, hook the plugin + the
 *     Cloudflare mock on `muplugins_loaded`, then load its bootstrap.php.
 *
 * In both modes the Cloudflare API is mocked (CF_Mock) and unmocked external
 * HTTP requests fail fast.
 *
 * @package VideoBlockForCloudflare\Tests
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.PHP.DiscouragedPHPFunctions

$vbfc_tests_dir  = __DIR__;
$vbfc_plugin_dir = dirname( __DIR__, 2 );

if ( ! defined( 'VBFC_TESTS_DIR' ) ) {
	define( 'VBFC_TESTS_DIR', $vbfc_tests_dir );
}
if ( ! defined( 'VBFC_TESTS_PLUGIN_DIR' ) ) {
	define( 'VBFC_TESTS_PLUGIN_DIR', $vbfc_plugin_dir );
}

if ( defined( 'ABSPATH' ) && function_exists( 'add_action' ) ) {
	/*
	 * Mode (a): WordPress is already loaded (wp-codebox managed harness or any
	 * runner that pre-loads WordPress). Make sure the plugin is loaded/active.
	 */
	if ( ! defined( 'VBFC_TESTS_MODE' ) ) {
		define( 'VBFC_TESTS_MODE', 'preloaded' );
	}

	// Composer autoloader of the plugin (polyfills) when present and not already loaded.
	if ( ! class_exists( 'Yoast\PHPUnitPolyfills\Autoload' ) && is_readable( $vbfc_plugin_dir . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php' ) ) {
		require_once $vbfc_plugin_dir . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
	}

	require_once $vbfc_tests_dir . '/includes/class-cf-mock.php';
	CF_Mock::install();

	if ( ! defined( 'VBFC_VERSION' ) && is_readable( $vbfc_plugin_dir . '/video-block-for-cloudflare.php' ) ) {
		require_once $vbfc_plugin_dir . '/video-block-for-cloudflare.php';
		// plugins_loaded already fired: initialise now.
		if ( class_exists( 'VideoBlockForCloudflare\Plugin' ) && did_action( 'plugins_loaded' ) ) {
			VideoBlockForCloudflare\Plugin::instance()->init();
		}
	}
} else {
	/*
	 * Mode (b): classic WP test library.
	 */
	if ( ! defined( 'VBFC_TESTS_MODE' ) ) {
		define( 'VBFC_TESTS_MODE', 'classic' );
	}

	if ( is_readable( $vbfc_plugin_dir . '/vendor/autoload.php' ) ) {
		require_once $vbfc_plugin_dir . '/vendor/autoload.php';
	}

	$vbfc_wp_tests_dir = getenv( 'WP_TESTS_DIR' );
	if ( ! $vbfc_wp_tests_dir ) {
		$vbfc_wp_tests_dir = getenv( 'WP_PHPUNIT__DIR' );
	}
	if ( ! $vbfc_wp_tests_dir && is_dir( $vbfc_plugin_dir . '/vendor/wp-phpunit/wp-phpunit' ) ) {
		$vbfc_wp_tests_dir = $vbfc_plugin_dir . '/vendor/wp-phpunit/wp-phpunit';
	}
	if ( ! $vbfc_wp_tests_dir ) {
		$vbfc_wp_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
	}

	if ( ! is_readable( $vbfc_wp_tests_dir . '/includes/functions.php' ) ) {
		fwrite( STDERR, "Could not find the WordPress test library in {$vbfc_wp_tests_dir}.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped
		fwrite( STDERR, "Set WP_TESTS_DIR, or run the suite through wp-codebox: npm run test:codebox -- phpunit\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		exit( 1 );
	}

	if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) && is_dir( $vbfc_plugin_dir . '/vendor/yoast/phpunit-polyfills' ) ) {
		define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $vbfc_plugin_dir . '/vendor/yoast/phpunit-polyfills' );
	}

	require_once $vbfc_wp_tests_dir . '/includes/functions.php';

	tests_add_filter(
		'muplugins_loaded',
		static function () use ( $vbfc_plugin_dir, $vbfc_tests_dir ) {
			require_once $vbfc_tests_dir . '/includes/class-cf-mock.php';
			CF_Mock::install();
			require_once $vbfc_plugin_dir . '/video-block-for-cloudflare.php';
		}
	);

	require $vbfc_wp_tests_dir . '/includes/bootstrap.php';

	// Run the activation routine the way activate_plugin() would.
	if ( is_callable( array( 'VideoBlockForCloudflare\Activator', 'activate' ) ) ) {
		VideoBlockForCloudflare\Activator::activate();
	}
}//end if

require_once $vbfc_tests_dir . '/includes/class-testcase.php';
