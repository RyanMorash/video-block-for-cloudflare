<?php
/**
 * Plugin Name: VBFC Cloudflare API mock (tests only)
 * Description: Answers Cloudflare Stream API requests made by Video Block for Cloudflare Stream with fixture data inside wp-codebox runtimes. Never install on a real site.
 * Version: 1.0.0
 * Author: Video Block for Cloudflare Stream contributors
 * License: GPL-3.0-or-later
 *
 * Loaded by tests/codebox/*.recipe.json via
 * `inputs.extra_plugins[] = { source: "./cf-api-mock", loadAs: "mu-plugin" }`.
 *
 * It reuses the PHPUnit mock (tests/phpunit/includes/class-cf-mock.php) and
 * the shared fixtures (tests/fixtures/cloudflare/*.json) from the mounted
 * plugin, in persistence mode: every request is appended to the option
 * `vbfc_mock_calls`, overrides are read from `vbfc_mock_overrides` and per-video
 * state from `vbfc_mock_videos`, so separate recipe steps (each a new PHP
 * request) can arrange scenarios and assert on calls.
 *
 * Recipes also define WP_HTTP_BLOCK_EXTERNAL=true so anything the mock does
 * not own fails with `http_request_not_executed` instead of reaching the
 * network (wp-codebox's network policy does not cover PHP's own HTTP).
 *
 * @package VideoBlockForCloudflare\Tests
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'VBFC_CODEBOX_MOCK' ) ) {
	define( 'VBFC_CODEBOX_MOCK', true );
}

/**
 * Locate the shared CF_Mock class file.
 *
 * @return string Path or ''.
 */
function vbfc_codebox_mock_class_file() {
	$candidates = array(
		WP_CONTENT_DIR . '/plugins/video-block-for-cloudflare/tests/phpunit/includes/class-cf-mock.php',
		dirname( __DIR__, 2 ) . '/tests/phpunit/includes/class-cf-mock.php',
		dirname( __DIR__ ) . '/phpunit/includes/class-cf-mock.php',
	);
	$env        = getenv( 'VBFC_CF_MOCK_CLASS' );
	if ( $env ) {
		array_unshift( $candidates, $env );
	}
	foreach ( $candidates as $file ) {
		if ( is_readable( $file ) ) {
			return $file;
		}
	}
	return '';
}

$vbfc_codebox_mock_file = vbfc_codebox_mock_class_file();
if ( '' === $vbfc_codebox_mock_file ) {
	// Fail closed: without the mock no Cloudflare call may leave the sandbox.
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) {
			$host = (string) wp_parse_url( $url, PHP_URL_HOST );
			if ( false !== strpos( $host, 'cloudflare' ) || false !== strpos( $host, 'videodelivery.net' ) ) {
				return new WP_Error( 'vbfc_mock_missing', 'CF_Mock class not found; Cloudflare request blocked: ' . $url );
			}
			return $pre;
		},
		1,
		3
	);
	return;
}

require_once $vbfc_codebox_mock_file;
CF_Mock::$block_unmatched = false;
// WP_HTTP_BLOCK_EXTERNAL handles other hosts; loopback stays usable.
CF_Mock::install( true );

/**
 * Small helpers for recipe run-php steps.
 */
final class VBFC_Codebox {

	/**
	 * Recorded Cloudflare calls (from the option log).
	 *
	 * @param string|null $method Method filter.
	 * @param string|null $regex  Path regex filter.
	 * @return array[]
	 */
	public static function calls( $method = null, $regex = null ) {
		return CF_Mock::find_requests( $method, $regex );
	}

	/**
	 * Clear recorded calls, overrides and per-video state.
	 */
	public static function reset() {
		CF_Mock::reset();
	}

	/**
	 * Assertion collector used by tests/codebox/assert-*.php.
	 *
	 * @var array
	 */
	private static $results = array();

	/**
	 * Record an assertion.
	 *
	 * @param string $name    Name.
	 * @param bool   $ok      Outcome.
	 * @param mixed  $details Details on failure.
	 * @return bool
	 */
	public static function check( $name, $ok, $details = null ) {
		self::$results[] = array(
			'name'    => $name,
			'ok'      => (bool) $ok,
			'details' => $ok ? null : $details,
		);
		return (bool) $ok;
	}

	/**
	 * Print the JSON report and exit non-zero when any check failed.
	 *
	 * @param string $suite Suite name.
	 */
	public static function finish( $suite ) {
		$failed = array_values(
			array_filter(
				self::$results,
				static function ( $r ) {
					return ! $r['ok'];
				}
			)
		);
		echo wp_json_encode(
			array(
				'suite'  => $suite,
				'passed' => count( self::$results ) - count( $failed ),
				'failed' => count( $failed ),
				'checks' => self::$results,
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
		);
		echo "\n";
		self::$results = array();
		if ( $failed ) {
			exit( 1 );
		}
	}
}
