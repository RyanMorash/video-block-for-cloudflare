<?php
/**
 * Admin integration: Media → Cloudflare Stream dashboard, settings
 * shortcut, notices, plugin action links and media row actions.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/class-admin-ui.php.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Admin page and related admin UI.
 */
final class Admin_Page {

	const SLUG            = 'vbfc';
	const SETTINGS_SLUG   = 'vbfc-settings';
	const SCRIPT_HANDLE   = 'vbfc-admin';
	const NOTICE_META     = 'vbfc_notice_dismissed';
	const PROMOTE_ACTION  = 'vbfc_promote';
	const DISMISS_ACTION  = 'vbfc_dismiss_notice';
	const BULK_ACTION     = 'vbfc_bulk_promote';
	const FLASH_TRANSIENT = 'vbfc_admin_flash_';

	/**
	 * Hook suffix of the dashboard page.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_notices', array( $this, 'not_configured_notice' ) );
		add_action( 'admin_notices', array( $this, 'flash_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( VBFC_PLUGIN_FILE ), array( $this, 'plugin_action_links' ) );
		add_filter( 'media_row_actions', array( $this, 'media_row_actions' ), 10, 2 );
		add_action( 'admin_post_' . self::PROMOTE_ACTION, array( $this, 'handle_promote' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'handle_dismiss' ) );
		add_action( 'wp_ajax_' . self::DISMISS_ACTION, array( $this, 'handle_dismiss_ajax' ) );
		add_filter( 'bulk_actions-upload', array( $this, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_bulk_actions' ), 10, 3 );
	}

	/**
	 * Dashboard URL, optionally with a hash route.
	 *
	 * @param string $route Route such as '/settings' or '/video/12'.
	 * @return string
	 */
	public static function url( string $route = '' ): string {
		$url = admin_url( 'upload.php?page=' . self::SLUG );
		return '' !== $route ? $url . '#' . $route : $url;
	}

	/**
	 * Register menu pages.
	 *
	 * @return void
	 */
	public function add_menu(): void {
		$this->hook_suffix = (string) add_media_page(
			__( 'Cloudflare Stream', 'video-block-for-cloudflare' ),
			__( 'Cloudflare Stream', 'video-block-for-cloudflare' ),
			'upload_files',
			self::SLUG,
			array( $this, 'render' )
		);

		$settings_hook = add_options_page(
			__( 'Cloudflare Stream', 'video-block-for-cloudflare' ),
			__( 'Cloudflare Stream', 'video-block-for-cloudflare' ),
			'manage_options',
			self::SETTINGS_SLUG,
			array( $this, 'render_settings_redirect' )
		);
		if ( $settings_hook ) {
			add_action( 'load-' . $settings_hook, array( $this, 'redirect_settings' ) );
		}
	}

	/**
	 * Redirect Settings → Cloudflare Stream to the dashboard settings route.
	 *
	 * @return void
	 */
	public function redirect_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_safe_redirect( self::url( '/settings' ) );
		exit;
	}

	/**
	 * Fallback output if the redirect could not happen.
	 *
	 * @return void
	 */
	public function render_settings_redirect(): void {
		printf(
			'<div class="wrap"><h1>%1$s</h1><p><a class="button button-primary" href="%2$s">%3$s</a></p></div>',
			esc_html__( 'Cloudflare Stream', 'video-block-for-cloudflare' ),
			esc_url( self::url( '/settings' ) ),
			esc_html__( 'Open Cloudflare Stream settings', 'video-block-for-cloudflare' )
		);
	}

	/**
	 * Render the dashboard root.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage videos.', 'video-block-for-cloudflare' ) );
		}

		echo '<div class="wrap vbfc-admin-wrap">';
		echo '<h1 class="screen-reader-text">' . esc_html__( 'Cloudflare Stream', 'video-block-for-cloudflare' ) . '</h1>';
		if ( ! Assets::build_file_exists( 'admin/index.js' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The Cloudflare Stream dashboard assets are missing. Run "npm run build" in the plugin directory.', 'video-block-for-cloudflare' ) . '</p></div>';
		}
		echo '<div id="vbfc-admin" class="vbfc-admin"></div>';
		echo '<noscript><div class="notice notice-warning"><p>' . esc_html__( 'The Cloudflare Stream dashboard requires JavaScript.', 'video-block-for-cloudflare' ) . '</p></div></noscript>';
		echo '</div>';
	}

	/**
	 * Enqueue the dashboard app on its screen.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public function enqueue( $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		Assets::ensure_registered();
		wp_enqueue_media();

		if ( ! Assets::build_file_exists( 'admin/index.js' ) ) {
			return;
		}

		$asset = Assets::asset( 'admin/index' );
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			Assets::build_url( 'admin/index.js' ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
		wp_set_script_translations( self::SCRIPT_HANDLE, 'video-block-for-cloudflare', VBFC_PLUGIN_DIR . 'languages' );
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.vbfcAdmin = ' . wp_json_encode( self::admin_state(), JSON_UNESCAPED_SLASHES ) . ';',
			'before'
		);

		$style_deps = array( 'wp-components' );
		if ( Assets::build_file_exists( 'admin/index.css' ) ) {
			wp_enqueue_style( self::SCRIPT_HANDLE, Assets::build_url( 'admin/index.css' ), $style_deps, $asset['version'] );
			$style_deps[] = self::SCRIPT_HANDLE;
		}
		if ( Assets::build_file_exists( 'admin/style-index.css' ) ) {
			wp_enqueue_style( self::SCRIPT_HANDLE . '-style', Assets::build_url( 'admin/style-index.css' ), $style_deps, $asset['version'] );
		}
		if ( ! Assets::build_file_exists( 'admin/index.css' ) && ! Assets::build_file_exists( 'admin/style-index.css' ) ) {
			wp_enqueue_style( 'wp-components' );
		}
	}

	/**
	 * State printed as window.vbfcAdmin.
	 *
	 * @return array
	 */
	public static function admin_state(): array {
		$settings = Options::all();
		// Defensive: never expose secrets even if they ever end up in the array.
		foreach ( array( 'api_token', 'signing_key', 'webhook_secret', 'pem' ) as $secret ) {
			unset( $settings[ $secret ] );
		}

		$state = array(
			'restNamespace'       => 'vbfc/v1',
			'restRoot'            => esc_url_raw( rest_url() ),
			'nonce'               => wp_create_nonce( 'wp_rest' ),
			'contentNonce'        => wp_create_nonce( Embeds::NEW_POST_NONCE ),
			'siteId'              => get_current_blog_id(),
			'userId'              => get_current_user_id(),
			'isConfigured'        => Status::is_configured(),
			'hasCredentials'      => Status::has_credentials(),
			'canSign'             => Status::can_sign(),
			'canManageOptions'    => current_user_can( 'manage_options' ),
			'customerHost'        => Utils::customer_host(),
			'customerCode'        => Options::get_customer_code(),
			'settings'            => $settings,
			'maxBasicUploadBytes' => Assets::MAX_BASIC_UPLOAD_BYTES,
			'allowedMimeTypes'    => Assets::allowed_mime_types(),
			'newPostUrl'          => admin_url( 'post-new.php' ),
			'mediaUrl'            => admin_url( 'upload.php' ),
			'dashboardUrl'        => self::url(),
			'webhookUrl'          => esc_url_raw( rest_url( 'vbfc/v1/webhook' ) ),
			'locale'              => get_user_locale(),
			'captionsLanguage'    => Options::get_captions_language(),
			'version'             => VBFC_VERSION,
		);

		/**
		 * Filters window.vbfcAdmin.
		 *
		 * @param array $state State.
		 */
		return (array) apply_filters( 'vbfc_admin_state', $state );
	}

	/**
	 * "Not configured" notice on Plugins / Media / Dashboard screens.
	 *
	 * @return void
	 */
	public function not_configured_notice(): void {
		if ( ! current_user_can( 'manage_options' ) || Status::is_configured() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->base, array( 'plugins', 'upload', 'dashboard' ), true ) || $screen->id === $this->hook_suffix ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::NOTICE_META, true ) ) {
			return;
		}

		$connection = Options::get( 'connection', array() );
		$error      = is_array( $connection ) && ! empty( $connection['error'] ) ? (string) $connection['error'] : '';

		if ( Status::has_credentials() && '' !== $error ) {
			/* translators: %s: error message from Cloudflare. */
			$message = sprintf( __( 'Video Block for Cloudflare Stream could not connect to Cloudflare: %s', 'video-block-for-cloudflare' ), $error );
		} elseif ( Status::has_credentials() ) {
			$message = __( 'Video Block for Cloudflare Stream has credentials but the connection has not been verified yet.', 'video-block-for-cloudflare' );
		} else {
			$message = __( 'Video Block for Cloudflare Stream needs your Cloudflare account ID and an API token before you can upload and embed videos.', 'video-block-for-cloudflare' );
		}

		$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION );
		$ajax_nonce  = wp_create_nonce( self::DISMISS_ACTION );

		printf(
			'<div class="notice notice-warning is-dismissible vbfc-setup-notice" data-nonce="%1$s"><p>%2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a> <a href="%5$s">%6$s</a></p></div>',
			esc_attr( $ajax_nonce ),
			esc_html( $message ),
			esc_url( self::url( '/settings' ) ),
			esc_html__( 'Set up Cloudflare Stream', 'video-block-for-cloudflare' ),
			esc_url( $dismiss_url ),
			esc_html__( 'Dismiss', 'video-block-for-cloudflare' )
		);

		$script = sprintf(
			'(function(){var n=document.querySelector(".vbfc-setup-notice");if(!n){return;}n.addEventListener("click",function(e){if(!e.target.classList.contains("notice-dismiss")){return;}var d=new FormData();d.append("action",%1$s);d.append("_ajax_nonce",n.getAttribute("data-nonce"));fetch(%2$s,{method:"POST",credentials:"same-origin",body:d});});})();',
			wp_json_encode( self::DISMISS_ACTION ),
			wp_json_encode( admin_url( 'admin-ajax.php' ) )
		);
		wp_print_inline_script_tag( $script );
	}

	/**
	 * Dismiss the setup notice (link).
	 *
	 * @return void
	 */
	public function handle_dismiss(): void {
		check_admin_referer( self::DISMISS_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'video-block-for-cloudflare' ), '', array( 'response' => 403 ) );
		}
		update_user_meta( get_current_user_id(), self::NOTICE_META, time() );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Dismiss the setup notice (X button, AJAX).
	 *
	 * @return void
	 */
	public function handle_dismiss_ajax(): void {
		check_ajax_referer( self::DISMISS_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		update_user_meta( get_current_user_id(), self::NOTICE_META, time() );
		wp_send_json_success();
	}

	/**
	 * Plugin list action links.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function plugin_action_links( $links ): array {
		$links = (array) $links;
		$extra = array();
		if ( current_user_can( 'manage_options' ) ) {
			$extra['settings'] = sprintf( '<a href="%s">%s</a>', esc_url( self::url( '/settings' ) ), esc_html__( 'Settings', 'video-block-for-cloudflare' ) );
		}
		if ( current_user_can( 'upload_files' ) ) {
			$extra['library'] = sprintf( '<a href="%s">%s</a>', esc_url( self::url( '/library' ) ), esc_html__( 'Library', 'video-block-for-cloudflare' ) );
		}
		return array_merge( $extra, $links );
	}

	/**
	 * Whether an attachment is a local video that can be promoted.
	 *
	 * @param \WP_Post $post Attachment.
	 * @return bool
	 */
	private static function is_promotable( $post ): bool {
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			return false;
		}
		if ( VBFC_MIME_TYPE === $post->post_mime_type || 0 !== strpos( (string) $post->post_mime_type, 'video/' ) ) {
			return false;
		}
		$uid = class_exists( Attachment::class ) ? Attachment::get_uid( (int) $post->ID ) : Utils::sanitize_uid( get_post_meta( $post->ID, '_vbfc_uid', true ) );
		return '' === $uid;
	}

	/**
	 * Media list row actions.
	 *
	 * @param array    $actions Actions.
	 * @param \WP_Post $post    Attachment.
	 * @return array
	 */
	public function media_row_actions( $actions, $post ): array {
		$actions = (array) $actions;
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}

		$uid = class_exists( Attachment::class ) ? Attachment::get_uid( (int) $post->ID ) : '';
		if ( '' !== $uid ) {
			$actions['vbfc_edit'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( self::url( '/video/' . (int) $post->ID ) ),
				esc_html__( 'Edit in Cloudflare Stream', 'video-block-for-cloudflare' )
			);
			return $actions;
		}

		if ( self::is_promotable( $post ) && Status::has_credentials() ) {
			$url                     = wp_nonce_url(
				add_query_arg(
					array(
						'action' => self::PROMOTE_ACTION,
						'id'     => (int) $post->ID,
					),
					admin_url( 'admin-post.php' )
				),
				self::PROMOTE_ACTION . '_' . (int) $post->ID
			);
			$actions['vbfc_promote'] = sprintf(
				'<a href="%s" aria-label="%s">%s</a>',
				esc_url( $url ),
				/* translators: %s: attachment title. */
				esc_attr( sprintf( __( 'Upload &#8220;%s&#8221; to Cloudflare Stream', 'video-block-for-cloudflare' ), _draft_or_post_title( $post ) ) ),
				esc_html__( 'Upload to Cloudflare Stream', 'video-block-for-cloudflare' )
			);
		}

		return $actions;
	}

	/**
	 * Handler for admin-post.php?action=vbfc_promote.
	 *
	 * @return void
	 */
	public function handle_promote(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified right below with the id-specific action.
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		check_admin_referer( self::PROMOTE_ACTION . '_' . $id );

		if ( ! $id || ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to upload this video.', 'video-block-for-cloudflare' ), '', array( 'response' => 403 ) );
		}

		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			wp_die( esc_html__( 'Video not found.', 'video-block-for-cloudflare' ), '', array( 'response' => 404 ) );
		}

		if ( ! Status::has_credentials() ) {
			self::flash( 'error', __( 'Cloudflare Stream is not configured yet.', 'video-block-for-cloudflare' ) );
		} elseif ( ! class_exists( Uploader::class ) ) {
			self::flash( 'error', __( 'The Cloudflare Stream uploader is not available.', 'video-block-for-cloudflare' ) );
		} else {
			$result = Uploader::promote( $id );
			if ( is_wp_error( $result ) ) {
				self::flash(
					'error',
					sprintf(
						/* translators: 1: attachment title, 2: error message. */
						__( '&#8220;%1$s&#8221; could not be uploaded to Cloudflare Stream: %2$s', 'video-block-for-cloudflare' ),
						get_the_title( $post ),
						$result->get_error_message()
					)
				);
			} else {
				self::flash(
					'success',
					sprintf(
						/* translators: %s: attachment title. */
						__( '&#8220;%s&#8221; was sent to Cloudflare Stream. It will be ready to stream once processing finishes.', 'video-block-for-cloudflare' ),
						get_the_title( $post )
					),
					self::url( '/video/' . $id )
				);
			}
		}

		$redirect = wp_get_referer();
		wp_safe_redirect( $redirect ? $redirect : admin_url( 'upload.php?mode=list' ) );
		exit;
	}

	/**
	 * Media list bulk actions.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public function bulk_actions( $actions ): array {
		$actions = (array) $actions;
		if ( current_user_can( 'upload_files' ) && Status::has_credentials() ) {
			$actions[ self::BULK_ACTION ] = __( 'Upload to Cloudflare Stream', 'video-block-for-cloudflare' );
		}
		return $actions;
	}

	/**
	 * Queue bulk promotions in the background (vbfc_promote_attachment cron).
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Action.
	 * @param array  $ids      Attachment IDs.
	 * @return string
	 */
	public function handle_bulk_actions( $redirect, $action, $ids ) {
		if ( self::BULK_ACTION !== $action ) {
			return $redirect;
		}
		if ( ! current_user_can( 'upload_files' ) || ! Status::has_credentials() ) {
			return $redirect;
		}

		$queued = 0;
		$delay  = 0;
		foreach ( (array) $ids as $id ) {
			$id = absint( $id );
			if ( ! $id || ! current_user_can( 'edit_post', $id ) || ! self::is_promotable( get_post( $id ) ) ) {
				continue;
			}
			if ( ! wp_next_scheduled( 'vbfc_promote_attachment', array( $id ) ) ) {
				wp_schedule_single_event( time() + $delay, 'vbfc_promote_attachment', array( $id ) );
				$delay += 5;
			}
			++$queued;
		}

		if ( $queued ) {
			self::flash(
				'success',
				sprintf(
					/* translators: %d: number of videos. */
					_n( '%d video was queued for upload to Cloudflare Stream.', '%d videos were queued for upload to Cloudflare Stream.', $queued, 'video-block-for-cloudflare' ),
					$queued
				)
			);
		} else {
			self::flash( 'warning', __( 'None of the selected items are local videos that can be uploaded to Cloudflare Stream.', 'video-block-for-cloudflare' ) );
		}

		return $redirect;
	}

	/**
	 * Store a one-shot admin notice for the current user.
	 *
	 * @param string $type    success|error|warning|info.
	 * @param string $message Message (plain text).
	 * @param string $link    Optional link.
	 * @return void
	 */
	private static function flash( string $type, string $message, string $link = '' ): void {
		set_transient(
			self::FLASH_TRANSIENT . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
				'link'    => $link,
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * Print and clear the one-shot notice.
	 *
	 * @return void
	 */
	public function flash_notice(): void {
		$key   = self::FLASH_TRANSIENT . get_current_user_id();
		$flash = get_transient( $key );
		if ( ! is_array( $flash ) || empty( $flash['message'] ) ) {
			return;
		}
		delete_transient( $key );

		$type = in_array( $flash['type'] ?? '', array( 'success', 'error', 'warning', 'info' ), true ) ? $flash['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( (string) $flash['message'] );
		if ( ! empty( $flash['link'] ) ) {
			echo ' <a href="' . esc_url( (string) $flash['link'] ) . '">' . esc_html__( 'View details', 'video-block-for-cloudflare' ) . '</a>';
		}
		echo '</p></div>';
	}
}
