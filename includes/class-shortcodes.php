<?php
/**
 * [vbfc] and [cloudflare_stream] shortcodes.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/class-block-editor-content.php
 * (videopress_embed_shortcode).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Shortcode handlers.
 */
final class Shortcodes {

	/**
	 * Shortcode tags handled.
	 */
	const TAGS = array( 'vbfc', 'cloudflare_stream' );

	/**
	 * Boolean attributes that may appear as bare positional flags,
	 * e.g. [vbfc <uid> autoplay loop].
	 */
	const FLAGS = array( 'autoplay', 'loop', 'muted', 'controls', 'playsinline', 'cover' );

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'add_shortcodes' ) );
	}

	/**
	 * Register shortcodes.
	 *
	 * @return void
	 */
	public function add_shortcodes(): void {
		foreach ( self::TAGS as $tag ) {
			add_shortcode( $tag, array( __CLASS__, 'render' ) );
		}
	}

	/**
	 * Parse a shortcode boolean ("1", "true", "yes", "on" → true).
	 *
	 * @param mixed $value   Raw value.
	 * @param bool  $fallback Value when unset/empty or unrecognised.
	 * @return bool
	 */
	public static function to_bool( $value, bool $fallback = false ): bool {
		if ( null === $value || '' === $value ) {
			return $fallback;
		}
		if ( is_bool( $value ) ) {
			return $value;
		}
		$value = strtolower( trim( (string) $value ) );
		if ( in_array( $value, array( '1', 'true', 'yes', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $value, array( '0', 'false', 'no', 'off' ), true ) ) {
			return false;
		}
		return $fallback;
	}

	/**
	 * Map shortcode attributes onto Player_Renderer args.
	 *
	 * @param array $atts Raw shortcode attributes.
	 * @return array|null Args, or null when no valid video reference is given.
	 */
	public static function atts_to_args( array $atts ): ?array {
		$flags = array();
		$ref   = '';

		// Positional values: first one is the video reference, others may be flags.
		foreach ( $atts as $key => $value ) {
			if ( ! is_int( $key ) ) {
				continue;
			}
			$value = trim( (string) $value );
			$lower = strtolower( $value );
			if ( in_array( $lower, self::FLAGS, true ) ) {
				$flags[ $lower ] = true;
			} elseif ( '' === $ref && '' !== $value ) {
				$ref = $value;
			}
		}

		$atts = array_change_key_case(
			array_filter(
				$atts,
				static function ( $key ) {
					return ! is_int( $key );
				},
				ARRAY_FILTER_USE_KEY
			),
			CASE_LOWER
		);

		$uid = '';
		$id  = 0;

		foreach ( array( $ref, $atts['uid'] ?? '', $atts['id'] ?? '', $atts['src'] ?? '', $atts['url'] ?? '' ) as $candidate ) {
			$candidate = trim( html_entity_decode( (string) $candidate, ENT_QUOTES ) );
			if ( '' === $candidate ) {
				continue;
			}
			if ( ctype_digit( $candidate ) && ! Utils::is_valid_uid( $candidate ) ) {
				// Numeric id → attachment.
				$attachment_uid = class_exists( Attachment::class ) ? Attachment::get_uid( (int) $candidate ) : '';
				if ( '' !== $attachment_uid ) {
					$uid = $attachment_uid;
					$id  = (int) $candidate;
					break;
				}
				continue;
			}
			$parsed = Utils::sanitize_uid( Utils::is_valid_uid( strtolower( $candidate ) ) ? strtolower( $candidate ) : Utils::parse_uid_from_url( $candidate ) );
			if ( '' !== $parsed ) {
				$uid = $parsed;
				break;
			}
		}

		if ( '' === $uid ) {
			return null;
		}

		$args = array(
			'uid'         => $uid,
			'id'          => $id,
			'autoplay'    => isset( $flags['autoplay'] ) || self::to_bool( $atts['autoplay'] ?? null, false ),
			'loop'        => isset( $flags['loop'] ) || self::to_bool( $atts['loop'] ?? null, false ),
			'muted'       => isset( $flags['muted'] ) || self::to_bool( $atts['muted'] ?? null, false ),
			'controls'    => self::to_bool( $atts['controls'] ?? null, true ),
			'playsinline' => self::to_bool( $atts['playsinline'] ?? null, true ),
		);

		// Width / height → max width + ratio (h is only meaningful with w).
		$w = isset( $atts['w'] ) ? absint( $atts['w'] ) : ( isset( $atts['width'] ) ? absint( $atts['width'] ) : 0 );
		$h = isset( $atts['h'] ) ? absint( $atts['h'] ) : ( isset( $atts['height'] ) ? absint( $atts['height'] ) : 0 );
		if ( $w > 0 ) {
			$args['maxWidth'] = $w . 'px';
			if ( $h > 0 ) {
				$args['videoRatio'] = round( $h / $w * 100, 4 );
			}
		}

		// Start time.
		foreach ( array( 'at', 'start', 'starttime', 't' ) as $key ) {
			if ( isset( $atts[ $key ] ) && '' !== $atts[ $key ] ) {
				$args['startTime'] = self::parse_time( (string) $atts[ $key ] );
				break;
			}
		}

		// Preload (VideoPress alias: preloadcontent).
		$preload = $atts['preload'] ?? ( $atts['preloadcontent'] ?? '' );
		if ( '' !== $preload ) {
			$preload         = strtolower( (string) $preload );
			$args['preload'] = in_array( $preload, array( 'auto', 'metadata', 'none' ), true ) ? $preload : ( self::to_bool( $preload, true ) ? 'metadata' : 'none' );
		}

		if ( ! empty( $atts['poster'] ) ) {
			$args['poster'] = esc_url_raw( (string) $atts['poster'] );
		}
		if ( ! empty( $atts['caption'] ) ) {
			$args['caption'] = wp_kses_post( (string) $atts['caption'] );
		}
		if ( ! empty( $atts['title'] ) ) {
			$args['title'] = sanitize_text_field( (string) $atts['title'] );
		}
		if ( isset( $atts['showtitle'] ) ) {
			$args['showTitle'] = self::to_bool( $atts['showtitle'], false );
		}
		if ( isset( $atts['captions'] ) ) {
			$args['showCaptions'] = self::to_bool( $atts['captions'], false );
		}
		if ( isset( $atts['download'] ) ) {
			$args['allowDownload'] = self::to_bool( $atts['download'], false );
		}
		if ( ! empty( $atts['align'] ) ) {
			$args['align'] = sanitize_key( (string) $atts['align'] );
		}
		if ( ! empty( $atts['class'] ) ) {
			$args['className'] = (string) $atts['class'];
		}
		foreach ( array(
			'sbc'  => 'seekbarColor',
			'sblc' => 'seekbarLoadingColor',
			'sbpc' => 'seekbarPlayedColor',
		) as $short => $key ) {
			if ( ! empty( $atts[ $short ] ) ) {
				$color        = (string) $atts[ $short ];
				$args[ $key ] = preg_match( '/^[0-9a-f]{3,8}$/i', $color ) ? '#' . $color : $color;
			}
		}

		return $args;
	}

	/**
	 * Parse a start time: seconds ("90", "12.5"), "1m30s", "1h2m3s" or "1:30".
	 *
	 * @param string $value Raw value.
	 * @return float Seconds.
	 */
	public static function parse_time( string $value ): float {
		$value = strtolower( trim( $value ) );
		if ( '' === $value ) {
			return 0.0;
		}
		if ( is_numeric( $value ) ) {
			return max( 0.0, (float) $value );
		}
		if ( preg_match( '/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+(?:\.\d+)?)s)?$/', $value, $m ) && '' !== $m[0] ) {
			return (float) ( (int) ( $m[1] ?? 0 ) * 3600 + (int) ( $m[2] ?? 0 ) * 60 ) + (float) ( $m[3] ?? 0 );
		}
		if ( preg_match( '/^(?:(\d+):)?(\d{1,2}):(\d{1,2}(?:\.\d+)?)$/', $value, $m ) ) {
			return (float) ( (int) $m[1] * 3600 + (int) $m[2] * 60 ) + (float) $m[3];
		}
		return 0.0;
	}

	/**
	 * Shortcode callback.
	 *
	 * @param array|string $atts    Attributes.
	 * @param string|null  $content Enclosed content (unused).
	 * @param string       $tag     Shortcode tag.
	 * @return string
	 */
	public static function render( $atts, $content = null, $tag = 'vbfc' ): string {
		$atts = is_array( $atts ) ? $atts : array();
		$args = self::atts_to_args( $atts );

		if ( null === $args ) {
			return '<!-- ' . esc_html__( 'vbfc: missing or invalid Cloudflare Stream video ID', 'video-block-for-cloudflare' ) . ' -->';
		}

		$args['postId'] = (int) get_the_ID();

		/**
		 * Filters shortcode-derived player args.
		 *
		 * @param array  $args Player args.
		 * @param array  $atts Shortcode attributes.
		 * @param string $tag  Shortcode tag.
		 */
		$args = (array) apply_filters( 'vbfc_shortcode_args', $args, $atts, $tag );

		return Player_Renderer::render( $args );
	}
}
