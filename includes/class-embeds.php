<?php
/**
 * Embeds: Stream URL embed handler, [video] override, core/video,
 * core/embed and core/media-text swaps, and new-post prefill.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/class-block-editor-content.php
 * (wp_video_shortcode_override, default_content) and
 * class-block-replacement.php (core/media-text swap).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Embed integrations.
 */
final class Embeds {

	/**
	 * Nonce action for post-new.php?vbfc_uid= prefill links.
	 */
	const NEW_POST_NONCE = 'vbfc-new-post';

	/**
	 * Query arg carrying the uid on post-new.php.
	 */
	const NEW_POST_ARG = 'vbfc_uid';

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_embed_handler' ) );
		add_filter( 'wp_video_shortcode_override', array( $this, 'video_shortcode_override' ), 10, 4 );
		add_filter( 'render_block_core/video', array( $this, 'render_core_video' ), 10, 2 );
		add_filter( 'render_block_core/embed', array( $this, 'render_core_embed' ), 10, 2 );
		add_filter( 'render_block_core/media-text', array( $this, 'render_media_text' ), 10, 2 );
		add_filter( 'default_content', array( $this, 'default_content' ), 10, 2 );
		add_filter( 'default_title', array( $this, 'default_title' ), 10, 2 );
	}

	/**
	 * Register the Stream URL embed handler.
	 *
	 * @return void
	 */
	public function register_embed_handler(): void {
		wp_embed_register_handler( 'vbfc', Utils::url_regex(), array( $this, 'embed_handler' ) );
	}

	/**
	 * Embed handler callback.
	 *
	 * @param array  $matches Regex matches (group 1 = uid).
	 * @param array  $attr    Embed attributes (width/height).
	 * @param string $url     Original URL.
	 * @param array  $rawattr Raw attributes.
	 * @return string
	 */
	public function embed_handler( $matches, $attr, $url, $rawattr ) {
		$uid = isset( $matches[1] ) ? Utils::sanitize_uid( strtolower( (string) $matches[1] ) ) : '';
		if ( '' === $uid ) {
			$uid = Utils::sanitize_uid( Utils::parse_uid_from_url( (string) $url ) );
		}
		if ( '' === $uid ) {
			return '';
		}

		$args           = self::args_from_url( (string) $url );
		$args['uid']    = $uid;
		$args['postId'] = (int) get_the_ID();

		$html = Player_Renderer::render( $args );

		// The editor previews core/embed through the oEmbed proxy inside a
		// sandboxed iframe: ship the player assets along so it can play.
		if ( '' !== $html && Player_Renderer::is_editor_context() ) {
			$html .= self::standalone_assets();
		}

		/**
		 * Filters the embed handler output.
		 *
		 * @param string $html Markup.
		 * @param string $uid  Stream UID.
		 * @param string $url  Embedded URL.
		 */
		return (string) apply_filters( 'vbfc_embed_html', $html, $uid, $url );
	}

	/**
	 * Map player query parameters of a Stream URL onto player args
	 * (Cloudflare's iframe player params plus VideoPress' names).
	 *
	 * @param string $url URL.
	 * @return array
	 */
	public static function args_from_url( string $url ): array {
		$args  = array();
		$query = (string) wp_parse_url( html_entity_decode( $url, ENT_QUOTES ), PHP_URL_QUERY );
		if ( '' === $query ) {
			return $args;
		}
		parse_str( $query, $q );
		$q = array_change_key_case( (array) $q, CASE_LOWER );

		foreach ( array( 'autoplay', 'loop', 'muted', 'controls' ) as $key ) {
			if ( isset( $q[ $key ] ) && is_string( $q[ $key ] ) ) {
				$args[ $key ] = Shortcodes::to_bool( $q[ $key ], 'controls' === $key );
			}
		}
		if ( isset( $q['playsinline'] ) && is_string( $q['playsinline'] ) ) {
			$args['playsinline'] = Shortcodes::to_bool( $q['playsinline'], true );
		}
		$preload = $q['preload'] ?? ( $q['preloadcontent'] ?? null );
		if ( is_string( $preload ) && '' !== $preload ) {
			$preload         = strtolower( $preload );
			$args['preload'] = in_array( $preload, array( 'auto', 'metadata', 'none' ), true ) ? $preload : ( Shortcodes::to_bool( $preload, true ) ? 'auto' : 'none' );
		}
		$poster = $q['poster'] ?? ( $q['posterurl'] ?? null );
		if ( is_string( $poster ) && '' !== $poster ) {
			$args['poster'] = esc_url_raw( $poster );
		}
		foreach ( array( 'starttime', 'at', 't' ) as $key ) {
			if ( isset( $q[ $key ] ) && is_string( $q[ $key ] ) && '' !== $q[ $key ] ) {
				$args['startTime'] = Shortcodes::parse_time( $q[ $key ] );
				break;
			}
		}
		if ( isset( $q['defaulttexttrack'] ) && is_string( $q['defaulttexttrack'] ) && '' !== $q['defaulttexttrack'] ) {
			$args['showCaptions'] = true;
		}
		foreach ( array(
			'primarycolor' => 'seekbarPlayedColor',
			'sbc'          => 'seekbarColor',
			'sblc'         => 'seekbarLoadingColor',
			'sbpc'         => 'seekbarPlayedColor',
		) as $param => $key ) {
			if ( isset( $q[ $param ] ) && is_string( $q[ $param ] ) && '' !== $q[ $param ] ) {
				$color        = $q[ $param ];
				$args[ $key ] = preg_match( '/^[0-9a-f]{3,8}$/i', $color ) ? '#' . $color : $color;
			}
		}

		return $args;
	}

	/**
	 * Override core [video] for Stream URLs and Stream-backed attachments.
	 *
	 * @param string $output   Override output ('' = no override).
	 * @param array  $attr     Shortcode attributes.
	 * @param string $content  Enclosed content.
	 * @param int    $instance Instance counter.
	 * @return string
	 */
	public function video_shortcode_override( $output, $attr, $content, $instance ) {
		if ( '' !== (string) $output || ! is_array( $attr ) ) {
			return $output;
		}

		$uid = '';
		$id  = 0;

		$keys = array_unique( array_merge( array( 'src', 'mp4', 'm4v', 'webm', 'ogv', 'mov', 'flv', 'm3u8' ), function_exists( 'wp_get_video_extensions' ) ? wp_get_video_extensions() : array() ) );
		foreach ( $keys as $key ) {
			if ( empty( $attr[ $key ] ) || ! is_string( $attr[ $key ] ) ) {
				continue;
			}
			$url    = html_entity_decode( $attr[ $key ], ENT_QUOTES );
			$parsed = Utils::parse_uid_from_url( $url );
			if ( '' !== $parsed && preg_match( '#^https?://#i', $url ) ) {
				$uid = Utils::sanitize_uid( $parsed );
				$id  = class_exists( Attachment::class ) ? Attachment::find_by_uid( $uid ) : 0;
				break;
			}
			$attachment_id = attachment_url_to_postid( $url );
			if ( $attachment_id && self::should_swap_attachment( $attachment_id, 'shortcode' ) ) {
				$uid = Attachment::get_uid( $attachment_id );
				$id  = $attachment_id;
				break;
			}
		}

		if ( '' === $uid && ! empty( $attr['id'] ) && self::should_swap_attachment( absint( $attr['id'] ), 'shortcode' ) ) {
			$id  = absint( $attr['id'] );
			$uid = Attachment::get_uid( $id );
		}

		if ( '' === $uid ) {
			return $output;
		}

		$args = array(
			'uid'      => $uid,
			'id'       => $id,
			'postId'   => (int) get_the_ID(),
			'autoplay' => Shortcodes::to_bool( $attr['autoplay'] ?? null, false ),
			'loop'     => Shortcodes::to_bool( $attr['loop'] ?? null, false ),
			'muted'    => Shortcodes::to_bool( $attr['muted'] ?? null, false ),
		);
		if ( ! empty( $attr['preload'] ) && in_array( $attr['preload'], array( 'auto', 'metadata', 'none' ), true ) ) {
			$args['preload'] = $attr['preload'];
		}
		if ( ! empty( $attr['poster'] ) ) {
			$args['poster'] = esc_url_raw( (string) $attr['poster'] );
		}
		$width  = isset( $attr['width'] ) ? absint( $attr['width'] ) : 0;
		$height = isset( $attr['height'] ) ? absint( $attr['height'] ) : 0;
		if ( $width > 0 ) {
			$args['maxWidth'] = $width . 'px';
			if ( $height > 0 ) {
				$args['videoRatio'] = round( $height / $width * 100, 4 );
			}
		}
		if ( ! empty( $attr['class'] ) ) {
			$args['className'] = (string) $attr['class'];
		}

		$html = Player_Renderer::render( $args );
		return '' !== $html ? $html : $output;
	}

	/**
	 * Replace core/video blocks that point at Stream-backed attachments or
	 * Stream URLs.
	 *
	 * @param string $content Block HTML.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public function render_core_video( $content, $block ) {
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$video = self::parse_video_tag( (string) $content );
		$uid   = '';
		$id    = isset( $attrs['id'] ) ? absint( $attrs['id'] ) : 0;

		if ( $id && self::should_swap_attachment( $id, 'core/video' ) ) {
			$uid = Attachment::get_uid( $id );
		} elseif ( '' !== $video['src'] && preg_match( '#^https?://#i', $video['src'] ) ) {
			$uid = Utils::sanitize_uid( Utils::parse_uid_from_url( $video['src'] ) );
			if ( '' !== $uid && $id && class_exists( Attachment::class ) && Attachment::get_uid( $id ) !== $uid ) {
				$id = 0;
			}
		}

		if ( '' === $uid ) {
			return $content;
		}

		$args = array(
			'uid'         => $uid,
			'id'          => $id,
			'postId'      => (int) get_the_ID(),
			'autoplay'    => isset( $attrs['autoplay'] ) ? (bool) $attrs['autoplay'] : $video['autoplay'],
			'loop'        => isset( $attrs['loop'] ) ? (bool) $attrs['loop'] : $video['loop'],
			'muted'       => isset( $attrs['muted'] ) ? (bool) $attrs['muted'] : $video['muted'],
			'controls'    => isset( $attrs['controls'] ) ? (bool) $attrs['controls'] : $video['controls'],
			'playsinline' => isset( $attrs['playsInline'] ) ? (bool) $attrs['playsInline'] : $video['playsinline'],
			'preload'     => isset( $attrs['preload'] ) ? (string) $attrs['preload'] : $video['preload'],
			'poster'      => isset( $attrs['poster'] ) ? (string) $attrs['poster'] : $video['poster'],
			'caption'     => self::extract_caption( (string) $content ),
			'align'       => isset( $attrs['align'] ) ? (string) $attrs['align'] : '',
			'className'   => isset( $attrs['className'] ) ? (string) $attrs['className'] : '',
			'anchor'      => self::extract_anchor( (string) $content ),
		);

		$html = Player_Renderer::render( $args );
		return '' !== $html ? $html : $content;
	}

	/**
	 * Replace core/embed blocks whose URL is a Stream URL.
	 *
	 * @param string $content Block HTML.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public function render_core_embed( $content, $block ) {
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$url   = isset( $attrs['url'] ) ? (string) $attrs['url'] : '';
		if ( '' === $url || ! preg_match( Utils::url_regex(), $url, $m ) ) {
			return $content;
		}
		$uid = Utils::sanitize_uid( strtolower( isset( $m[1] ) ? (string) $m[1] : '' ) );
		if ( '' === $uid ) {
			$uid = Utils::sanitize_uid( Utils::parse_uid_from_url( $url ) );
		}
		if ( '' === $uid ) {
			return $content;
		}

		$args = array_merge(
			self::args_from_url( $url ),
			array(
				'uid'       => $uid,
				'postId'    => (int) get_the_ID(),
				'caption'   => self::extract_caption( (string) $content ),
				'align'     => isset( $attrs['align'] ) ? (string) $attrs['align'] : '',
				'className' => isset( $attrs['className'] ) ? (string) $attrs['className'] : '',
				'anchor'    => self::extract_anchor( (string) $content ),
			)
		);

		$html = Player_Renderer::render( $args );
		return '' !== $html ? $html : $content;
	}

	/**
	 * Replace the <video> of core/media-text blocks using a Stream-backed
	 * attachment.
	 *
	 * @param string $content Block HTML.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public function render_media_text( $content, $block ) {
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		if ( empty( $attrs['mediaId'] ) || ( isset( $attrs['mediaType'] ) && 'video' !== $attrs['mediaType'] ) ) {
			return $content;
		}
		$id = absint( $attrs['mediaId'] );
		if ( ! self::should_swap_attachment( $id, 'core/media-text' ) ) {
			return $content;
		}

		$player = Player_Renderer::render(
			array(
				'uid'      => Attachment::get_uid( $id ),
				'id'       => $id,
				'postId'   => (int) get_the_ID(),
				'controls' => true,
			)
		);
		if ( '' === $player ) {
			return $content;
		}

		$replaced = preg_replace( '#<video\b[^>]*>.*?</video>#is', addcslashes( $player, '\\$' ), (string) $content, 1, $count );
		return ( $count && is_string( $replaced ) ) ? $replaced : $content;
	}

	/**
	 * Prefill new posts opened from the dashboard's "Add to new post".
	 *
	 * @param string   $content Default content.
	 * @param \WP_Post $post    Post.
	 * @return string
	 */
	public function default_content( $content, $post ) {
		if ( '' !== (string) $content ) {
			return $content;
		}
		$uid = self::requested_uid( $post );
		if ( '' === $uid ) {
			return $content;
		}

		$attrs = array( 'uid' => $uid );
		$id    = class_exists( Attachment::class ) ? Attachment::find_by_uid( $uid ) : 0;
		if ( $id ) {
			$attrs['id'] = $id;
		}

		return serialize_block(
			array(
				'blockName'    => 'vbfc/video',
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}

	/**
	 * Prefill the title of posts opened from "Add to new post".
	 *
	 * @param string   $title Default title.
	 * @param \WP_Post $post  Post.
	 * @return string
	 */
	public function default_title( $title, $post ) {
		if ( '' !== (string) $title ) {
			return $title;
		}
		$uid = self::requested_uid( $post );
		if ( '' === $uid || ! class_exists( Attachment::class ) ) {
			return $title;
		}
		$id = Attachment::find_by_uid( $uid );
		return $id ? (string) get_post_field( 'post_title', $id, 'raw' ) : $title;
	}

	/**
	 * Build the "new post with this video" URL.
	 *
	 * @param string $uid       Stream UID.
	 * @param string $post_type Post type.
	 * @return string
	 */
	public static function new_post_url( string $uid, string $post_type = 'post' ): string {
		$args = array(
			self::NEW_POST_ARG => $uid,
			'_wpnonce'         => wp_create_nonce( self::NEW_POST_NONCE ),
		);
		if ( 'post' !== $post_type ) {
			$args['post_type'] = $post_type;
		}
		return add_query_arg( $args, admin_url( 'post-new.php' ) );
	}

	/**
	 * Validated uid from post-new.php?vbfc_uid=…&_wpnonce=….
	 *
	 * @param \WP_Post|null $post Post being created.
	 * @return string
	 */
	private static function requested_uid( $post ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below.
		if ( empty( $_GET[ self::NEW_POST_ARG ] ) || empty( $_GET['_wpnonce'] ) ) {
			return '';
		}
		$nonce = sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) );
		$uid   = Utils::sanitize_uid( strtolower( sanitize_text_field( wp_unslash( $_GET[ self::NEW_POST_ARG ] ) ) ) );
		// phpcs:enable

		if ( '' === $uid || ! wp_verify_nonce( $nonce, self::NEW_POST_NONCE ) ) {
			return '';
		}
		$post_id = ( $post instanceof \WP_Post ) ? (int) $post->ID : 0;
		if ( $post_id ? ! current_user_can( 'edit_post', $post_id ) : ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		return $uid;
	}

	/**
	 * Whether a WordPress attachment should be played through Stream.
	 *
	 * @param int    $id      Attachment ID.
	 * @param string $context 'shortcode', 'core/video' or 'core/media-text'.
	 * @return bool
	 */
	public static function should_swap_attachment( int $id, string $context ): bool {
		if ( ! $id || ! class_exists( Attachment::class ) || '' === Attachment::get_uid( $id ) ) {
			return false;
		}

		$is_stream_only = VBFC_MIME_TYPE === get_post_mime_type( $id );
		$file           = get_attached_file( $id );
		$file_missing   = ! $file || ! file_exists( $file );
		$swap           = $is_stream_only || $file_missing;

		if ( ! $swap && 'shortcode' === $context ) {
			$swap = 'ready' === get_post_meta( $id, '_vbfc_status', true ) || Utils::bool_attr( get_post_meta( $id, '_vbfc_ready', true ) );
		}

		/**
		 * Filters whether a local video attachment is replaced by the Stream player.
		 *
		 * @param bool   $swap    Whether to swap.
		 * @param int    $id      Attachment ID.
		 * @param string $context Where the video is rendered.
		 */
		return (bool) apply_filters( 'vbfc_replace_local_video', $swap, $id, $context );
	}

	/**
	 * Read the first <video> tag's attributes.
	 *
	 * @param string $html HTML.
	 * @return array{src:string, poster:string, preload:string, autoplay:bool, loop:bool, muted:bool, controls:bool, playsinline:bool}
	 */
	private static function parse_video_tag( string $html ): array {
		$out = array(
			'src'         => '',
			'poster'      => '',
			'preload'     => 'metadata',
			'autoplay'    => false,
			'loop'        => false,
			'muted'       => false,
			'controls'    => true,
			'playsinline' => false,
		);
		if ( '' === $html || ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $out;
		}
		$tags = new \WP_HTML_Tag_Processor( $html );
		if ( ! $tags->next_tag( 'video' ) ) {
			return $out;
		}
		$src           = $tags->get_attribute( 'src' );
		$poster        = $tags->get_attribute( 'poster' );
		$preload       = $tags->get_attribute( 'preload' );
		$out['src']    = is_string( $src ) ? $src : '';
		$out['poster'] = is_string( $poster ) ? $poster : '';
		if ( is_string( $preload ) && '' !== $preload ) {
			$out['preload'] = $preload;
		}
		$out['autoplay']    = null !== $tags->get_attribute( 'autoplay' );
		$out['loop']        = null !== $tags->get_attribute( 'loop' );
		$out['muted']       = null !== $tags->get_attribute( 'muted' );
		$out['controls']    = null !== $tags->get_attribute( 'controls' );
		$out['playsinline'] = null !== $tags->get_attribute( 'playsinline' );
		return $out;
	}

	/**
	 * Extract a <figcaption> from block HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function extract_caption( string $html ): string {
		if ( preg_match( '#<figcaption[^>]*>(.*?)</figcaption>#is', $html, $m ) ) {
			return trim( $m[1] );
		}
		return '';
	}

	/**
	 * Extract the id of the outer <figure>.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function extract_anchor( string $html ): string {
		if ( preg_match( '#^\s*<figure\b[^>]*\sid="([^"]+)"#i', $html, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Player stylesheet/script tags for the sandboxed oEmbed preview iframe.
	 * Only emitted when the player bundle has no WordPress script
	 * dependencies (those are not available inside the sandbox).
	 *
	 * @return string
	 */
	private static function standalone_assets(): string {
		Assets::ensure_registered();
		$scripts = wp_scripts();
		$styles  = wp_styles();
		$handle  = Assets::PLAYER_HANDLE;

		if ( ! isset( $scripts->registered[ $handle ] ) || ! $scripts->registered[ $handle ]->src || ! empty( $scripts->registered[ $handle ]->deps ) ) {
			return '';
		}

		$out = '';
		foreach ( array( Assets::PLAYER_VENDOR_STYLE, $handle ) as $style ) {
			if ( isset( $styles->registered[ $style ] ) && $styles->registered[ $style ]->src ) {
				$src  = add_query_arg( 'ver', $styles->registered[ $style ]->ver, $styles->registered[ $style ]->src );
				$out .= '<link rel="stylesheet" href="' . esc_url( $src ) . '" />'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- sandboxed oEmbed preview document.
			}
		}
		$out .= wp_get_inline_script_tag( 'window.vbfcPlayerSettings = ' . wp_json_encode( Assets::player_settings(), JSON_UNESCAPED_SLASHES ) . ';' );
		$out .= wp_get_script_tag(
			array(
				'src' => add_query_arg( 'ver', $scripts->registered[ $handle ]->ver, $scripts->registered[ $handle ]->src ),
			)
		);
		return $out;
	}
}
