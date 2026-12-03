<?php
/**
 * Playback access control for private Cloudflare Stream videos.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/class-access-control.php.
 *
 * A private video may be played by a visitor when:
 *
 *  - the visitor can upload files (editors, authors), or
 *  - the token request names an embedding post the visitor can see, and the
 *    video is either embedded in that post's content by a trusted author
 *    (someone who can manage media) or was rendered for that post by a
 *    trusted template context (block templates, template parts, widgets).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether the current visitor may play a (private) Stream video.
 */
final class Access_Control {

	/**
	 * How long a post's own UID scan stays cached.
	 *
	 * @var int
	 */
	const UID_CACHE_EXPIRATION = DAY_IN_SECONDS;

	/**
	 * Version of the cached per-post scan structure.
	 *
	 * @var int
	 */
	const UID_CACHE_VERSION = 2;

	/**
	 * Maximum number of synced-pattern (wp_block) refs resolved per lookup.
	 *
	 * @var int
	 */
	const MAX_PATTERN_REFS = 20;

	/**
	 * Post meta holding UIDs rendered for a post by trusted template contexts.
	 *
	 * @var string
	 */
	const RENDER_META = '_vbfc_rendered_uids';

	/**
	 * Option holding UIDs rendered by trusted template contexts without a post.
	 *
	 * @var string
	 */
	const RENDER_OPTION = 'vbfc_rendered_uids';

	/**
	 * How long a render-time grant stays valid after the last render.
	 *
	 * @var int
	 */
	const RENDER_GRANT_TTL = WEEK_IN_SECONDS;

	/**
	 * Minimum interval between refreshes of a render-time grant timestamp.
	 *
	 * @var int
	 */
	const RENDER_GRANT_REFRESH = 12 * HOUR_IN_SECONDS;

	/**
	 * Maximum render-time grants kept per post.
	 *
	 * @var int
	 */
	const MAX_RENDER_GRANTS = 100;

	/**
	 * Nesting depth of dynamic_sidebar() (classic widget areas).
	 *
	 * @var int
	 */
	private static $sidebar_depth = 0;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'save_post', array( __CLASS__, 'clear_post_cache' ), 10, 1 );
		add_action( 'deleted_post', array( __CLASS__, 'clear_post_cache' ), 10, 1 );
		add_action( 'dynamic_sidebar_before', array( __CLASS__, 'enter_sidebar' ) );
		add_action( 'dynamic_sidebar_after', array( __CLASS__, 'leave_sidebar' ) );
	}

	/**
	 * Track entering a widget area.
	 *
	 * @return void
	 */
	public static function enter_sidebar(): void {
		++self::$sidebar_depth;
	}

	/**
	 * Track leaving a widget area.
	 *
	 * @return void
	 */
	public static function leave_sidebar(): void {
		self::$sidebar_depth = max( 0, self::$sidebar_depth - 1 );
	}

	/**
	 * Transient key for a post's UID scan.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private static function cache_key( int $post_id ): string {
		return 'vbfc_uids_' . $post_id;
	}

	/**
	 * Clear a post's cached UID scan.
	 *
	 * Synced patterns and saved playlists are resolved at lookup time, so
	 * saving a pattern only needs to clear the pattern's own scan.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function clear_post_cache( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id ) {
			delete_transient( self::cache_key( $post_id ) );
		}
	}

	/**
	 * Stream UIDs embedded in a post: its own blocks, shortcodes and URLs,
	 * plus the content of referenced synced patterns and saved playlists
	 * (resolved at lookup time so edits to them take effect immediately).
	 *
	 * @param int $post_id Post id.
	 * @return string[]
	 */
	public static function get_post_uids( int $post_id ): array {
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			return array();
		}
		$visited = array( $post_id => true );
		$uids    = self::resolve_uids( $post_id, $visited );
		return array_values( array_unique( array_filter( array_map( array( Utils::class, 'sanitize_uid' ), $uids ) ) ) );
	}

	/**
	 * Resolve a post's UIDs, following pattern refs and playlist ids.
	 *
	 * @param int   $post_id Post id.
	 * @param array $visited Visited post ids (cycle / fan-out guard).
	 * @return string[]
	 */
	private static function resolve_uids( int $post_id, array &$visited ): array {
		$scan = self::get_post_scan( $post_id );
		$uids = $scan['uids'];

		if ( $scan['playlists'] && class_exists( __NAMESPACE__ . '\\Playlists' ) ) {
			foreach ( $scan['playlists'] as $playlist_id ) {
				$playlist = Playlists::get( (string) $playlist_id );
				if ( ! is_array( $playlist ) || empty( $playlist['entries'] ) || ! is_array( $playlist['entries'] ) ) {
					continue;
				}
				foreach ( $playlist['entries'] as $entry ) {
					if ( is_array( $entry ) && isset( $entry['uid'] ) && is_string( $entry['uid'] ) ) {
						$uids[] = $entry['uid'];
					}
				}
			}
		}

		foreach ( $scan['refs'] as $ref ) {
			$ref = absint( $ref );
			if ( ! $ref || isset( $visited[ $ref ] ) || count( $visited ) > self::MAX_PATTERN_REFS ) {
				continue;
			}
			$visited[ $ref ] = true;
			$pattern         = get_post( $ref );
			if (
				$pattern instanceof WP_Post
				&& 'wp_block' === $pattern->post_type
				&& 'publish' === $pattern->post_status
				&& empty( $pattern->post_password )
			) {
				$uids = array_merge( $uids, self::resolve_uids( $ref, $visited ) );
			}
		}

		return $uids;
	}

	/**
	 * The cached scan of a post's own content (not following refs).
	 *
	 * @param int $post_id Post id.
	 * @return array{uids: string[], refs: int[], playlists: string[]}
	 */
	private static function get_post_scan( int $post_id ): array {
		$empty = array(
			'v'         => self::UID_CACHE_VERSION,
			'uids'      => array(),
			'refs'      => array(),
			'playlists' => array(),
		);

		$cached = get_transient( self::cache_key( $post_id ) );
		if ( is_array( $cached ) && isset( $cached['v'] ) && self::UID_CACHE_VERSION === (int) $cached['v'] ) {
			return array_merge( $empty, $cached );
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || '' === (string) $post->post_content ) {
			set_transient( self::cache_key( $post_id ), $empty, self::UID_CACHE_EXPIRATION );
			return $empty;
		}

		$scan = $empty;
		self::collect_from_content( (string) $post->post_content, $scan );
		$scan['uids']      = array_values( array_unique( array_filter( array_map( array( Utils::class, 'sanitize_uid' ), $scan['uids'] ) ) ) );
		$scan['refs']      = array_values( array_unique( array_filter( array_map( 'absint', $scan['refs'] ) ) ) );
		$scan['playlists'] = array_values( array_unique( array_filter( $scan['playlists'] ) ) );

		set_transient( self::cache_key( $post_id ), $scan, self::UID_CACHE_EXPIRATION );
		return $scan;
	}

	/**
	 * Record UIDs a trusted template context rendered for a post (block
	 * templates, template parts, widget areas). The static content scan cannot
	 * see those embeds, and their content is written by theme administrators.
	 *
	 * Grants live in post meta (or a site option when there is no post) and
	 * expire RENDER_GRANT_TTL after the last render, so a video removed from a
	 * template stops being playable through it.
	 *
	 * @param int             $post_id Post id (0: no embedding post, e.g. a 404 template).
	 * @param string|string[] $uids    UID(s).
	 * @return void
	 */
	public static function record_rendered_uids( int $post_id, $uids ): void {
		$post_id = absint( $post_id );
		$uids    = array_values( array_unique( array_filter( array_map( array( Utils::class, 'sanitize_uid' ), array_filter( (array) $uids, 'is_string' ) ) ) ) );
		if ( ! $uids ) {
			return;
		}

		if ( $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof WP_Post || in_array( $post->post_type, array( 'attachment', 'revision' ), true ) ) {
				return;
			}
		}

		$grants  = self::rendered_grants( $post_id );
		$now     = time();
		$changed = false;
		foreach ( $uids as $uid ) {
			if ( ! isset( $grants[ $uid ] ) || ( $now - (int) $grants[ $uid ] ) > self::RENDER_GRANT_REFRESH ) {
				$grants[ $uid ] = $now;
				$changed        = true;
			}
		}
		if ( ! $changed ) {
			return;
		}

		// Drop expired grants and keep the most recent ones.
		$grants = array_filter(
			$grants,
			static function ( $time ) use ( $now ) {
				return ( $now - (int) $time ) <= self::RENDER_GRANT_TTL;
			}
		);
		arsort( $grants );
		$grants = array_slice( $grants, 0, self::MAX_RENDER_GRANTS, true );

		if ( $post_id ) {
			update_post_meta( $post_id, self::RENDER_META, $grants );
		} else {
			update_option( self::RENDER_OPTION, $grants, false );
		}
	}

	/**
	 * Back-compat alias of record_rendered_uids().
	 *
	 * @param int             $post_id Post id.
	 * @param string|string[] $uids    UID(s).
	 * @return void
	 */
	public static function ensure_post_uids_cached( int $post_id, $uids ): void {
		self::record_rendered_uids( $post_id, $uids );
	}

	/**
	 * Stored render-time grants (uid => last render time).
	 *
	 * @param int $post_id Post id (0 for the site-wide list).
	 * @return array<string,int>
	 */
	private static function rendered_grants( int $post_id ): array {
		$grants = $post_id ? get_post_meta( $post_id, self::RENDER_META, true ) : get_option( self::RENDER_OPTION, array() );
		if ( ! is_array( $grants ) ) {
			return array();
		}
		$out = array();
		foreach ( $grants as $uid => $time ) {
			$uid = Utils::sanitize_uid( (string) $uid );
			if ( '' !== $uid ) {
				$out[ $uid ] = (int) $time;
			}
		}
		return $out;
	}

	/**
	 * Whether a trusted template context rendered the uid for a post recently.
	 *
	 * @param string $uid     UID.
	 * @param int    $post_id Post id (0 for the site-wide list).
	 * @return bool
	 */
	private static function was_rendered( string $uid, int $post_id ): bool {
		$grants = self::rendered_grants( $post_id );
		return isset( $grants[ $uid ] ) && ( time() - $grants[ $uid ] ) <= self::RENDER_GRANT_TTL;
	}

	/**
	 * Whether the player being rendered right now comes from a trusted
	 * template context (theme templates, template parts, widget areas) rather
	 * than from user-authored content (post content, excerpts, comments).
	 *
	 * @return bool
	 */
	public static function is_trusted_render_context(): bool {
		$trusted = false;

		if ( ! is_admin() && ! Player_Renderer::is_editor_context() ) {
			$untrusted = false;
			foreach ( array( 'the_content', 'get_the_excerpt', 'the_excerpt', 'comment_text', 'get_comment_text', 'the_content_feed', 'the_excerpt_rss' ) as $filter ) {
				if ( doing_filter( $filter ) ) {
					$untrusted = true;
					break;
				}
			}
			if ( ! $untrusted ) {
				$trusted = self::$sidebar_depth > 0 || ! empty( $GLOBALS['_wp_current_template_content'] );
			}
		}

		/**
		 * Filters whether a player rendered now may grant playback of private
		 * videos for its embedding post (render-time grant).
		 *
		 * @param bool $trusted Whether the render context is trusted.
		 */
		return (bool) apply_filters( 'vbfc_trusted_render_context', $trusted );
	}

	/**
	 * Post id a block is being rendered on (falls back to the current template post).
	 *
	 * @param \WP_Block|null $block Block.
	 * @return int
	 */
	public static function get_embedding_post_id( $block = null ): int {
		$post_id = $block instanceof \WP_Block && isset( $block->context['postId'] )
			? $block->context['postId']
			: get_the_ID();

		if ( $post_id ) {
			return absint( $post_id );
		}

		global $_wp_current_template_id;
		if ( empty( $_wp_current_template_id ) || ! is_string( $_wp_current_template_id ) || ! function_exists( 'get_block_template' ) ) {
			return 0;
		}
		$template = get_block_template( $_wp_current_template_id, 'wp_template' );
		return $template && ! empty( $template->wp_id ) ? absint( $template->wp_id ) : 0;
	}

	/**
	 * Collect UIDs, pattern refs and playlist ids from a chunk of content.
	 *
	 * @param string $content Content.
	 * @param array  $scan    Accumulator (uids, refs, playlists).
	 * @return void
	 */
	private static function collect_from_content( string $content, array &$scan ): void {
		self::collect_from_blocks( parse_blocks( $content ), $scan );

		// Stream URLs (embeds, core/video sources, links).
		if ( preg_match_all( '#https?://[^\s"\'<>)\]]+#i', $content, $matches ) ) {
			foreach ( $matches[0] as $url ) {
				if ( false === stripos( $url, 'cloudflarestream.com' ) && false === stripos( $url, 'videodelivery.net' ) ) {
					continue;
				}
				$uid = Utils::parse_uid_from_url( html_entity_decode( $url ) );
				if ( '' !== $uid ) {
					$scan['uids'][] = $uid;
				}
			}
		}

		if ( false === strpos( $content, '[' ) ) {
			return;
		}

		// [vbfc] and [cloudflare_stream] shortcodes.
		$pattern = get_shortcode_regex( array( 'vbfc', 'cloudflare_stream' ) );
		if ( preg_match_all( '/' . $pattern . '/', $content, $sc, PREG_SET_ORDER ) ) {
			foreach ( $sc as $match ) {
				$atts = shortcode_parse_atts( $match[3] );
				if ( ! is_array( $atts ) ) {
					continue;
				}
				foreach ( array( 0, 'uid', 'id' ) as $key ) {
					if ( ! isset( $atts[ $key ] ) || ! is_string( $atts[ $key ] ) ) {
						continue;
					}
					$uid = self::uid_from_reference( trim( $atts[ $key ] ) );
					if ( '' !== $uid ) {
						$scan['uids'][] = $uid;
						break;
					}
				}
			}
		}

		// Core [video] shortcodes swapped to the Stream player (Embeds).
		$pattern = get_shortcode_regex( array( 'video' ) );
		if ( preg_match_all( '/' . $pattern . '/', $content, $sc, PREG_SET_ORDER ) ) {
			foreach ( $sc as $match ) {
				$atts = shortcode_parse_atts( $match[3] );
				if ( ! is_array( $atts ) ) {
					continue;
				}
				$uid = self::uid_from_video_shortcode( $atts );
				if ( '' !== $uid ) {
					$scan['uids'][] = $uid;
				}
			}
		}
	}

	/**
	 * UID of the attachment a core [video] shortcode points at.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	private static function uid_from_video_shortcode( array $atts ): string {
		$keys = array( 'src', 'mp4', 'm4v', 'webm', 'ogv', 'mov', 'flv', 'm3u8' );
		if ( function_exists( 'wp_get_video_extensions' ) ) {
			$keys = array_unique( array_merge( $keys, wp_get_video_extensions() ) );
		}
		foreach ( $keys as $key ) {
			if ( empty( $atts[ $key ] ) || ! is_string( $atts[ $key ] ) ) {
				continue;
			}
			$url = html_entity_decode( $atts[ $key ], ENT_QUOTES );
			$uid = Utils::parse_uid_from_url( $url );
			if ( '' !== $uid ) {
				return $uid;
			}
			$attachment_id = attachment_url_to_postid( $url );
			if ( $attachment_id ) {
				$uid = Attachment::get_uid( (int) $attachment_id );
				if ( '' !== $uid ) {
					return $uid;
				}
			}
		}
		if ( ! empty( $atts['id'] ) && is_string( $atts['id'] ) && ctype_digit( $atts['id'] ) ) {
			return Attachment::get_uid( (int) $atts['id'] );
		}
		return '';
	}

	/**
	 * Resolve a uid, Stream URL or attachment id to a UID.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function uid_from_reference( $value ): string {
		if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return Attachment::get_uid( (int) $value );
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}
		$uid = Utils::sanitize_uid( $value );
		return '' !== $uid ? $uid : Utils::parse_uid_from_url( $value );
	}

	/**
	 * Recursively collect UIDs, pattern refs and playlist ids from parsed blocks.
	 *
	 * @param array $blocks Parsed blocks.
	 * @param array $scan   Accumulator (uids, refs, playlists).
	 * @return void
	 */
	private static function collect_from_blocks( array $blocks, array &$scan ): void {
		foreach ( $blocks as $block ) {
			$name  = $block['blockName'] ?? null;
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

			if ( 'vbfc/video' === $name ) {
				$uid = isset( $attrs['uid'] ) && is_string( $attrs['uid'] ) ? Utils::sanitize_uid( $attrs['uid'] ) : '';
				if ( '' === $uid && ! empty( $attrs['id'] ) ) {
					$uid = Attachment::get_uid( (int) $attrs['id'] );
				}
				if ( '' !== $uid ) {
					$scan['uids'][] = $uid;
				}
			}

			if ( 'vbfc/playlist' === $name ) {
				if ( isset( $attrs['entries'] ) && is_array( $attrs['entries'] ) ) {
					foreach ( $attrs['entries'] as $entry ) {
						if ( is_array( $entry ) && isset( $entry['uid'] ) && is_string( $entry['uid'] ) ) {
							$scan['uids'][] = $entry['uid'];
						}
					}
				}
				// Saved playlists are resolved at lookup time (edits apply immediately).
				if ( ! empty( $attrs['playlistId'] ) && is_string( $attrs['playlistId'] ) ) {
					$scan['playlists'][] = $attrs['playlistId'];
				}
			}

			if ( 'core/video' === $name && ! empty( $attrs['id'] ) ) {
				$uid = Attachment::get_uid( (int) $attrs['id'] );
				if ( '' !== $uid ) {
					$scan['uids'][] = $uid;
				}
			}

			// Media & Text with a video swapped to the Stream player (Embeds).
			if ( 'core/media-text' === $name && ! empty( $attrs['mediaId'] ) && ( ! isset( $attrs['mediaType'] ) || 'video' === $attrs['mediaType'] ) ) {
				$uid = Attachment::get_uid( (int) $attrs['mediaId'] );
				if ( '' !== $uid ) {
					$scan['uids'][] = $uid;
				}
			}

			if ( 'core/embed' === $name && ! empty( $attrs['url'] ) && is_string( $attrs['url'] ) ) {
				$uid = Utils::parse_uid_from_url( $attrs['url'] );
				if ( '' !== $uid ) {
					$scan['uids'][] = $uid;
				}
			}

			// Synced patterns: parse_blocks() leaves the ref unexpanded; resolved at lookup time.
			if ( 'core/block' === $name && ! empty( $attrs['ref'] ) ) {
				$scan['refs'][] = absint( $attrs['ref'] );
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				self::collect_from_blocks( $block['innerBlocks'], $scan );
			}
		}
	}

	/**
	 * Whether a published template or template part of the active theme.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	private static function is_active_theme_template( WP_Post $post ): bool {
		if ( ! in_array( $post->post_type, array( 'wp_template', 'wp_template_part' ), true ) || 'publish' !== $post->post_status ) {
			return false;
		}
		$themes = get_the_terms( $post, 'wp_theme' );
		return is_array( $themes ) && in_array( get_stylesheet(), wp_list_pluck( $themes, 'name' ), true );
	}

	/**
	 * Whether a post's content was written or approved by someone who may
	 * view private videos themselves (the author or the last editor can
	 * manage media). Content from contributors, subscribers or front-end
	 * submissions cannot authorise playback of private videos on its own.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	private static function is_trusted_content( WP_Post $post ): bool {
		$trusted = false;
		$users   = array( (int) $post->post_author, (int) get_post_meta( $post->ID, '_edit_last', true ) );
		foreach ( array_unique( array_filter( $users ) ) as $user_id ) {
			if ( user_can( $user_id, 'upload_files' ) ) {
				$trusted = true;
				break;
			}
		}

		/**
		 * Filters whether the content of a post may authorise playback of the
		 * private videos it embeds.
		 *
		 * Default: true when the post author or its last editor has the
		 * `upload_files` capability.
		 *
		 * @param bool    $trusted Whether the content is trusted.
		 * @param WP_Post $post    Embedding post.
		 */
		return (bool) apply_filters( 'vbfc_trust_post_content', $trusted, $post );
	}

	/**
	 * Whether the current visitor may play a video.
	 *
	 * Developers can grant or deny access for custom setups (membership
	 * plugins, front-end submissions, custom roles) with the
	 * `vbfc_can_view_video` filter; to trust content written by other roles
	 * use `vbfc_trust_post_content`.
	 *
	 * @param string $uid     Stream UID.
	 * @param int    $post_id Embedding post id (0 if unknown).
	 * @return bool
	 */
	public static function can_view_uid( string $uid, int $post_id = 0 ): bool {
		$uid     = Utils::sanitize_uid( $uid );
		$post_id = absint( $post_id );
		$can     = false;

		if ( '' !== $uid ) {
			if ( ! self::is_uid_private( $uid ) ) {
				$can = true;
			} elseif ( current_user_can( 'upload_files' ) ) {
				$can = true;
			} elseif ( $post_id ) {
				$can = self::post_grants_access( $uid, $post_id );
			} else {
				// Rendered by a trusted template with no embedding post (e.g. a 404 page footer).
				$can = self::was_rendered( $uid, 0 );
			}
		}

		/**
		 * Filters whether the current visitor can view a Stream video.
		 *
		 * @param bool   $can     Whether access is granted.
		 * @param string $uid     Stream UID.
		 * @param int    $post_id Embedding post id.
		 */
		return (bool) apply_filters( 'vbfc_can_view_video', $can, $uid, $post_id );
	}

	/**
	 * Whether trusted content the current visitor can see embeds the uid:
	 * the embedding post (its blocks, saved playlists, synced patterns, or a
	 * trusted template render for it) or, without a post, a trusted template
	 * render with no embedding post.
	 *
	 * Unlike can_view_uid() this ignores the visitor's capabilities and the
	 * video's privacy: it proves the site itself publishes the uid. Used to
	 * allow playback of videos that are not in the media library (e.g. remote
	 * playlist entries from a shared Stream account).
	 *
	 * @param string $uid     Stream UID.
	 * @param int    $post_id Embedding post id (0 if unknown).
	 * @return bool
	 */
	public static function is_embedded_for_post( string $uid, int $post_id = 0 ): bool {
		$uid     = Utils::sanitize_uid( $uid );
		$post_id = absint( $post_id );
		if ( '' === $uid ) {
			return false;
		}
		return $post_id ? self::post_grants_access( $uid, $post_id ) : self::was_rendered( $uid, 0 );
	}

	/**
	 * Whether the embedding post authorises playback of the uid.
	 *
	 * @param string $uid     UID.
	 * @param int    $post_id Post id.
	 * @return bool
	 */
	private static function post_grants_access( string $uid, int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return false;
		}

		// Only real, viewable content can authorise playback: not attachments
		// (ids are enumerable), not revisions/autosaves (they carry no status or
		// password of their own and may hold content that was never published),
		// and not internal post types.
		if ( in_array( $post->post_type, array( 'attachment', 'revision' ), true ) ) {
			return false;
		}
		$is_template = in_array( $post->post_type, array( 'wp_template', 'wp_template_part' ), true );
		if ( ! $is_template && ! is_post_type_viewable( $post->post_type ) ) {
			return false;
		}

		$embedded = self::was_rendered( $uid, $post_id );
		if ( ! $embedded && in_array( $uid, self::get_post_uids( $post_id ), true ) ) {
			// Templates are written by theme administrators.
			$embedded = $is_template || self::is_trusted_content( $post );
		}
		if ( ! $embedded ) {
			return false;
		}

		// Every visitor sees the active theme's templates.
		if ( $is_template ) {
			return self::is_active_theme_template( $post );
		}

		if ( post_password_required( $post ) ) {
			return false;
		}

		if ( is_post_publicly_viewable( $post ) ) {
			return true;
		}

		if ( ! is_user_logged_in() ) {
			return false;
		}

		// Private posts: users allowed to read them (read_private_posts).
		$status = get_post_status_object( (string) get_post_status( $post ) );
		if ( $status && ! empty( $status->private ) ) {
			return current_user_can( 'read_post', $post_id );
		}

		// Drafts, pending and scheduled posts: only users who can edit them (previews).
		return current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Whether a UID is (effectively) private.
	 *
	 * @param string $uid UID.
	 * @return bool
	 */
	public static function is_uid_private( string $uid ): bool {
		$id = Attachment::find_by_uid( $uid );
		if ( ! $id ) {
			return Privacy::is_private( Privacy::SITE_DEFAULT );
		}
		return Attachment::needs_token( $id );
	}
}
