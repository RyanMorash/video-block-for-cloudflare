<?php
/**
 * PSR-4-like autoloader following the WordPress file naming convention.
 *
 * `VideoBlockForCloudflare\Foo_Bar`        → includes/class-foo-bar.php
 * `VideoBlockForCloudflare\Rest\Foo_Bar`   → includes/rest/class-foo-bar.php
 * `VideoBlockForCloudflare\Api\Client`     → includes/api/class-client.php
 * `VideoBlockForCloudflare\Cli\Command`    → includes/cli/class-command.php
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Class autoloader.
 */
final class Autoloader {

	/**
	 * Root namespace handled by this autoloader (with trailing separator).
	 */
	const PREFIX = 'VideoBlockForCloudflare\\';

	/**
	 * Whether the autoloader has been registered.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Register the autoloader with SPL. Safe to call more than once.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		spl_autoload_register( array( __CLASS__, 'autoload' ) );
		self::$registered = true;
	}

	/**
	 * Base directory classes are loaded from (with trailing slash).
	 *
	 * @return string
	 */
	public static function base_dir(): string {
		return __DIR__ . '/';
	}

	/**
	 * Map a fully-qualified class name to an absolute file path.
	 *
	 * Returns an empty string when the class is outside our namespace.
	 *
	 * @param string $class_name Fully-qualified class name.
	 * @return string
	 */
	public static function file_for( string $class_name ): string {
		$class_name = ltrim( $class_name, '\\' );
		if ( 0 !== strpos( $class_name, self::PREFIX ) ) {
			return '';
		}

		$relative = substr( $class_name, strlen( self::PREFIX ) );
		if ( '' === $relative || false === $relative ) {
			return '';
		}

		$parts = explode( '\\', $relative );
		$class = array_pop( $parts );

		$dirs = array_map( array( __CLASS__, 'slugify' ), $parts );
		$path = self::base_dir();
		if ( ! empty( $dirs ) ) {
			$path .= implode( '/', $dirs ) . '/';
		}

		return $path . 'class-' . self::slugify( $class ) . '.php';
	}

	/**
	 * Autoload callback.
	 *
	 * @param string $class_name Fully-qualified class name.
	 * @return void
	 */
	public static function autoload( $class_name ): void {
		if ( ! is_string( $class_name ) ) {
			return;
		}

		$file = self::file_for( $class_name );
		if ( '' === $file ) {
			return;
		}

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}

	/**
	 * Lower-case a namespace segment / class name and turn `_` into `-`.
	 *
	 * @param string $segment Segment.
	 * @return string
	 */
	private static function slugify( string $segment ): string {
		return strtolower( str_replace( '_', '-', $segment ) );
	}
}
