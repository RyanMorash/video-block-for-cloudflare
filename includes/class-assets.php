<?php
/**
 * Script/style registration and localized state.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/class-block-editor-extensions.php
 * (editor bootstrap state).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the player, editor and editor-state assets.
 */
final class Assets {

	const PLAYER_HANDLE       = 'vbfc-player';
	const PLAYER_VENDOR_STYLE = 'vbfc-player-vendor';
	const EDITOR_HANDLE       = 'vbfc-editor';
	const EDITOR_STATE_HANDLE = 'vbfc-editor-state';
	const TEXT_DOMAIN         = 'video-block-for-cloudflare';

	/**
	 * Largest file accepted by Cloudflare's basic (non-tus) upload.
	 */
	const MAX_BASIC_UPLOAD_BYTES = 209715200;

	/**
	 * Whether register_assets() ran.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Whether the editor state inline script was attached.
	 *
	 * @var bool
	 */
	private static $editor_state_added = false;

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( __CLASS__, 'register_assets' ), 5 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_assets' ), 1 );
		add_filter( 'wp_resource_hints', array( $this, 'resource_hints' ), 10, 2 );
	}

	/**
	 * Register assets if init already ran but we were not registered yet.
	 *
	 * @return void
	 */
	public static function ensure_registered(): void {
		if ( ! self::$registered ) {
			self::register_assets();
		}
	}

	/**
	 * Register scripts and styles (idempotent).
	 *
	 * @return void
	 */
	public static function register_assets(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		// Player script.
		$player = self::asset( 'player/index' );
		wp_register_script(
			self::PLAYER_HANDLE,
			self::build_file_exists( 'player/index.js' ) ? self::build_url( 'player/index.js' ) : false,
			$player['dependencies'],
			$player['version'],
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script(
			self::PLAYER_HANDLE,
			'window.vbfcPlayerSettings = ' . wp_json_encode( self::player_settings(), JSON_UNESCAPED_SLASHES ) . ';',
			'before'
		);
		if ( in_array( 'wp-i18n', $player['dependencies'], true ) ) {
			wp_set_script_translations( self::PLAYER_HANDLE, self::TEXT_DOMAIN );
		}

		// Player styles: index.css (vendor CSS imported by the entry) and
		// style-index.css (our skin, split out by wp-scripts) — either may exist.
		$has_index = self::build_file_exists( 'player/index.css' );
		$has_style = self::build_file_exists( 'player/style-index.css' );
		if ( $has_index && $has_style ) {
			wp_register_style( self::PLAYER_VENDOR_STYLE, self::build_url( 'player/index.css' ), array(), $player['version'] );
			wp_register_style( self::PLAYER_HANDLE, self::build_url( 'player/style-index.css' ), array( self::PLAYER_VENDOR_STYLE ), $player['version'] );
		} elseif ( $has_index || $has_style ) {
			wp_register_style( self::PLAYER_HANDLE, self::build_url( $has_index ? 'player/index.css' : 'player/style-index.css' ), array(), $player['version'] );
		} else {
			wp_register_style( self::PLAYER_HANDLE, false, array(), $player['version'] );
		}

		// Editor state carrier: an empty handle the editor bundles depend on.
		wp_register_script( self::EDITOR_STATE_HANDLE, false, array(), VBFC_VERSION, false );

		// Editor-wide extensions.
		if ( self::build_file_exists( 'editor/index.js' ) ) {
			$editor = self::asset( 'editor/index' );
			wp_register_script(
				self::EDITOR_HANDLE,
				self::build_url( 'editor/index.js' ),
				array_unique( array_merge( $editor['dependencies'], array( self::EDITOR_STATE_HANDLE ) ) ),
				$editor['version'],
				true
			);
			wp_set_script_translations( self::EDITOR_HANDLE, self::TEXT_DOMAIN );
			if ( self::build_file_exists( 'editor/index.css' ) ) {
				wp_register_style( self::EDITOR_HANDLE, self::build_url( 'editor/index.css' ), array( 'wp-components' ), $editor['version'] );
			}
		}
	}

	/**
	 * Enqueue the editor bundle and print the editor state.
	 *
	 * @return void
	 */
	public function enqueue_editor_assets(): void {
		self::ensure_registered();
		self::add_editor_state();

		wp_enqueue_script( self::EDITOR_STATE_HANDLE );
		if ( wp_script_is( self::EDITOR_HANDLE, 'registered' ) ) {
			wp_enqueue_script( self::EDITOR_HANDLE );
		}
		if ( wp_style_is( self::EDITOR_HANDLE, 'registered' ) ) {
			wp_enqueue_style( self::EDITOR_HANDLE );
		}
	}

	/**
	 * Attach window.vbfcEditorState to the editor-state handle (once).
	 *
	 * @return void
	 */
	public static function add_editor_state(): void {
		if ( self::$editor_state_added ) {
			return;
		}
		self::$editor_state_added = true;
		wp_add_inline_script(
			self::EDITOR_STATE_HANDLE,
			'window.vbfcEditorState = ' . wp_json_encode( self::editor_state(), JSON_UNESCAPED_SLASHES ) . ';',
			'before'
		);
	}

	/**
	 * Front-end player settings (window.vbfcPlayerSettings).
	 *
	 * @return array
	 */
	public static function player_settings(): array {
		$settings = array(
			'restUrl'          => esc_url_raw( rest_url( 'vbfc/v1/' ) ),
			'restRoot'         => esc_url_raw( rest_url() ),
			'tokenEndpoint'    => esc_url_raw( rest_url( 'vbfc/v1/token' ) ),
			'customerHost'     => Utils::customer_host(),
			'preloadDisabled'  => Utils::bool_attr( Options::get( 'preload_disabled', false ) ),
			'downloadDisabled' => Utils::bool_attr( Options::get( 'download_disabled', false ) ),
			'i18n'             => array(
				// Keys match src/player/lib/settings.js defaultStrings().
				'privateError'      => __( 'This video is private. You do not have permission to watch it.', 'video-block-for-cloudflare' ),
				'loadError'         => __( 'This video could not be loaded.', 'video-block-for-cloudflare' ),
				/* translators: %s: video title. */
				'playVideo'         => __( 'Play video: %s', 'video-block-for-cloudflare' ),
				'playVideoUntitled' => __( 'Play video', 'video-block-for-cloudflare' ),
				'download'          => __( 'Download video', 'video-block-for-cloudflare' ),
				'quality'           => __( 'Quality', 'video-block-for-cloudflare' ),
				'chapters'          => __( 'Chapters', 'video-block-for-cloudflare' ),
				/* translators: %s: content rating, e.g. R-17. */
				'ratingNotice'      => __( 'This video is rated %s.', 'video-block-for-cloudflare' ),
				'ratingAdvice'      => __( 'It may contain content that is not suitable for all audiences.', 'video-block-for-cloudflare' ),
				'ratingContinue'    => __( 'Continue', 'video-block-for-cloudflare' ),
				'videoPlayer'       => __( 'Video player', 'video-block-for-cloudflare' ),
				'nowPlaying'        => __( 'Now playing', 'video-block-for-cloudflare' ),
			),
		);

		if ( is_user_logged_in() ) {
			$settings['nonce'] = wp_create_nonce( 'wp_rest' );
		}

		/**
		 * Filters window.vbfcPlayerSettings.
		 *
		 * @param array $settings Settings.
		 */
		return (array) apply_filters( 'vbfc_player_settings', $settings );
	}

	/**
	 * Block editor state (window.vbfcEditorState).
	 *
	 * @return array
	 */
	public static function editor_state(): array {
		$state = array(
			'isConfigured'        => Status::is_configured(),
			'hasCredentials'      => Status::has_credentials(),
			'canSign'             => Status::can_sign(),
			'customerHost'        => Utils::customer_host(),
			'customerCode'        => Options::get_customer_code(),
			'settingsUrl'         => admin_url( 'upload.php?page=vbfc#/settings' ),
			'dashboardUrl'        => admin_url( 'upload.php?page=vbfc' ),
			'defaultPrivacy'      => Utils::bool_attr( Options::get( 'private_for_site', false ) ),
			'preloadDisabled'     => Utils::bool_attr( Options::get( 'preload_disabled', false ) ),
			'downloadDisabled'    => Utils::bool_attr( Options::get( 'download_disabled', false ) ),
			'autoCaptions'        => Utils::bool_attr( Options::get( 'auto_captions', false ) ),
			'restNamespace'       => 'vbfc/v1',
			'restRoot'            => esc_url_raw( rest_url() ),
			'nonce'               => wp_create_nonce( 'wp_rest' ),
			'allowedMimeTypes'    => self::allowed_mime_types(),
			'maxBasicUploadBytes' => self::MAX_BASIC_UPLOAD_BYTES,
			'siteLocale'          => get_locale(),
			'captionsLanguage'    => Options::get_captions_language(),
			'canManageOptions'    => current_user_can( 'manage_options' ),
			'canUpload'           => current_user_can( 'upload_files' ),
		);

		/**
		 * Filters window.vbfcEditorState.
		 *
		 * @param array $state State.
		 */
		return (array) apply_filters( 'vbfc_editor_state', $state );
	}

	/**
	 * Video formats accepted for upload (extension regex => mime), limited to
	 * those Cloudflare Stream ingests and WordPress allows for this user.
	 *
	 * @return array<string, string>
	 */
	public static function allowed_mime_types(): array {
		$stream = array(
			'mp4|m4v'      => 'video/mp4',
			'mov|qt'       => 'video/quicktime',
			'mkv'          => 'video/x-matroska',
			'avi'          => 'video/avi',
			'flv'          => 'video/x-flv',
			'ts|mts|m2ts'  => 'video/mp2t',
			'mxf'          => 'application/mxf',
			'3gp|3gpp'     => 'video/3gpp',
			'3g2|3gp2'     => 'video/3gpp2',
			'webm'         => 'video/webm',
			'mpeg|mpg|mpe' => 'video/mpeg',
		);

		// Keep WordPress' own video types that Stream understands (same mime).
		$wp_allowed   = function_exists( 'get_allowed_mime_types' ) ? get_allowed_mime_types() : array();
		$stream_mimes = array_values( $stream );
		foreach ( $wp_allowed as $exts => $mime ) {
			if ( in_array( $mime, $stream_mimes, true ) && ! isset( $stream[ $exts ] ) ) {
				$stream[ $exts ] = $mime;
			}
		}

		/**
		 * Filters the video formats accepted by the uploaders.
		 *
		 * @param array $types Extension regex => mime type.
		 */
		return (array) apply_filters( 'vbfc_allowed_mime_types', $stream );
	}

	/**
	 * Preconnect to the Stream delivery host on front-end pages that show a
	 * player (not site-wide: visitors' browsers only contact Cloudflare on
	 * pages with a video).
	 *
	 * Block themes render the template before wp_head, so an enqueued player
	 * script is reliable there; on classic themes the queried post's content
	 * is checked for Stream embeds.
	 *
	 * @param array  $urls          URLs to print for the relation type.
	 * @param string $relation_type Relation type.
	 * @return array
	 */
	public function resource_hints( $urls, $relation_type ) {
		if ( 'preconnect' !== $relation_type || is_admin() || ! Status::has_credentials() ) {
			return $urls;
		}

		$has_player = wp_script_is( self::PLAYER_HANDLE, 'enqueued' ) || wp_script_is( self::PLAYER_HANDLE, 'done' );
		if ( ! $has_player && is_singular() ) {
			$has_player = array() !== Access_Control::get_post_uids( (int) get_queried_object_id() );
		}

		/**
		 * Filters whether to preconnect to the Cloudflare Stream host on this page.
		 *
		 * @param bool $preconnect Default: true when the page shows a player.
		 */
		if ( ! apply_filters( 'vbfc_preconnect', $has_player ) ) {
			return $urls;
		}
		$urls   = (array) $urls;
		$urls[] = array(
			'href'        => 'https://' . Utils::customer_host(),
			'crossorigin' => 'anonymous',
		);
		return $urls;
	}

	/**
	 * Read a build/*.asset.php file.
	 *
	 * @param string $name Path relative to build/ without extension, e.g. 'player/index'.
	 * @return array{dependencies: array, version: string}
	 */
	public static function asset( string $name ): array {
		$file  = VBFC_PLUGIN_DIR . 'build/' . $name . '.asset.php';
		$asset = file_exists( $file ) ? include $file : array();
		if ( ! is_array( $asset ) ) {
			$asset = array();
		}
		return array(
			'dependencies' => isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array(),
			'version'      => isset( $asset['version'] ) ? (string) $asset['version'] : VBFC_VERSION,
		);
	}

	/**
	 * Whether a build file exists.
	 *
	 * @param string $path Path relative to build/.
	 * @return bool
	 */
	public static function build_file_exists( string $path ): bool {
		return file_exists( VBFC_PLUGIN_DIR . 'build/' . $path );
	}

	/**
	 * URL of a build file.
	 *
	 * @param string $path Path relative to build/.
	 * @return string
	 */
	public static function build_url( string $path ): string {
		return VBFC_PLUGIN_URL . 'build/' . $path;
	}
}
