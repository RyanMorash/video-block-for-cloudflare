<?php
/**
 * Video privacy model: public / private / site default.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * the VIDEOPRESS_PRIVACY three-state model.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Privacy constants and resolution helpers.
 */
final class Privacy {

	/**
	 * Video is public: plays from its plain UID URL.
	 */
	const PUBLIC = 0;

	/**
	 * Video is private: requires a signed playback token.
	 */
	const PRIVATE = 1;

	/**
	 * Video inherits the site-wide default.
	 */
	const SITE_DEFAULT = 2;

	/**
	 * Normalize any input to one of the three constants. Anything that is not
	 * exactly 0 or 1 (int or numeric string) resolves to SITE_DEFAULT.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public static function sanitize( $value ): int {
		if ( is_bool( $value ) ) {
			return self::SITE_DEFAULT;
		}
		if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^\s*\d+\s*$/', $value ) ) || ( is_float( $value ) && floor( $value ) === $value ) ) {
			$value = (int) $value;
			if ( self::PUBLIC === $value || self::PRIVATE === $value || self::SITE_DEFAULT === $value ) {
				return $value;
			}
			return self::SITE_DEFAULT;
		}
		if ( is_string( $value ) ) {
			$value = strtolower( trim( $value ) );
			if ( 'public' === $value ) {
				return self::PUBLIC;
			}
			if ( 'private' === $value ) {
				return self::PRIVATE;
			}
		}
		return self::SITE_DEFAULT;
	}

	/**
	 * Whether the site-wide default resolves to private.
	 *
	 * True when the `private_for_site` setting is on, or when the whole site is
	 * private (`blog_public` = -1, as on WordPress.com/Atomic private sites).
	 *
	 * @return bool
	 */
	public static function site_default_is_private(): bool {
		$private = (bool) Options::get( 'private_for_site', false );
		if ( ! $private && '-1' === (string) get_option( 'blog_public', '1' ) ) {
			$private = true;
		}

		/**
		 * Filters whether the site default privacy is private.
		 *
		 * @param bool $private Whether site-default videos are private.
		 */
		return (bool) apply_filters( 'vbfc_site_default_is_private', $private );
	}

	/**
	 * Resolve a privacy setting to an effective private/public decision.
	 *
	 * @param int $setting Privacy::* value.
	 * @return bool
	 */
	public static function is_private( int $setting ): bool {
		$setting = self::sanitize( $setting );
		if ( self::PRIVATE === $setting ) {
			return true;
		}
		if ( self::PUBLIC === $setting ) {
			return false;
		}
		return self::site_default_is_private();
	}

	/**
	 * Human readable label.
	 *
	 * @param int $setting Privacy::* value.
	 * @return string
	 */
	public static function label( int $setting ): string {
		switch ( self::sanitize( $setting ) ) {
			case self::PUBLIC:
				return __( 'Public', 'video-block-for-cloudflare' );
			case self::PRIVATE:
				return __( 'Private', 'video-block-for-cloudflare' );
			default:
				return __( 'Site default', 'video-block-for-cloudflare' );
		}
	}

	/**
	 * Value → label map for selects.
	 *
	 * @return array<int,string>
	 */
	public static function options(): array {
		return array(
			self::SITE_DEFAULT => self::label( self::SITE_DEFAULT ),
			self::PUBLIC       => self::label( self::PUBLIC ),
			self::PRIVATE      => self::label( self::PRIVATE ),
		);
	}
}
