<?php
/**
 * Playback access control for private Cloudflare Stream videos.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/class-access-control.php.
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
	 * How long the per-post UID list stays cached.
	 *
	 * @var int
	 */
	const UID_CACHE_EXPIRATION = DAY_IN_SECONDS;

	/**
	 * Maximum number of synced-pattern (wp_block) refs resolved per scan.
	 *
	 * @var int
	 */
	const MAX_PATTERN_REFS = 20;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'save_post', array( __CLASS__, 'clear_post_cache' ), 10, 1 );
		add_action( 'deleted_post', array( __CLASS__, 'clear_post_cache' ), 10, 1 );
		add_action( 'save_post_wp_block', array( __CLASS__, 'clear_pattern_users_cache' ), 10, 1 );
	}

	/**
	 * Transient key for a post's UID list.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private static function cache_key( int $post_id ): string {
		return 'vbfc_uids_' . $post_id;
	}

	/**
	 * Clear a post's cached UID list.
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
	 * When a synced pattern changes, clear the caches of posts that reference it.
	 *
	 * @param int $pattern_id wp_block post id.
	 * @return void
	 */
	public static function clear_pattern_users_cache( $pattern_id ) {
		global $wpdb;
		$pattern_id = absint( $pattern_id );
		if ( ! $pattern_id ) {
			return;
		}
		$like = '%' . $wpdb->esc_like( '"ref":' . $pattern_id ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s LIMIT 500", $like ) );
		foreach ( (array) $ids as $id ) {
			self::clear_post_cache( (int) $id );
		}
	}

	/**
	 * Stream UIDs embedded in a post (blocks, shortcodes, URLs; synced patterns resolved).
	 *
	 * @param int $post_id Post id.
	 * @return string[]
	 */
	public static function get_post_uids( int $post_id ): array {
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			return array();
		}

		$cached = get_transient( self::cache_key( $post_id ) );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || '' === (string) $post->post_content ) {
			set_transient( self::cache_key( $post_id ), array(), self::UID_CACHE_EXPIRATION );
			return array();
		}

		$visited = array();
		$uids    = self::collect_uids_from_content( (string) $post->post_content, $visited );
		$uids    = array_values( array_unique( array_filter( array_map( array( Utils::class, 'sanitize_uid' ), $uids ) ) ) );

		set_transient( self::cache_key( $post_id ), $uids, self::UID_CACHE_EXPIRATION );
		return $uids;
	}

	/**
	 * Record UIDs rendered for a post (render proves the embed even when the
	 * static content scan cannot see it, e.g. templates or nested patterns).
	 *
	 * @param int             $post_id Post id.
	 * @param string|string[] $uids    UID(s).
	 * @return void
	 */
	public static function ensure_post_uids_cached( int $post_id, $uids ): void {
		$post_id = absint( $post_id );
		$uids    = array_filter( array_map( array( Utils::class, 'sanitize_uid' ), array_filter( (array) $uids, 'is_string' ) ) );
		if ( ! $post_id || ! $uids ) {
			return;
		}
		$cached  = self::get_post_uids( $post_id );
		$missing = array_diff( $uids, $cached );
		if ( $missing ) {
			set_transient( self::cache_key( $post_id ), array_values( array_merge( $cached, $missing ) ), self::UID_CACHE_EXPIRATION );
		}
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
	 * Collect UIDs from a chunk of content.
	 *
	 * @param string $content Content.
	 * @param array  $visited Visited wp_block refs.
	 * @return string[]
	 */
	private static function collect_uids_from_content( string $content, array &$visited ): array {
		$uids = self::collect_uids_from_blocks( parse_blocks( $content ), $visited );

		// Stream URLs (embeds, core/video sources, links).
		if ( preg_match_all( '#https?://[^\s"\'<>)\]]+#i', $content, $matches ) ) {
			foreach ( $matches[0] as $url ) {
				if ( false === stripos( $url, 'cloudflarestream.com' ) && false === stripos( $url, 'videodelivery.net' ) ) {
					continue;
				}
				$uid = Utils::parse_uid_from_url( html_entity_decode( $url ) );
				if ( '' !== $uid ) {
					$uids[] = $uid;
				}
			}
		}

		// [vbfc] and [cloudflare_stream] shortcodes.
		if ( false !== strpos( $content, '[' ) ) {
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
						$value = trim( $atts[ $key ] );
						$uid   = self::uid_from_reference( $value );
						if ( '' !== $uid ) {
							$uids[] = $uid;
							break;
						}
					}
				}
			}
		}

		return $uids;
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
	 * Recursively collect UIDs from parsed blocks.
	 *
	 * @param array $blocks  Parsed blocks.
	 * @param array $visited Visited wp_block refs.
	 * @return string[]
	 */
	private static function collect_uids_from_blocks( array $blocks, array &$visited ): array {
		$uids = array();

		foreach ( $blocks as $block ) {
			$name  = $block['blockName'] ?? null;
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

			if ( 'vbfc/video' === $name ) {
				$uid = isset( $attrs['uid'] ) && is_string( $attrs['uid'] ) ? Utils::sanitize_uid( $attrs['uid'] ) : '';
				if ( '' === $uid && ! empty( $attrs['id'] ) ) {
					$uid = Attachment::get_uid( (int) $attrs['id'] );
				}
				if ( '' !== $uid ) {
					$uids[] = $uid;
				}
			}

			if ( 'vbfc/playlist' === $name ) {
				if ( isset( $attrs['entries'] ) && is_array( $attrs['entries'] ) ) {
					foreach ( $attrs['entries'] as $entry ) {
						if ( is_array( $entry ) && isset( $entry['uid'] ) && is_string( $entry['uid'] ) ) {
							$uids[] = $entry['uid'];
						}
					}
				}
				if ( ! empty( $attrs['playlistId'] ) && is_string( $attrs['playlistId'] ) && class_exists( __NAMESPACE__ . '\\Playlists' ) ) {
					$playlist = Playlists::get( $attrs['playlistId'] );
					if ( is_array( $playlist ) && ! empty( $playlist['entries'] ) && is_array( $playlist['entries'] ) ) {
						foreach ( $playlist['entries'] as $entry ) {
							if ( is_array( $entry ) && isset( $entry['uid'] ) && is_string( $entry['uid'] ) ) {
								$uids[] = $entry['uid'];
							}
						}
					}
				}
			}

			if ( 'core/video' === $name && ! empty( $attrs['id'] ) ) {
				$uid = Attachment::get_uid( (int) $attrs['id'] );
				if ( '' !== $uid ) {
					$uids[] = $uid;
				}
			}

			if ( 'core/embed' === $name && ! empty( $attrs['url'] ) && is_string( $attrs['url'] ) ) {
				$uid = Utils::parse_uid_from_url( $attrs['url'] );
				if ( '' !== $uid ) {
					$uids[] = $uid;
				}
			}

			// Synced patterns: parse_blocks() leaves the ref unexpanded.
			if ( 'core/block' === $name && ! empty( $attrs['ref'] ) ) {
				$ref = absint( $attrs['ref'] );
				if ( $ref && ! isset( $visited[ $ref ] ) && count( $visited ) < self::MAX_PATTERN_REFS ) {
					$visited[ $ref ] = true;
					$pattern         = get_post( $ref );
					if (
						$pattern instanceof WP_Post
						&& 'wp_block' === $pattern->post_type
						&& 'publish' === $pattern->post_status
						&& empty( $pattern->post_password )
						&& '' !== (string) $pattern->post_content
					) {
						$uids = array_merge( $uids, self::collect_uids_from_content( (string) $pattern->post_content, $visited ) );
					}
				}
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$uids = array_merge( $uids, self::collect_uids_from_blocks( $block['innerBlocks'], $visited ) );
			}
		}

		return $uids;
	}

	/**
	 * Whether a published wp_template of the active theme.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	private static function is_active_theme_template( WP_Post $post ): bool {
		if ( 'wp_template' !== $post->post_type || 'publish' !== $post->post_status ) {
			return false;
		}
		$themes = get_the_terms( $post, 'wp_theme' );
		return is_array( $themes ) && in_array( get_stylesheet(), wp_list_pluck( $themes, 'name' ), true );
	}

	/**
	 * Whether the current visitor may play a video.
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

		// The attachment itself is not proof of embedding (ids are enumerable).
		if ( 'attachment' === $post->post_type ) {
			return false;
		}

		if ( ! in_array( $uid, self::get_post_uids( $post_id ), true ) ) {
			return false;
		}

		// Every visitor sees the active theme's templates.
		if ( self::is_active_theme_template( $post ) ) {
			return true;
		}

		if ( post_password_required( $post ) ) {
			return false;
		}

		if ( current_user_can( 'read_post', $post_id ) && 'publish' === $post->post_status ) {
			return true;
		}

		if ( is_post_publicly_viewable( $post ) ) {
			return true;
		}

		// Drafts/private posts: only users who can read them (e.g. authors previewing).
		return is_user_logged_in() && current_user_can( 'read_post', $post_id );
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
