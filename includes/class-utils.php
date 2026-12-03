<?php
/**
 * Stateless helpers: UID validation/parsing and Stream delivery URLs.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Utility helpers.
 */
final class Utils {

	/**
	 * Hosts (regex fragment) that serve Stream videos at `/<uid>/…`.
	 */
	const HOST_PATTERN = '(?:customer-[a-z0-9]+\.cloudflarestream\.com|(?:watch\.|iframe\.|embed\.|www\.)?cloudflarestream\.com|(?:iframe\.|watch\.|www\.)?videodelivery\.net)';

	/**
	 * Fallback delivery host when the customer code is unknown.
	 */
	const FALLBACK_HOST = 'videodelivery.net';

	/**
	 * Whether a value is a valid Stream UID (32 hex chars, case-insensitive).
	 *
	 * @param mixed $uid Value.
	 * @return bool
	 */
	public static function is_valid_uid( $uid ): bool {
		return is_string( $uid ) && 1 === preg_match( '/^[a-f0-9]{32}$/', strtolower( trim( $uid ) ) );
	}

	/**
	 * Lower-cased UID, or '' when invalid.
	 *
	 * @param mixed $uid Value.
	 * @return string
	 */
	public static function sanitize_uid( $uid ): string {
		if ( ! self::is_valid_uid( $uid ) ) {
			return '';
		}
		return strtolower( trim( $uid ) );
	}

	/**
	 * Extract a Stream UID from a bare UID or any known Stream URL form:
	 *
	 * - `<uid>`
	 * - `https://customer-<code>.cloudflarestream.com/<uid>/(watch|iframe|manifest/video.m3u8|manifest/video.mpd|thumbnails/…|downloads/…)`
	 * - `https://watch.cloudflarestream.com/<uid>`
	 * - `https://iframe.videodelivery.net/<uid>`, `https://videodelivery.net/<uid>/…`
	 * - `https://cloudflarestream.com/<uid>/…`
	 * - Cloudflare dashboard links `https://dash.cloudflare.com/<account>/stream/videos/<uid>`
	 * - Any of the above with a signed token in place of the UID (UID read from the JWT `sub` claim).
	 *
	 * The scheme is optional. Returns '' when no UID can be found.
	 *
	 * @param string $url URL or UID.
	 * @return string
	 */
	public static function parse_uid_from_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}

		$bare = self::sanitize_uid( $url );
		if ( '' !== $bare ) {
			return $bare;
		}

		// `<stream src="uid">` style snippets or iframe embeds pasted as HTML.
		if ( false !== strpos( $url, '<' ) && preg_match( '#(?:src|href)=["\']([^"\']+)["\']#i', $url, $m ) ) {
			return self::parse_uid_from_url( html_entity_decode( $m[1], ENT_QUOTES ) );
		}

		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $url ) ) {
			$url = 'https://' . $url;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		$host     = strtolower( $parts['host'] );
		$path     = isset( $parts['path'] ) ? $parts['path'] : '';
		$segments = array_values( array_filter( explode( '/', $path ), 'strlen' ) );

		if ( 'dash.cloudflare.com' === $host ) {
			$index = array_search( 'videos', $segments, true );
			if ( false !== $index && isset( $segments[ $index + 1 ] ) ) {
				return self::sanitize_uid( $segments[ $index + 1 ] );
			}
			return '';
		}

		if ( ! preg_match( '/^' . self::HOST_PATTERN . '$/', $host ) ) {
			return '';
		}

		// Legacy embed URLs: embed.cloudflarestream.com/embed/…?video=<uid>.
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			if ( isset( $query['video'] ) && is_string( $query['video'] ) && self::is_valid_uid( $query['video'] ) ) {
				return self::sanitize_uid( $query['video'] );
			}
		}

		if ( empty( $segments ) ) {
			return '';
		}

		$first = rawurldecode( $segments[0] );
		$uid   = self::sanitize_uid( $first );
		if ( '' !== $uid ) {
			return $uid;
		}

		return self::uid_from_token( $first );
	}

	/**
	 * Read the `sub` claim of a Stream signed token without verifying it.
	 *
	 * @param string $token JWT.
	 * @return string UID or ''.
	 */
	public static function uid_from_token( string $token ): string {
		$pieces = explode( '.', $token );
		if ( 3 !== count( $pieces ) ) {
			return '';
		}
		$payload = base64_decode( strtr( $pieces[1], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $payload ) {
			return '';
		}
		$claims = json_decode( $payload, true );
		if ( ! is_array( $claims ) || ! isset( $claims['sub'] ) ) {
			return '';
		}
		return self::sanitize_uid( $claims['sub'] );
	}

	/**
	 * Regex used by the embed handler. Group 1 is the UID.
	 *
	 * @return string
	 */
	public static function url_regex(): string {
		return '#^https?://' . self::HOST_PATTERN . '/([a-f0-9]{32})(?:/[^\s?\#]*)?(?:[?\#]\S*)?$#i';
	}

	/**
	 * Delivery host: `customer-<code>.cloudflarestream.com`, or
	 * `videodelivery.net` when the customer code is unknown.
	 *
	 * @return string
	 */
	public static function customer_host(): string {
		$code = Options::get_customer_code();
		$host = '' !== $code ? 'customer-' . $code . '.cloudflarestream.com' : self::FALLBACK_HOST;

		/**
		 * Filters the Stream delivery host.
		 *
		 * @param string $host Host name without scheme.
		 * @param string $code Customer code ('' when unknown).
		 */
		return (string) apply_filters( 'vbfc_customer_host', $host, $code );
	}

	/**
	 * Base URL for a UID or signed token on the delivery host.
	 *
	 * @param string $uid_or_token UID or token.
	 * @return string
	 */
	private static function base_url( string $uid_or_token ): string {
		$id = trim( $uid_or_token );
		if ( self::is_valid_uid( $id ) ) {
			$id = strtolower( $id );
		}
		return 'https://' . self::customer_host() . '/' . rawurlencode( $id );
	}

	/**
	 * HLS manifest URL.
	 *
	 * @param string $uid_or_token UID or token.
	 * @return string
	 */
	public static function hls_url( string $uid_or_token ): string {
		return self::base_url( $uid_or_token ) . '/manifest/video.m3u8';
	}

	/**
	 * DASH manifest URL.
	 *
	 * @param string $uid_or_token UID or token.
	 * @return string
	 */
	public static function dash_url( string $uid_or_token ): string {
		return self::base_url( $uid_or_token ) . '/manifest/video.mpd';
	}

	/**
	 * Stream watch page URL (also used as attachment GUID).
	 *
	 * @param string $uid UID.
	 * @return string
	 */
	public static function watch_url( string $uid ): string {
		return self::base_url( $uid ) . '/watch';
	}

	/**
	 * Stream iframe player URL.
	 *
	 * @param string $uid_or_token UID or token.
	 * @return string
	 */
	public static function iframe_url( string $uid_or_token ): string {
		return self::base_url( $uid_or_token ) . '/iframe';
	}

	/**
	 * Thumbnail URL.
	 *
	 * @param string $uid_or_token UID or token.
	 * @param array  $args         time (seconds number, or Stream duration string like '1m2s'),
	 *                             height, width (ints), fit (crop|clip|scale|fill).
	 * @return string
	 */
	public static function thumbnail_url( string $uid_or_token, array $args = array() ): string {
		$query = array();

		if ( isset( $args['time'] ) && '' !== $args['time'] && null !== $args['time'] ) {
			$time = self::format_time_param( $args['time'] );
			if ( '' !== $time ) {
				$query['time'] = $time;
			}
		}
		foreach ( array( 'height', 'width' ) as $dim ) {
			if ( isset( $args[ $dim ] ) && is_numeric( $args[ $dim ] ) && (int) $args[ $dim ] > 0 ) {
				$query[ $dim ] = (string) min( 4096, (int) $args[ $dim ] );
			}
		}
		if ( isset( $args['fit'] ) && in_array( $args['fit'], array( 'crop', 'clip', 'scale', 'fill' ), true ) ) {
			$query['fit'] = $args['fit'];
		}

		$url = self::base_url( $uid_or_token ) . '/thumbnails/thumbnail.jpg';
		if ( ! empty( $query ) ) {
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		return $url;
	}

	/**
	 * Format a thumbnail `time` parameter (seconds → '12.5s').
	 *
	 * @param mixed $time Seconds (number) or a Stream duration string.
	 * @return string
	 */
	private static function format_time_param( $time ): string {
		if ( is_numeric( $time ) ) {
			$seconds = max( 0.0, (float) $time );
			$str     = rtrim( rtrim( sprintf( '%.3F', $seconds ), '0' ), '.' );
			return ( '' === $str ? '0' : $str ) . 's';
		}
		if ( is_string( $time ) && preg_match( '/^(?:\d+h)?(?:\d+m)?(?:\d+(?:\.\d+)?s)?$/', $time ) ) {
			return $time;
		}
		return '';
	}

	/**
	 * Default MP4 download URL.
	 *
	 * @param string $uid_or_token UID or token.
	 * @return string
	 */
	public static function download_url( string $uid_or_token ): string {
		return self::base_url( $uid_or_token ) . '/downloads/default.mp4';
	}

	/**
	 * Format a duration as H:MM:SS (≥ 1 hour) or M:SS.
	 *
	 * @param float $seconds Seconds.
	 * @return string
	 */
	public static function format_duration( float $seconds ): string {
		if ( ! is_finite( $seconds ) || $seconds < 0 ) {
			$seconds = 0;
		}
		$total = (int) floor( $seconds );
		$hours = intdiv( $total, 3600 );
		$mins  = intdiv( $total % 3600, 60 );
		$secs  = $total % 60;

		if ( $hours > 0 ) {
			return sprintf( '%d:%02d:%02d', $hours, $mins, $secs );
		}
		return sprintf( '%d:%02d', $mins, $secs );
	}

	/**
	 * Loose boolean: true for true, 1, '1', 'true', 'yes', 'on' (case-insensitive).
	 *
	 * @param mixed $v Value.
	 * @return bool
	 */
	public static function bool_attr( $v ): bool {
		if ( is_bool( $v ) ) {
			return $v;
		}
		if ( is_int( $v ) || is_float( $v ) ) {
			return 0 != $v; // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
		}
		if ( is_string( $v ) ) {
			return in_array( strtolower( trim( $v ) ), array( '1', 'true', 'yes', 'on' ), true );
		}
		return false;
	}

	/**
	 * Host names that should be allowed to play videos when
	 * `restrict_origins` is on: home host, admin host, plus configured extras.
	 *
	 * @return string[]
	 */
	public static function allowed_origins(): array {
		$hosts = array();
		foreach ( array( home_url(), site_url(), admin_url() ) as $url ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
			$port = wp_parse_url( $url, PHP_URL_PORT );
			if ( is_string( $host ) && '' !== $host ) {
				$hosts[] = strtolower( $host ) . ( $port && ! in_array( (int) $port, array( 80, 443 ), true ) ? ':' . (int) $port : '' );
			}
		}
		$extra = Options::get( 'allowed_origins', array() );
		if ( is_array( $extra ) ) {
			$hosts = array_merge( $hosts, $extra );
		}

		/**
		 * Filters the allowed origins pushed to Cloudflare.
		 *
		 * @param string[] $hosts Host names.
		 */
		$hosts = (array) apply_filters( 'vbfc_allowed_origins', array_values( array_unique( $hosts ) ) );

		return Options::sanitize_origins( $hosts );
	}
}
