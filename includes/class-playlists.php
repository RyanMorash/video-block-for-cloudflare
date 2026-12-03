<?php
/**
 * Playlists: storage (option index) and the vbfc/playlist and
 * vbfc/latest-videos render callbacks.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/class-initializer.php
 * (render_videopress_playlist_block) and class-playlist-index.php.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Playlist storage and rendering.
 */
final class Playlists {

	/**
	 * Option holding the playlist index (autoload no).
	 */
	const OPTION = 'vbfc_playlist_index';

	/**
	 * Maximum number of entries per playlist.
	 */
	const MAX_ENTRIES = 200;

	/**
	 * Remote video metadata cache lifetime.
	 */
	const REMOTE_CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public function register(): void {
		// Keep entry metadata fresh when a video attachment changes.
		add_action( 'updated_post_meta', array( $this, 'flush_entry_cache' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'flush_entry_cache' ), 10, 4 );
	}

	/**
	 * Drop the cached remote metadata when an attachment's uid changes.
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 * @return void
	 */
	public function flush_entry_cache( $meta_id, $object_id, $meta_key, $meta_value ): void {
		if ( '_vbfc_uid' === $meta_key && is_string( $meta_value ) && Utils::is_valid_uid( $meta_value ) ) {
			delete_transient( 'vbfc_video_' . $meta_value );
		}
	}

	/**
	 * Raw index.
	 *
	 * @return array{playlists: array}
	 */
	private static function index(): array {
		$index = get_option( self::OPTION, array() );
		if ( ! is_array( $index ) ) {
			$index = array();
		}
		if ( ! isset( $index['playlists'] ) || ! is_array( $index['playlists'] ) ) {
			$index['playlists'] = array();
		}
		return $index;
	}

	/**
	 * Persist the index.
	 *
	 * @param array $index Index.
	 * @return void
	 */
	private static function store( array $index ): void {
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $index, '', false );
		} else {
			update_option( self::OPTION, $index, false );
		}
	}

	/**
	 * All playlists, most recently updated first.
	 *
	 * @return array<int, array>
	 */
	public static function all(): array {
		$playlists = array_values(
			array_filter(
				self::index()['playlists'],
				'is_array'
			)
		);
		usort(
			$playlists,
			static function ( $a, $b ) {
				return (int) ( $b['updated'] ?? 0 ) <=> (int) ( $a['updated'] ?? 0 );
			}
		);
		return $playlists;
	}

	/**
	 * One playlist.
	 *
	 * @param string $id Playlist ID.
	 * @return array|null
	 */
	public static function get( string $id ): ?array {
		$id = self::sanitize_id( $id );
		if ( '' === $id ) {
			return null;
		}
		$playlists = self::index()['playlists'];
		return isset( $playlists[ $id ] ) && is_array( $playlists[ $id ] ) ? $playlists[ $id ] : null;
	}

	/**
	 * Create or update a playlist.
	 *
	 * @param array $playlist Playlist data (id optional).
	 * @return array Saved playlist.
	 */
	public static function save( array $playlist ): array {
		$index = self::index();
		$id    = isset( $playlist['id'] ) ? self::sanitize_id( (string) $playlist['id'] ) : '';
		if ( '' === $id ) {
			do {
				$id = self::generate_id();
			} while ( isset( $index['playlists'][ $id ] ) );
		}

		$existing = isset( $index['playlists'][ $id ] ) && is_array( $index['playlists'][ $id ] ) ? $index['playlists'][ $id ] : array();

		$saved = array(
			'id'          => $id,
			'title'       => array_key_exists( 'title', $playlist ) ? sanitize_text_field( (string) $playlist['title'] ) : (string) ( $existing['title'] ?? '' ),
			'description' => array_key_exists( 'description', $playlist ) ? sanitize_textarea_field( (string) $playlist['description'] ) : (string) ( $existing['description'] ?? '' ),
			'entries'     => array_key_exists( 'entries', $playlist ) ? self::sanitize_entries( $playlist['entries'] ) : ( $existing['entries'] ?? array() ),
			'updated'     => time(),
		);

		/**
		 * Filters a playlist before it is saved.
		 *
		 * @param array $saved    Sanitized playlist.
		 * @param array $playlist Raw input.
		 */
		$saved = (array) apply_filters( 'vbfc_playlist_before_save', $saved, $playlist );

		$index['playlists'][ $id ] = $saved;
		self::store( $index );

		do_action( 'vbfc_playlist_saved', $saved );

		return $saved;
	}

	/**
	 * Delete a playlist.
	 *
	 * @param string $id Playlist ID.
	 * @return bool False when it did not exist.
	 */
	public static function delete( string $id ): bool {
		$id    = self::sanitize_id( $id );
		$index = self::index();
		if ( '' === $id || ! isset( $index['playlists'][ $id ] ) ) {
			return false;
		}
		unset( $index['playlists'][ $id ] );
		self::store( $index );
		do_action( 'vbfc_playlist_deleted', $id );
		return true;
	}

	/**
	 * Sanitize a playlist ID ([a-z0-9]).
	 *
	 * @param string $id Raw ID.
	 * @return string
	 */
	public static function sanitize_id( string $id ): string {
		return substr( (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $id ) ), 0, 40 );
	}

	/**
	 * Generate a new playlist ID.
	 *
	 * @return string
	 */
	private static function generate_id(): string {
		return strtolower( uniqid() . base_convert( (string) wp_rand( 0, 1295 ), 10, 36 ) );
	}

	/**
	 * Sanitize playlist entries: [{uid, title?}], accepts bare uid strings.
	 *
	 * @param mixed $entries Raw entries.
	 * @return array<int, array{uid:string, title?:string}>
	 */
	public static function sanitize_entries( $entries ): array {
		if ( ! is_array( $entries ) ) {
			return array();
		}
		$out = array();
		foreach ( $entries as $entry ) {
			if ( is_object( $entry ) ) {
				$entry = (array) $entry;
			}
			if ( is_string( $entry ) ) {
				$entry = array( 'uid' => $entry );
			}
			if ( ! is_array( $entry ) || empty( $entry['uid'] ) || ! is_string( $entry['uid'] ) ) {
				continue;
			}
			$uid = Utils::sanitize_uid( strtolower( trim( $entry['uid'] ) ) );
			if ( '' === $uid ) {
				continue;
			}
			$clean = array( 'uid' => $uid );
			if ( isset( $entry['title'] ) && is_string( $entry['title'] ) && '' !== trim( $entry['title'] ) ) {
				$clean['title'] = sanitize_text_field( $entry['title'] );
			}
			$out[] = $clean;
			if ( count( $out ) >= self::MAX_ENTRIES ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Display data for a playlist entry.
	 *
	 * @param string $uid Stream UID.
	 * @return array{uid:string, attachment_id:int, title:string, duration:float, poster:string, is_private:bool}
	 */
	public static function entry_data( string $uid ): array {
		$uid  = Utils::sanitize_uid( $uid );
		$data = array(
			'uid'           => $uid,
			'attachment_id' => 0,
			'title'         => '',
			'duration'      => 0.0,
			'poster'        => '',
			'is_private'    => false,
		);
		if ( '' === $uid ) {
			return $data;
		}

		$id = class_exists( Attachment::class ) ? Attachment::find_by_uid( $uid ) : 0;
		if ( $id ) {
			$is_private = Player_Renderer::is_private_video( $uid, $id, Privacy::SITE_DEFAULT );
			$poster     = '';
			$poster_id  = absint( get_post_meta( $id, '_vbfc_poster_id', true ) );
			if ( $poster_id ) {
				$poster = (string) wp_get_attachment_image_url( $poster_id, 'medium_large' );
			}
			if ( '' === $poster && ! $is_private ) {
				$poster = Utils::thumbnail_url( $uid, array( 'height' => 360 ) );
			}
			$data['attachment_id'] = $id;
			$data['title']         = wp_strip_all_tags( (string) get_post_field( 'post_title', $id, 'raw' ) );
			$data['duration']      = max( 0.0, (float) get_post_meta( $id, '_vbfc_duration', true ) );
			$data['poster']        = $poster;
			$data['is_private']    = $is_private;
			return $data;
		}

		$remote = self::remote_video( $uid );
		if ( ! empty( $remote ) ) {
			$is_private         = ! empty( $remote['requireSignedURLs'] );
			$data['title']      = isset( $remote['meta']['name'] ) ? sanitize_text_field( (string) $remote['meta']['name'] ) : '';
			$data['duration']   = isset( $remote['duration'] ) ? max( 0.0, (float) $remote['duration'] ) : 0.0;
			$data['is_private'] = $is_private;
			$data['poster']     = $is_private ? '' : Utils::thumbnail_url( $uid, array( 'height' => 360 ) );
		} else {
			$is_private         = Player_Renderer::is_private_video( $uid, 0, Privacy::SITE_DEFAULT );
			$data['is_private'] = $is_private;
			$data['poster']     = $is_private ? '' : Utils::thumbnail_url( $uid, array( 'height' => 360 ) );
		}

		return $data;
	}

	/**
	 * Cached remote video details for a UID not imported as an attachment.
	 *
	 * @param string $uid Stream UID.
	 * @return array Video object or [] when unavailable.
	 */
	private static function remote_video( string $uid ): array {
		$key    = 'vbfc_video_' . $uid;
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( ! Status::has_credentials() ) {
			return array();
		}

		$video = array();
		$ttl   = self::REMOTE_CACHE_TTL;
		try {
			$result = Plugin::instance()->client()->get_video( $uid );
			if ( is_array( $result ) ) {
				$video = array(
					'uid'               => $uid,
					'meta'              => array( 'name' => isset( $result['meta']['name'] ) ? (string) $result['meta']['name'] : '' ),
					'duration'          => isset( $result['duration'] ) ? (float) $result['duration'] : 0,
					'requireSignedURLs' => ! empty( $result['requireSignedURLs'] ),
					'readyToStream'     => ! empty( $result['readyToStream'] ),
				);
			}
		} catch ( \Exception $e ) {
			// Negative-cache failures briefly so page views never hammer the API.
			$ttl = 10 * MINUTE_IN_SECONDS;
		}

		set_transient( $key, $video, $ttl );
		return $video;
	}

	/**
	 * Render callback for vbfc/playlist.
	 *
	 * @param array          $attrs   Block attributes.
	 * @param string         $content Inner HTML (unused).
	 * @param \WP_Block|null $block   Block instance.
	 * @return string
	 */
	public static function render_block( array $attrs, string $content = '', $block = null ): string {
		$source  = isset( $attrs['source'] ) && 'index' === $attrs['source'] ? 'index' : 'own';
		$title   = isset( $attrs['title'] ) && is_string( $attrs['title'] ) ? $attrs['title'] : '';
		$entries = array();

		if ( 'index' === $source ) {
			$playlist = self::get( isset( $attrs['playlistId'] ) ? (string) $attrs['playlistId'] : '' );
			if ( $playlist ) {
				$entries = $playlist['entries'] ?? array();
				if ( '' === $title ) {
					$title = (string) ( $playlist['title'] ?? '' );
				}
			}
		} else {
			$entries = isset( $attrs['entries'] ) ? $attrs['entries'] : array();
		}

		return self::render_playlist(
			self::sanitize_entries( $entries ),
			array_merge( $attrs, array( 'title' => $title ) ),
			'vbfc/playlist',
			$block
		);
	}

	/**
	 * Render callback for vbfc/latest-videos.
	 *
	 * @param array          $attrs   Block attributes.
	 * @param string         $content Inner HTML (unused).
	 * @param \WP_Block|null $block   Block instance.
	 * @return string
	 */
	public static function render_latest_block( array $attrs, string $content = '', $block = null ): string {
		$count   = isset( $attrs['count'] ) ? (int) $attrs['count'] : 5;
		$count   = max( 1, min( 20, $count ) );
		$post_id = Player_Renderer::context_post_id( $block );

		$query = new \WP_Query(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'posts_per_page'         => $count * 3,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'suppress_filters'       => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded, indexed meta_key lookups.
				'meta_query'             => array(
					'relation' => 'AND',
					array(
						'key'     => '_vbfc_uid',
						'compare' => 'EXISTS',
					),
					array(
						'key'   => '_vbfc_status',
						'value' => 'ready',
					),
				),
			)
		);

		$entries = array();
		foreach ( $query->posts as $id ) {
			$id  = (int) $id;
			$uid = class_exists( Attachment::class ) ? Attachment::get_uid( $id ) : Utils::sanitize_uid( get_post_meta( $id, '_vbfc_uid', true ) );
			if ( '' === $uid ) {
				continue;
			}
			if ( Player_Renderer::is_private_video( $uid, $id, Privacy::SITE_DEFAULT )
				&& ! ( class_exists( Access_Control::class ) && Access_Control::can_view_uid( $uid, $post_id ) ) ) {
				continue;
			}
			$entries[] = array(
				'uid' => $uid,
				'id'  => $id,
			);
			if ( count( $entries ) >= $count ) {
				break;
			}
		}

		return self::render_playlist(
			$entries,
			array_merge( array( 'title' => '' ), $attrs ),
			'vbfc/latest-videos',
			$block
		);
	}

	/**
	 * Shared playlist markup.
	 *
	 * @param array          $entries    Sanitized entries [{uid, title?, id?}].
	 * @param array          $attrs      Block attributes.
	 * @param string         $block_name Block name.
	 * @param \WP_Block|null $block      Block instance.
	 * @return string
	 */
	public static function render_playlist( array $entries, array $attrs, string $block_name, $block = null ): string {
		if ( empty( $entries ) ) {
			if ( Player_Renderer::is_editor_context() ) {
				return sprintf(
					'<div class="vbfc-playlist-notice">%s</div>',
					esc_html__( 'This playlist has no videos yet.', 'video-block-for-cloudflare' )
				);
			}
			return '';
		}

		$layout         = isset( $attrs['layout'] ) && 'grid' === $attrs['layout'] ? 'grid' : 'list';
		$show_titles    = ! isset( $attrs['showTitles'] ) || Utils::bool_attr( $attrs['showTitles'] );
		$show_durations = ! isset( $attrs['showDurations'] ) || Utils::bool_attr( $attrs['showDurations'] );
		$autoplay_next  = ! isset( $attrs['autoplayNext'] ) || Utils::bool_attr( $attrs['autoplayNext'] );
		$loop           = isset( $attrs['loop'] ) && Utils::bool_attr( $attrs['loop'] );
		$title          = isset( $attrs['title'] ) && is_string( $attrs['title'] ) ? sanitize_text_field( $attrs['title'] ) : '';
		$post_id        = Player_Renderer::context_post_id( $block );

		$items = array();
		foreach ( $entries as $index => $entry ) {
			$data        = self::entry_data( $entry['uid'] );
			$entry_title = ! empty( $entry['title'] ) ? (string) $entry['title'] : $data['title'];
			if ( '' === $entry_title ) {
				/* translators: %d: position of the video in the playlist. */
				$entry_title = sprintf( __( 'Video %d', 'video-block-for-cloudflare' ), $index + 1 );
			}
			$args    = array(
				'uid'      => $entry['uid'],
				'id'       => ! empty( $entry['id'] ) ? (int) $entry['id'] : $data['attachment_id'],
				'title'    => $entry_title,
				'postId'   => $post_id,
				'duration' => $data['duration'],
			);
			$items[] = array(
				'args'   => $args,
				'config' => Player_Renderer::player_config( $args ),
				'data'   => $data,
				'title'  => $entry_title,
			);
		}

		$classes = array( 'vbfc-playlist', 'is-layout-' . $layout );
		if ( ! $show_titles ) {
			$classes[] = 'hide-titles';
		}
		if ( ! $show_durations ) {
			$classes[] = 'hide-durations';
		}

		$settings = wp_json_encode(
			array(
				'autoplayNext' => $autoplay_next || $loop,
				'loop'         => $loop,
			),
			JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
		);

		$wrapper = self::wrapper_attributes( $block_name, $classes, array( 'data-vbfc-playlist' => (string) $settings ), $attrs );

		$html = '<div ' . $wrapper . '>';
		if ( '' !== $title ) {
			$html .= '<h3 class="vbfc-playlist__title">' . esc_html( $title ) . '</h3>';
		}

		// Stage: the first entry's player.
		$html .= '<div class="vbfc-playlist__stage">' . Player_Renderer::render( $items[0]['args'] ) . '</div>';

		$html .= '<ol class="vbfc-playlist__entries">';
		foreach ( $items as $index => $item ) {
			$config_json = wp_json_encode( $item['config'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );
			$li_classes  = 'vbfc-playlist__entry' . ( 0 === $index ? ' is-active' : '' ) . ( $item['data']['is_private'] ? ' is-private' : '' );
			$duration    = $item['data']['duration'] > 0 ? Utils::format_duration( (float) $item['data']['duration'] ) : '';
			$poster      = '' !== (string) $item['config']['poster'] ? (string) $item['config']['poster'] : $item['data']['poster'];

			$html .= '<li class="' . esc_attr( $li_classes ) . '" data-vbfc-entry="' . esc_attr( (string) $config_json ) . '">';
			$html .= '<button type="button" class="vbfc-playlist__entry-button" aria-label="' . esc_attr(
				/* translators: %s: video title. */
				sprintf( __( 'Play %s', 'video-block-for-cloudflare' ), $item['title'] )
			) . '"' . ( 0 === $index ? ' aria-current="true"' : '' ) . '>';
			$html .= '<span class="vbfc-playlist__entry-thumb">';
			if ( '' !== $poster ) {
				$html .= '<img src="' . esc_url( $poster ) . '" alt="" loading="lazy" decoding="async" />';
			} elseif ( $item['data']['is_private'] ) {
				$html .= '<span class="vbfc-playlist__entry-private">' . esc_html__( 'Private video', 'video-block-for-cloudflare' ) . '</span>';
			}
			$html .= '</span>';
			if ( $show_titles ) {
				$html .= '<span class="vbfc-playlist__entry-title">' . esc_html( $item['title'] ) . '</span>';
			}
			if ( $show_durations && '' !== $duration ) {
				$html .= '<span class="vbfc-playlist__entry-duration">' . esc_html( $duration ) . '</span>';
			}
			$html .= '</button>';
			$html .= '</li>';
		}
		$html .= '</ol>';
		$html .= '</div>';

		Player_Renderer::enqueue();

		/**
		 * Filters playlist markup.
		 *
		 * @param string $html       Markup.
		 * @param array  $entries    Entries.
		 * @param array  $attrs      Block attributes.
		 * @param string $block_name Block name.
		 */
		return (string) apply_filters( 'vbfc_playlist_html', $html, $entries, $attrs, $block_name );
	}

	/**
	 * Wrapper attributes: block supports when rendering the block itself,
	 * otherwise built manually.
	 *
	 * @param string $block_name Block name.
	 * @param array  $classes    Classes.
	 * @param array  $extra      Extra attributes.
	 * @param array  $attrs      Block attributes.
	 * @return string
	 */
	private static function wrapper_attributes( string $block_name, array $classes, array $extra, array $attrs ): string {
		$current = class_exists( '\WP_Block_Supports' ) ? \WP_Block_Supports::$block_to_render : null;
		if ( is_array( $current ) && isset( $current['blockName'] ) && $block_name === $current['blockName'] && function_exists( 'get_block_wrapper_attributes' ) ) {
			$attributes = get_block_wrapper_attributes( array_merge( array( 'class' => implode( ' ', $classes ) ), $extra ) );
			if ( '' !== $attributes ) {
				return $attributes;
			}
		}

		array_unshift( $classes, 'wp-block-' . str_replace( '/', '-', $block_name ) );
		if ( ! empty( $attrs['align'] ) && in_array( $attrs['align'], array( 'wide', 'full', 'left', 'right', 'center' ), true ) ) {
			$classes[] = 'align' . $attrs['align'];
		}
		if ( ! empty( $attrs['className'] ) && is_string( $attrs['className'] ) ) {
			foreach ( preg_split( '/\s+/', trim( $attrs['className'] ) ) as $class ) {
				$classes[] = sanitize_html_class( $class );
			}
		}

		$out = 'class="' . esc_attr( implode( ' ', array_filter( array_unique( $classes ) ) ) ) . '"';
		foreach ( $extra as $name => $value ) {
			$out .= ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		return $out;
	}
}
