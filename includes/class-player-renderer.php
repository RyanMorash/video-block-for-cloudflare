<?php
/**
 * Player markup builder shared by the video block, shortcodes, embeds,
 * core/video swaps and playlists.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/class-initializer.php
 * (render_videopress_video_block) and class-inline-player.php (facade).
 *
 * The output is a lightweight facade (poster + play button) carrying the
 * player configuration as JSON in `data-vbfc-player`; `build/player/index.js`
 * upgrades it to a video.js player. Playback tokens for private videos are
 * never printed (page caches) — the player fetches them from the REST API.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Player renderer (all static).
 */
final class Player_Renderer {

	/**
	 * Playback rates offered when the playbackRates option is on.
	 */
	const PLAYBACK_RATES = array( 0.5, 0.75, 1, 1.25, 1.5, 2 );

	/**
	 * Allowed preload values.
	 */
	const PRELOAD_VALUES = array( 'auto', 'metadata', 'none' );

	/**
	 * Allowed text-track kinds.
	 */
	const TRACK_KINDS = array( 'subtitles', 'captions', 'descriptions', 'chapters', 'metadata' );

	/**
	 * Allowed alignments.
	 */
	const ALIGNMENTS = array( 'left', 'center', 'right', 'wide', 'full' );

	/**
	 * Allowed ratings (VideoPress values).
	 */
	const RATINGS = array( 'G', 'PG-13', 'R-17', 'X-18' );

	/**
	 * Default preview-on-hover loop duration in milliseconds (VideoPress default).
	 */
	const PREVIEW_LOOP_DEFAULT_MS = 5000;

	/**
	 * Number of players rendered during this request.
	 *
	 * @var int
	 */
	private static $instances = 0;

	/**
	 * Block render callback for vbfc/video.
	 *
	 * @param array          $attributes Block attributes.
	 * @param string         $content    Saved inner HTML (unused; the block saves null).
	 * @param \WP_Block|null $block      Block instance.
	 * @return string
	 */
	public static function render_block( array $attributes, string $content = '', $block = null ): string {
		$args = $attributes;

		if ( ! isset( $args['postId'] ) ) {
			$args['postId'] = self::context_post_id( $block );
		}

		// Legacy/static markup fallback: pull caption and anchor out of saved HTML.
		if ( empty( $args['caption'] ) && '' !== $content && preg_match( '#<figcaption[^>]*>(.*?)</figcaption>#is', $content, $m ) ) {
			$args['caption'] = $m[1];
		}
		if ( empty( $args['anchor'] ) && '' !== $content && preg_match( '#<figure[^>]*\sid="([^"]+)"#i', $content, $m ) ) {
			$args['anchor'] = $m[1];
		}

		$args['_block'] = 'vbfc/video';

		return self::render( $args );
	}

	/**
	 * Render a player.
	 *
	 * @param array $args Player args (block attribute names, see normalize_args()).
	 * @return string HTML.
	 */
	public static function render( array $args ): string {
		$block_name = isset( $args['_block'] ) ? (string) $args['_block'] : '';
		$a          = self::normalize_args( $args );

		if ( '' === $a['uid'] ) {
			if ( self::is_editor_context() ) {
				return sprintf(
					'<div class="vbfc-player-notice">%s</div>',
					esc_html__( 'This Cloudflare Stream video is missing or its video ID is invalid.', 'video-block-for-cloudflare' )
				);
			}
			return '';
		}

		$config = self::player_config( $a );

		++self::$instances;

		// Figure attributes.
		$classes = array( 'vbfc-player' );
		$styles  = array();

		if ( '' !== $a['maxWidth'] && '100%' !== $a['maxWidth'] ) {
			$classes[] = 'vbfc-player--has-max-width';
			$styles[]  = 'max-width:' . $a['maxWidth'];
		}
		if ( '' !== $a['seekbarColor'] ) {
			$styles[] = '--vbfc-seekbar:' . $a['seekbarColor'];
		}
		if ( '' !== $a['seekbarLoadingColor'] ) {
			$styles[] = '--vbfc-loaded:' . $a['seekbarLoadingColor'];
		}
		if ( '' !== $a['seekbarPlayedColor'] ) {
			$styles[] = '--vbfc-played:' . $a['seekbarPlayedColor'];
		}

		$figure_attributes = self::figure_attributes( $a, $classes, $styles, $block_name );

		// Wrapper aspect ratio.
		$aspect = self::aspect_ratio( $a );

		$title      = $config['title'];
		$play_label = '' !== $title
			/* translators: %s: video title. */
			? sprintf( __( 'Play video: %s', 'video-block-for-cloudflare' ), $title )
			: __( 'Play video', 'video-block-for-cloudflare' );
		$link_text   = '' !== $title ? $title : __( 'Watch video', 'video-block-for-cloudflare' );
		$config_json = wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );

		$html  = '<figure ' . $figure_attributes . '>';
		$html .= '<div class="vbfc-player__wrapper" style="' . esc_attr( 'aspect-ratio: ' . $aspect . ';' ) . '">';
		$html .= '<div class="vbfc-player__facade" data-vbfc-player="' . esc_attr( (string) $config_json ) . '">';
		if ( '' !== $config['poster'] ) {
			$html .= '<img class="vbfc-player__poster" src="' . esc_url( $config['poster'] ) . '" alt="" loading="lazy" decoding="async" />';
		}
		$html .= '<button type="button" class="vbfc-player__play" aria-label="' . esc_attr( $play_label ) . '">';
		$html .= self::play_icon();
		$html .= '</button>';
		$html .= '<noscript><a href="' . esc_url( Utils::watch_url( $a['uid'] ) ) . '">' . esc_html( $link_text ) . '</a></noscript>';
		$html .= '</div>';
		$html .= '</div>';
		if ( '' !== $a['caption'] ) {
			$html .= '<figcaption class="wp-element-caption">' . $a['caption'] . '</figcaption>';
		}
		$html .= '</figure>';

		self::enqueue();

		/**
		 * Filters the player HTML.
		 *
		 * @param string $html   Player markup.
		 * @param array  $args   Normalized args.
		 * @param array  $config Player config.
		 */
		return (string) apply_filters( 'vbfc_player_html', $html, $a, $config );
	}

	/**
	 * Fill defaults and sanitize player args.
	 *
	 * @param array $args Raw args.
	 * @return array
	 */
	public static function normalize_args( array $args ): array {
		if ( ! empty( $args['_normalized'] ) ) {
			return $args;
		}

		$defaults = array(
			'uid'                 => '',
			'id'                  => 0,
			'src'                 => '',
			'postId'              => 0,
			'autoplay'            => false,
			'controls'            => true,
			'loop'                => false,
			'muted'               => false,
			'playsinline'         => true,
			'preload'             => 'metadata',
			'poster'              => '',
			'posterData'          => array(),
			'startTime'           => 0,
			'caption'             => '',
			'align'               => '',
			'maxWidth'            => '100%',
			'videoRatio'          => 0,
			'seekbarColor'        => '',
			'seekbarLoadingColor' => '',
			'seekbarPlayedColor'  => '',
			'tracks'              => array(),
			'showCaptions'        => false,
			'playbackRates'       => true,
			'showTitle'           => false,
			'title'               => '',
			'description'         => '',
			'privacySetting'      => Privacy::SITE_DEFAULT,
			'allowDownload'       => null,
			'anchor'              => '',
			'className'           => '',
			'chapters'            => true,
			'qualityMenu'         => true,
			'rating'              => '',
			'duration'            => 0,
			'isExample'           => false,
		);

		$args = array_merge( $defaults, array_intersect_key( $args, $defaults ) );
		$a    = array();

		// Identity.
		$uid = Utils::sanitize_uid( is_string( $args['uid'] ) ? $args['uid'] : '' );
		if ( '' === $uid && is_string( $args['uid'] ) && '' !== $args['uid'] ) {
			$uid = Utils::sanitize_uid( Utils::parse_uid_from_url( $args['uid'] ) );
		}
		$id = absint( $args['id'] );
		if ( '' === $uid && $id ) {
			$uid = self::uid_for_attachment( $id );
		}
		if ( '' === $uid && is_string( $args['src'] ) && '' !== $args['src'] ) {
			$uid = Utils::sanitize_uid( Utils::parse_uid_from_url( $args['src'] ) );
		}
		if ( $id && '' !== $uid ) {
			$attachment_uid = self::uid_for_attachment( $id );
			// Ignore a stale attachment id that points at another video
			// (but keep it when it holds the pre-trim original).
			if ( '' !== $attachment_uid && $attachment_uid !== $uid && get_post_meta( $id, '_vbfc_original_uid', true ) !== $uid ) {
				$id = 0;
			}
		}
		if ( ! $id && '' !== $uid ) {
			$id = self::attachment_for_uid( $uid );
		}
		$a['uid']    = $uid;
		$a['id']     = $id;
		$a['postId'] = absint( $args['postId'] );

		// Booleans.
		foreach ( array( 'autoplay', 'controls', 'loop', 'muted', 'playsinline', 'showCaptions', 'playbackRates', 'showTitle', 'chapters', 'qualityMenu', 'isExample' ) as $key ) {
			$a[ $key ] = Utils::bool_attr( $args[ $key ] );
		}

		// Preload.
		$preload      = is_string( $args['preload'] ) ? strtolower( $args['preload'] ) : 'metadata';
		$a['preload'] = in_array( $preload, self::PRELOAD_VALUES, true ) ? $preload : 'metadata';

		// Poster.
		$a['poster']     = is_string( $args['poster'] ) ? esc_url_raw( $args['poster'] ) : '';
		$a['posterData'] = self::sanitize_poster_data( $args['posterData'] );

		// Times.
		$a['startTime'] = is_numeric( $args['startTime'] ) ? max( 0.0, (float) $args['startTime'] ) : 0.0;
		$a['duration']  = is_numeric( $args['duration'] ) ? max( 0.0, (float) $args['duration'] ) : 0.0;

		// Caption (rich text).
		$a['caption'] = is_string( $args['caption'] ) ? trim( wp_kses_post( $args['caption'] ) ) : '';

		// Layout.
		$align           = is_string( $args['align'] ) ? $args['align'] : '';
		$a['align']      = in_array( $align, self::ALIGNMENTS, true ) ? $align : '';
		$a['maxWidth']   = self::sanitize_css_length( $args['maxWidth'] );
		$ratio           = is_numeric( $args['videoRatio'] ) ? (float) $args['videoRatio'] : 0.0;
		$a['videoRatio'] = ( $ratio > 0 && $ratio <= 1000 ) ? $ratio : 0.0;

		// Colours.
		foreach ( array( 'seekbarColor', 'seekbarLoadingColor', 'seekbarPlayedColor' ) as $key ) {
			$a[ $key ] = self::sanitize_color( $args[ $key ] );
		}

		// Tracks.
		$a['tracks'] = self::sanitize_tracks( $args['tracks'] );

		// Text.
		$a['title']       = is_string( $args['title'] ) ? sanitize_text_field( $args['title'] ) : '';
		$a['description'] = is_string( $args['description'] ) ? sanitize_textarea_field( $args['description'] ) : '';

		// Privacy & download.
		$a['privacySetting'] = Privacy::sanitize( $args['privacySetting'] );
		$a['allowDownload']  = ( null === $args['allowDownload'] || '' === $args['allowDownload'] ) ? null : Utils::bool_attr( $args['allowDownload'] );

		// Rating.
		$rating      = is_string( $args['rating'] ) ? strtoupper( trim( $args['rating'] ) ) : '';
		$a['rating'] = in_array( $rating, self::RATINGS, true ) ? $rating : '';

		// Attributes.
		$a['anchor']    = is_string( $args['anchor'] ) ? self::sanitize_anchor( $args['anchor'] ) : '';
		$a['className'] = is_string( $args['className'] ) ? self::sanitize_class_list( $args['className'] ) : '';

		$a['_normalized'] = true;

		/**
		 * Filters normalized player args.
		 *
		 * @param array $a    Normalized args.
		 * @param array $args Raw args.
		 */
		$filtered = apply_filters( 'vbfc_player_args', $a, $args );
		if ( is_array( $filtered ) ) {
			$a                = array_merge( $a, $filtered );
			$a['_normalized'] = true;
		}

		return $a;
	}

	/**
	 * Build the JSON configuration consumed by src/player.
	 *
	 * @param array $args Player args (normalized or raw).
	 * @return array
	 */
	public static function player_config( array $args ): array {
		$a    = self::normalize_args( $args );
		$uid  = $a['uid'];
		$id   = $a['id'];
		$post = $a['postId'];

		$is_private = '' !== $uid && self::is_private_video( $uid, $id, $a['privacySetting'] );

		// Title/description fall back to the attachment.
		$title       = $a['title'];
		$description = $a['description'];
		if ( $id ) {
			$attachment = get_post( $id );
			if ( $attachment ) {
				if ( '' === $title ) {
					$title = wp_strip_all_tags( (string) $attachment->post_title );
				}
				if ( '' === $description ) {
					$description = wp_strip_all_tags( (string) $attachment->post_content );
				}
			}
		}

		// Playback flags.
		$autoplay    = $a['autoplay'];
		$muted       = $a['muted'];
		$playsinline = $a['playsinline'];
		$preview     = null;

		if ( ! empty( $a['posterData']['previewOnHover'] ) ) {
			$at_ms       = isset( $a['posterData']['previewAtTime'] ) ? (float) $a['posterData']['previewAtTime'] : 0.0;
			$duration_ms = isset( $a['posterData']['previewLoopDuration'] ) && $a['posterData']['previewLoopDuration'] > 0
				? (float) $a['posterData']['previewLoopDuration']
				: (float) self::PREVIEW_LOOP_DEFAULT_MS;
			$preview     = array(
				'atTime'     => round( $at_ms / 1000, 3 ),
				'duration'   => round( $duration_ms / 1000, 3 ),
				'atTimeMs'   => (int) $at_ms,
				'durationMs' => (int) $duration_ms,
			);
			// Preview on hover plays muted (VideoPress forces muted too).
			$muted = true;
		}

		if ( $autoplay ) {
			$muted       = true;
			$playsinline = true;
		}

		$preload = $a['preload'];
		if ( Utils::bool_attr( Options::get( 'preload_disabled', false ) ) ) {
			$preload = 'none';
		}

		// Sources.
		$sources = array();
		if ( '' !== $uid && ! $is_private ) {
			$sources[] = array(
				'src'  => Utils::hls_url( $uid ),
				'type' => 'application/x-mpegURL',
			);
		}

		// Tracks.
		$tracks = self::build_tracks( $uid, $id, $post, $a['tracks'], $a['showCaptions'] );

		// Chapters.
		$chapters = null;
		if ( $a['chapters'] && '' !== $uid ) {
			if ( $id && '' !== (string) get_post_meta( $id, '_vbfc_chapters_vtt', true ) ) {
				$chapters = self::with_post_id( rest_url( sprintf( 'vbfc/v1/chapters/%s.vtt', $uid ) ), $post );
			} else {
				foreach ( $a['tracks'] as $track ) {
					if ( 'chapters' === $track['kind'] && '' !== $track['src'] ) {
						$chapters = $track['src'];
						break;
					}
				}
			}
		}

		// Download.
		$download = null;
		if ( '' !== $uid && ! $is_private && ! Utils::bool_attr( Options::get( 'download_disabled', false ) ) ) {
			$allow = $a['allowDownload'];
			if ( null === $allow ) {
				$allow = $id ? Utils::bool_attr( get_post_meta( $id, '_vbfc_allow_download', true ) ) : false;
			}
			if ( $allow ) {
				$url = $id ? (string) get_post_meta( $id, '_vbfc_download_url', true ) : '';
				if ( '' === $url && ! $id ) {
					$url = Utils::download_url( $uid );
				}
				$download = '' !== $url ? esc_url_raw( $url ) : null;
			}
		}

		// Rating.
		$rating = $a['rating'];
		if ( '' === $rating && $id ) {
			$stored = strtoupper( (string) get_post_meta( $id, '_vbfc_rating', true ) );
			$rating = in_array( $stored, self::RATINGS, true ) ? $stored : '';
		}

		$duration = $a['duration'];
		if ( $duration <= 0 && $id ) {
			$duration = max( 0.0, (float) get_post_meta( $id, '_vbfc_duration', true ) );
		}

		// Processing state, so the player can explain instead of failing to load.
		$status = '';
		$ready  = true;
		if ( $id && '' !== $uid ) {
			$status = (string) get_post_meta( $id, '_vbfc_status', true );
			$ready  = 'ready' === $status || Utils::bool_attr( get_post_meta( $id, '_vbfc_ready', true ) );
			if ( '' === $status ) {
				$ready = true; // Unknown (e.g. legacy data): try to play.
			}
		}

		$config = array(
			'uid'            => $uid,
			'postId'         => $post,
			'attachmentId'   => $id,
			'status'         => $status,
			'ready'          => $ready,
			'needsToken'     => $is_private,
			'sources'        => $sources,
			'poster'         => self::resolve_poster( $a, $is_private ),
			'title'          => $title,
			'description'    => $description,
			'autoplay'       => $autoplay,
			'controls'       => $a['controls'],
			'loop'           => $a['loop'],
			'muted'          => $muted,
			'playsinline'    => $playsinline,
			'preload'        => $preload,
			'startTime'      => $a['startTime'],
			'duration'       => $duration,
			'tracks'         => $tracks,
			'chapters'       => $chapters,
			'showCaptions'   => $a['showCaptions'],
			'playbackRates'  => $a['playbackRates'] ? self::PLAYBACK_RATES : array(),
			'download'       => $download,
			'qualityMenu'    => $a['qualityMenu'],
			'showTitle'      => $a['showTitle'],
			'previewOnHover' => $preview,
			'rating'         => '' !== $rating ? $rating : 'G',
			'i18n'           => array(
				'privateError'    => __( 'This video is private. You do not have permission to watch it.', 'video-block-for-cloudflare' ),
				'loadError'       => __( 'This video could not be loaded.', 'video-block-for-cloudflare' ),
				'processingError' => __( 'This video is still being processed. Please try again in a few minutes.', 'video-block-for-cloudflare' ),
				'videoError'      => __( 'This video is not available.', 'video-block-for-cloudflare' ),
			),
		);

		// A trusted template (not post content) rendered a private video for this
		// page: let the token endpoint authorise it for visitors of the page.
		if ( $is_private && '' !== $uid && class_exists( Access_Control::class ) && Access_Control::is_trusted_render_context() ) {
			Access_Control::record_rendered_uids( (int) $post, $uid );
		}

		/**
		 * Filters the player configuration printed into data-vbfc-player.
		 *
		 * @param array $config Player config.
		 * @param array $a      Normalized args.
		 */
		$config = apply_filters( 'vbfc_player_config', $config, $a );

		return is_array( $config ) ? $config : array();
	}

	/**
	 * Enqueue the player bundle.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		Assets::ensure_registered();
		wp_enqueue_script( Assets::PLAYER_HANDLE );
		wp_enqueue_style( Assets::PLAYER_HANDLE );
	}

	/**
	 * Whether we are rendering for the editor / a REST response.
	 *
	 * @return bool
	 */
	public static function is_editor_context(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}
		return function_exists( 'wp_is_json_request' ) && wp_is_json_request();
	}

	/**
	 * Determine the effective privacy of a video.
	 *
	 * @param string $uid             Stream UID.
	 * @param int    $id              Attachment ID (0 if unknown).
	 * @param int    $privacy_setting Privacy::* from the block/shortcode.
	 * @return bool
	 */
	public static function is_private_video( string $uid, int $id, int $privacy_setting ): bool {
		if ( Privacy::PRIVATE === $privacy_setting ) {
			$private = true;
		} elseif ( $id ) {
			$private = Utils::bool_attr( get_post_meta( $id, '_vbfc_require_signed', true ) )
				|| ( class_exists( Attachment::class ) ? Attachment::is_private( $id ) : Privacy::is_private( Privacy::sanitize( get_post_meta( $id, '_vbfc_privacy', true ) ) ) );
		} elseif ( Privacy::PUBLIC === $privacy_setting ) {
			$private = false;
		} elseif ( class_exists( Access_Control::class ) ) {
			$private = Access_Control::is_uid_private( $uid );
		} else {
			$private = Privacy::is_private( Privacy::SITE_DEFAULT );
		}

		/**
		 * Filters whether a video is treated as private (signed playback).
		 *
		 * @param bool   $private         Effective privacy.
		 * @param string $uid             Stream UID.
		 * @param int    $id              Attachment ID.
		 * @param int    $privacy_setting Block/shortcode privacy setting.
		 */
		return (bool) apply_filters( 'vbfc_is_video_private', $private, $uid, $id, $privacy_setting );
	}

	/**
	 * Resolve the server-side poster URL.
	 *
	 * Private videos only get a custom (media library / non-Stream) poster:
	 * an unsigned Stream thumbnail would 401.
	 *
	 * @param array $a          Normalized args.
	 * @param bool  $is_private Effective privacy.
	 * @return string
	 */
	private static function resolve_poster( array $a, bool $is_private ): string {
		$uid         = $a['uid'];
		$id          = $a['id'];
		$poster_data = $a['posterData'];
		$candidates  = array();

		if ( isset( $poster_data['type'] ) && 'media-library' === $poster_data['type'] ) {
			if ( ! empty( $poster_data['url'] ) ) {
				$candidates[] = $poster_data['url'];
			} elseif ( ! empty( $poster_data['id'] ) ) {
				$candidates[] = (string) wp_get_attachment_image_url( (int) $poster_data['id'], 'large' );
			}
		}

		if ( isset( $poster_data['type'] ) && 'video-frame' === $poster_data['type'] && isset( $poster_data['atTime'] ) && ! $is_private && '' !== $uid ) {
			$candidates[] = Utils::thumbnail_url( $uid, array( 'time' => max( 0, (float) $poster_data['atTime'] ) / 1000 ) );
		}

		if ( '' !== $a['poster'] ) {
			$candidates[] = $a['poster'];
		}

		if ( $id ) {
			$poster_id = absint( get_post_meta( $id, '_vbfc_poster_id', true ) );
			if ( $poster_id ) {
				$candidates[] = (string) wp_get_attachment_image_url( $poster_id, 'large' );
			}
		}

		$poster = '';
		foreach ( $candidates as $candidate ) {
			$candidate = (string) $candidate;
			if ( '' === $candidate ) {
				continue;
			}
			if ( $is_private && self::is_stream_url( $candidate ) ) {
				continue;
			}
			$poster = $candidate;
			break;
		}

		if ( '' === $poster && ! $is_private && '' !== $uid ) {
			$poster = Utils::thumbnail_url( $uid );
		}

		/**
		 * Filters the poster URL printed for a player.
		 *
		 * @param string $poster     Poster URL ('' for none).
		 * @param array  $a          Normalized args.
		 * @param bool   $is_private Effective privacy.
		 */
		$poster = (string) apply_filters( 'vbfc_player_poster', $poster, $a, $is_private );

		return '' !== $poster ? esc_url_raw( $poster ) : '';
	}

	/**
	 * Build text tracks from the attachment's cached captions plus block tracks.
	 *
	 * @param string $uid           Stream UID.
	 * @param int    $id            Attachment ID.
	 * @param int    $post_id       Embedding post ID (for private-video access checks).
	 * @param array  $block_tracks  Sanitized block tracks.
	 * @param bool   $show_captions Turn a default text track on.
	 * @return array
	 */
	private static function build_tracks( string $uid, int $id, int $post_id, array $block_tracks, bool $show_captions ): array {
		$tracks = array();
		$seen   = array();

		if ( '' !== $uid && $id ) {
			$captions = get_post_meta( $id, '_vbfc_captions', true );
			if ( is_array( $captions ) ) {
				foreach ( $captions as $caption ) {
					if ( ! is_array( $caption ) || empty( $caption['language'] ) ) {
						continue;
					}
					$status = isset( $caption['status'] ) ? (string) $caption['status'] : 'ready';
					if ( '' !== $status && 'ready' !== $status ) {
						continue;
					}
					$lang = self::sanitize_lang( (string) $caption['language'] );
					if ( '' === $lang || isset( $seen[ 'captions|' . $lang ] ) ) {
						continue;
					}
					$label = ! empty( $caption['label'] ) ? sanitize_text_field( (string) $caption['label'] ) : $lang;
					if ( ! empty( $caption['generated'] ) ) {
						/* translators: %s: caption language label. */
						$label = sprintf( __( '%s (auto-generated)', 'video-block-for-cloudflare' ), $label );
					}
					$tracks[]                    = array(
						'src'     => self::with_post_id( rest_url( sprintf( 'vbfc/v1/captions/%s/%s.vtt', $uid, $lang ) ), $post_id ),
						'kind'    => 'captions',
						'srclang' => $lang,
						'label'   => $label,
						'default' => false,
					);
					$seen[ 'captions|' . $lang ] = true;
				}
			}
		}

		$preferred = -1;
		foreach ( $block_tracks as $track ) {
			if ( 'chapters' === $track['kind'] || '' === $track['src'] ) {
				continue;
			}
			$key = ( 'subtitles' === $track['kind'] ? 'captions' : $track['kind'] ) . '|' . $track['srcLang'];
			if ( isset( $seen[ $key ] ) ) {
				// Same language already served from Stream; honour the default flag.
				if ( $track['default'] ) {
					foreach ( $tracks as $index => $existing ) {
						if ( $existing['srclang'] === $track['srcLang'] ) {
							$preferred = $index;
						}
					}
				}
				continue;
			}
			$tracks[]     = array(
				'src'     => $track['src'],
				'kind'    => $track['kind'],
				'srclang' => $track['srcLang'],
				'label'   => '' !== $track['label'] ? $track['label'] : $track['srcLang'],
				'default' => false,
			);
			$seen[ $key ] = true;
			if ( $track['default'] && $preferred < 0 ) {
				$preferred = count( $tracks ) - 1;
			}
		}

		if ( $show_captions && ! empty( $tracks ) ) {
			if ( $preferred < 0 ) {
				$locale_lang = strtolower( substr( (string) get_locale(), 0, 2 ) );
				foreach ( $tracks as $index => $track ) {
					if ( strtolower( substr( $track['srclang'], 0, 2 ) ) === $locale_lang ) {
						$preferred = $index;
						break;
					}
				}
			}
			$tracks[ $preferred >= 0 ? $preferred : 0 ]['default'] = true;
		}

		return $tracks;
	}

	/**
	 * Compute the wrapper aspect-ratio value ("w / h").
	 *
	 * @param array $a Normalized args.
	 * @return string
	 */
	private static function aspect_ratio( array $a ): string {
		if ( $a['videoRatio'] > 0 ) {
			return '100 / ' . self::number( $a['videoRatio'] );
		}
		if ( $a['id'] ) {
			$width  = (int) get_post_meta( $a['id'], '_vbfc_width', true );
			$height = (int) get_post_meta( $a['id'], '_vbfc_height', true );
			if ( $width <= 0 || $height <= 0 ) {
				$meta   = wp_get_attachment_metadata( $a['id'] );
				$width  = is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : 0;
				$height = is_array( $meta ) && isset( $meta['height'] ) ? (int) $meta['height'] : 0;
			}
			if ( $width > 0 && $height > 0 ) {
				return $width . ' / ' . $height;
			}
		}
		return '16 / 9';
	}

	/**
	 * Build the figure attribute string.
	 *
	 * Inside a vbfc/video block render, block supports (align, className,
	 * spacing) are applied through get_block_wrapper_attributes(); elsewhere
	 * (shortcode, embed, playlist stage) the classes are built manually.
	 *
	 * @param array  $a          Normalized args.
	 * @param array  $classes    Extra classes.
	 * @param array  $styles     Inline style declarations.
	 * @param string $block_name Block being rendered ('' when not a block).
	 * @return string
	 */
	private static function figure_attributes( array $a, array $classes, array $styles, string $block_name ): string {
		$style = implode( ';', $styles );

		if ( 'vbfc/video' === $block_name && self::is_rendering_block( 'vbfc/video' ) && function_exists( 'get_block_wrapper_attributes' ) ) {
			$extra = array( 'class' => implode( ' ', $classes ) );
			if ( '' !== $style ) {
				$extra['style'] = $style;
			}
			if ( '' !== $a['anchor'] ) {
				$extra['id'] = $a['anchor'];
			}
			$attributes = get_block_wrapper_attributes( $extra );
			if ( '' !== $attributes ) {
				return $attributes;
			}
		}

		array_unshift( $classes, 'wp-block-vbfc-video' );
		if ( '' !== $a['align'] ) {
			$classes[] = 'align' . $a['align'];
		}
		if ( '' !== $a['className'] ) {
			$classes[] = $a['className'];
		}

		$out = 'class="' . esc_attr( implode( ' ', array_unique( $classes ) ) ) . '"';
		if ( '' !== $a['anchor'] ) {
			$out .= ' id="' . esc_attr( $a['anchor'] ) . '"';
		}
		if ( '' !== $style ) {
			$out .= ' style="' . esc_attr( $style ) . '"';
		}
		return $out;
	}

	/**
	 * Whether the given block is the one currently being rendered by core.
	 *
	 * @param string $name Block name.
	 * @return bool
	 */
	private static function is_rendering_block( string $name ): bool {
		if ( ! class_exists( '\WP_Block_Supports' ) ) {
			return false;
		}
		$current = \WP_Block_Supports::$block_to_render;
		return is_array( $current ) && isset( $current['blockName'] ) && $name === $current['blockName'];
	}

	/**
	 * Post ID from block context or the loop.
	 *
	 * @param \WP_Block|null $block Block instance.
	 * @return int
	 */
	public static function context_post_id( $block = null ): int {
		if ( $block instanceof \WP_Block && ! empty( $block->context['postId'] ) ) {
			return (int) $block->context['postId'];
		}
		$id = get_the_ID();
		return $id ? (int) $id : 0;
	}

	/**
	 * Stream UID stored on an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	private static function uid_for_attachment( int $id ): string {
		if ( class_exists( Attachment::class ) ) {
			return Attachment::get_uid( $id );
		}
		return Utils::sanitize_uid( get_post_meta( $id, '_vbfc_uid', true ) );
	}

	/**
	 * Attachment holding a Stream UID.
	 *
	 * @param string $uid Stream UID.
	 * @return int
	 */
	private static function attachment_for_uid( string $uid ): int {
		if ( class_exists( Attachment::class ) ) {
			return Attachment::find_by_uid( $uid );
		}
		return 0;
	}

	/**
	 * Add a post_id query arg (used by the REST endpoints' access checks).
	 *
	 * @param string $url     URL.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	private static function with_post_id( string $url, int $post_id ): string {
		return $post_id ? add_query_arg( 'post_id', $post_id, $url ) : $url;
	}

	/**
	 * Whether a URL points at a Cloudflare Stream delivery host.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_stream_url( string $url ): bool {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		return (bool) preg_match( '/(^|\.)(cloudflarestream\.com|videodelivery\.net)$/i', $host );
	}

	/**
	 * Sanitize posterData.
	 *
	 * @param mixed $value Raw value.
	 * @return array
	 */
	private static function sanitize_poster_data( $value ): array {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		if ( isset( $value['type'] ) && in_array( $value['type'], array( 'video-frame', 'media-library' ), true ) ) {
			$out['type'] = $value['type'];
		}
		if ( isset( $value['atTime'] ) && is_numeric( $value['atTime'] ) ) {
			$out['atTime'] = max( 0.0, (float) $value['atTime'] );
		}
		if ( isset( $value['id'] ) ) {
			$out['id'] = absint( $value['id'] );
		}
		if ( isset( $value['url'] ) && is_string( $value['url'] ) ) {
			$out['url'] = esc_url_raw( $value['url'] );
		}
		$out['previewOnHover'] = isset( $value['previewOnHover'] ) && Utils::bool_attr( $value['previewOnHover'] );
		if ( isset( $value['previewAtTime'] ) && is_numeric( $value['previewAtTime'] ) ) {
			$out['previewAtTime'] = max( 0.0, (float) $value['previewAtTime'] );
		}
		if ( isset( $value['previewLoopDuration'] ) && is_numeric( $value['previewLoopDuration'] ) ) {
			$out['previewLoopDuration'] = max( 0.0, (float) $value['previewLoopDuration'] );
		}
		return $out;
	}

	/**
	 * Sanitize block tracks.
	 *
	 * @param mixed $value Raw tracks.
	 * @return array<int, array{src:string, kind:string, srcLang:string, label:string, default:bool}>
	 */
	private static function sanitize_tracks( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $track ) {
			if ( is_object( $track ) ) {
				$track = (array) $track;
			}
			if ( ! is_array( $track ) ) {
				continue;
			}
			$kind  = isset( $track['kind'] ) && in_array( $track['kind'], self::TRACK_KINDS, true ) ? $track['kind'] : 'captions';
			$lang  = isset( $track['srcLang'] ) ? $track['srcLang'] : ( isset( $track['srclang'] ) ? $track['srclang'] : '' );
			$out[] = array(
				'src'     => isset( $track['src'] ) && is_string( $track['src'] ) ? esc_url_raw( $track['src'] ) : '',
				'kind'    => $kind,
				'srcLang' => self::sanitize_lang( (string) $lang ),
				'label'   => isset( $track['label'] ) && is_string( $track['label'] ) ? sanitize_text_field( $track['label'] ) : '',
				'default' => ! empty( $track['default'] ),
			);
		}
		return $out;
	}

	/**
	 * Sanitize a BCP-47-ish language tag.
	 *
	 * @param string $lang Raw value.
	 * @return string
	 */
	private static function sanitize_lang( string $lang ): string {
		$lang = preg_replace( '/[^A-Za-z0-9-]/', '', $lang );
		return substr( (string) $lang, 0, 35 );
	}

	/**
	 * Sanitize a CSS length (VideoPress maxWidth rules).
	 *
	 * @param mixed $value Raw value.
	 * @return string '100%' when invalid.
	 */
	private static function sanitize_css_length( $value ): string {
		if ( is_numeric( $value ) && (float) $value > 0 ) {
			return self::number( (float) $value ) . 'px';
		}
		if ( ! is_string( $value ) ) {
			return '100%';
		}
		$value = trim( $value );
		if ( preg_match( '/^\d+(\.\d+)?(px|%|em|rem|vw|vh|vmin|vmax|ch|ex|cm|mm|in|pt|pc)$/i', $value ) ) {
			return strtolower( $value );
		}
		return '100%';
	}

	/**
	 * Sanitize a CSS colour value used in a custom property.
	 *
	 * @param mixed $value Raw value.
	 * @return string '' when invalid.
	 */
	public static function sanitize_color( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		$patterns = array(
			'/^#([0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i',
			'/^rgba?\(\s*[\d.\s,%\/]+\)$/i',
			'/^hsla?\(\s*[\d.\s,%\/deg]+\)$/i',
			'/^var\(\s*--[a-z0-9_-]+\s*\)$/i',
			'/^[a-z]{3,30}$/i',
		);
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $value ) ) {
				return $value;
			}
		}
		return '';
	}

	/**
	 * Sanitize an HTML id.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function sanitize_anchor( string $value ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_:.-]/', '', $value );
	}

	/**
	 * Sanitize a space separated class list.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function sanitize_class_list( string $value ): string {
		$classes = array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', trim( $value ) ) ) );
		return implode( ' ', array_unique( $classes ) );
	}

	/**
	 * Compact number formatting for CSS.
	 *
	 * @param float $value Number.
	 * @return string
	 */
	private static function number( float $value ): string {
		return rtrim( rtrim( number_format( $value, 4, '.', '' ), '0' ), '.' );
	}

	/**
	 * Play icon SVG.
	 *
	 * @return string
	 */
	private static function play_icon(): string {
		return '<svg class="vbfc-player__play-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="32" height="32" aria-hidden="true" focusable="false"><path fill="currentColor" d="M8 5.14v13.72a1 1 0 0 0 1.52.85l10.6-6.86a1 1 0 0 0 0-1.7L9.52 4.29A1 1 0 0 0 8 5.14z"/></svg>';
	}
}
