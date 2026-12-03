<?php
/**
 * REST: caption management (Cloudflare captions API proxy) and public
 * WebVTT endpoints for captions and chapters.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare\Rest;

use VideoBlockForCloudflare\Access_Control;
use VideoBlockForCloudflare\Api\Api_Exception;
use VideoBlockForCloudflare\Attachment;
use VideoBlockForCloudflare\Attachment_Sync;
use VideoBlockForCloudflare\Chapters;
use VideoBlockForCloudflare\Plugin;
use VideoBlockForCloudflare\Status;
use VideoBlockForCloudflare\Utils;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Caption and chapter routes.
 */
final class Captions_Controller {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	const NAMESPACE = 'vbfc/v1';

	/**
	 * Language parameter pattern.
	 *
	 * @var string
	 */
	const LANG_PATTERN = '[A-Za-z0-9-]+';

	/**
	 * Max caption file size (Cloudflare limit).
	 *
	 * @var int
	 */
	const MAX_CAPTION_BYTES = 10485760;

	/**
	 * Response header marking a raw text response.
	 *
	 * @var string
	 */
	const RAW_HEADER = 'X-VBFC-Raw';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_raw' ), 10, 2 );
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$id_arg   = array(
			'type'     => 'integer',
			'minimum'  => 1,
			'required' => true,
		);
		$lang_arg = array(
			'type'     => 'string',
			'pattern'  => '^' . self::LANG_PATTERN . '$',
			'required' => true,
		);

		register_rest_route(
			self::NAMESPACE,
			'/videos/(?P<id>\d+)/captions',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_items' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array( 'id' => $id_arg ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/videos/(?P<id>\d+)/captions/(?P<lang>' . self::LANG_PATTERN . ')',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'   => $id_arg,
						'lang' => $lang_arg,
						'vtt'  => array( 'type' => 'string' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'   => $id_arg,
						'lang' => $lang_arg,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/videos/(?P<id>\d+)/captions/(?P<lang>' . self::LANG_PATTERN . ')/generate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'generate' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'   => $id_arg,
						'lang' => $lang_arg,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/captions/(?P<uid>[a-f0-9]{32})/(?P<lang>' . self::LANG_PATTERN . ')\.vtt',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'serve_caption' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array(
						'post_id' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/chapters/(?P<uid>[a-f0-9]{32})\.vtt',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'serve_chapters' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array(
						'post_id' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
			)
		);
	}

	/**
	 * Permission: edit_post on the attachment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function can_edit( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			return new WP_Error( 'vbfc_not_found', __( 'Video not found.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}
		return current_user_can( 'edit_post', $id );
	}

	/**
	 * Permission for the public VTT routes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function can_view( WP_REST_Request $request ) {
		$uid = Utils::sanitize_uid( (string) $request['uid'] );
		if ( '' === $uid || ! Attachment::find_by_uid( $uid ) ) {
			// Never act as an open proxy for videos this site does not know about.
			return new WP_Error( 'vbfc_not_found', __( 'Video not found.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}
		if ( ! Access_Control::is_uid_private( $uid ) ) {
			return true;
		}
		if ( Access_Control::can_view_uid( $uid, (int) $request['post_id'] ) ) {
			return true;
		}
		return new WP_Error( 'vbfc_forbidden', __( 'You are not allowed to view this video.', 'video-block-for-cloudflare' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Common pre-checks for management routes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error [id, uid, lang]
	 */
	private function context( WP_REST_Request $request ) {
		$error = Videos_Controller::require_credentials();
		if ( $error ) {
			return $error;
		}
		$id  = (int) $request['id'];
		$uid = Attachment::get_uid( $id );
		if ( '' === $uid ) {
			return new WP_Error( 'vbfc_not_stream_video', __( 'This attachment is not on Cloudflare Stream.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}
		$lang = isset( $request['lang'] ) ? self::sanitize_lang( (string) $request['lang'] ) : '';
		if ( isset( $request['lang'] ) && '' === $lang ) {
			return new WP_Error( 'vbfc_invalid_language', __( 'Invalid language code.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}
		return array( $id, $uid, $lang );
	}

	/**
	 * Sanitize a BCP-47 language tag.
	 *
	 * @param string $lang Language.
	 * @return string
	 */
	public static function sanitize_lang( string $lang ): string {
		$lang = trim( $lang );
		if ( strlen( $lang ) > 35 || ! preg_match( '/^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$/', $lang ) ) {
			return '';
		}
		return $lang;
	}

	/**
	 * Captions list with public VTT URLs.
	 *
	 * @param string $uid      UID.
	 * @param array  $captions Normalised captions.
	 * @return array
	 */
	private function with_src( string $uid, array $captions ): array {
		foreach ( $captions as &$caption ) {
			$caption['src'] = rest_url( sprintf( '%s/captions/%s/%s.vtt', self::NAMESPACE, $uid, rawurlencode( $caption['language'] ) ) );
		}
		return $captions;
	}

	/**
	 * Clear the cached VTT for a uid/lang.
	 *
	 * @param string $uid  UID.
	 * @param string $lang Language.
	 * @return void
	 */
	private static function clear_vtt_cache( string $uid, string $lang ): void {
		delete_transient( self::vtt_cache_key( $uid, $lang ) );
	}

	/**
	 * Transient key for cached caption VTT.
	 *
	 * @param string $uid  UID.
	 * @param string $lang Language.
	 * @return string
	 */
	private static function vtt_cache_key( string $uid, string $lang ): string {
		return 'vbfc_vtt_' . md5( $uid . '|' . strtolower( $lang ) );
	}

	/**
	 * GET /videos/{id}/captions.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_items( WP_REST_Request $request ) {
		$ctx = $this->context( $request );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		list( $id, $uid ) = $ctx;

		try {
			$captions = Attachment_Sync::refresh_captions( $id );
		} catch ( Api_Exception $e ) {
			return $e->to_wp_error();
		}
		return rest_ensure_response( $this->with_src( $uid, $captions ) );
	}

	/**
	 * POST /videos/{id}/captions/{lang} — upload VTT/SRT.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 * @throws Api_Exception Re-thrown internally and converted to WP_Error.
	 */
	public function upload( WP_REST_Request $request ) {
		$ctx = $this->context( $request );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		list( $id, $uid, $lang ) = $ctx;

		$text     = null;
		$filename = '';
		$files    = $request->get_file_params();
		if ( ! empty( $files['file'] ) && is_array( $files['file'] ) ) {
			$file = $files['file'];
			if ( ! empty( $file['error'] ) ) {
				return new WP_Error( 'vbfc_caption_upload', __( 'The caption file could not be uploaded.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
			}
			$tmp = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
			/**
			 * Whether to trust a caption temp file that was not uploaded via HTTP POST
			 * (only internal requests, e.g. tests, set file params programmatically).
			 *
			 * @param bool  $trust Default: true only in the WordPress test suite.
			 * @param array $file  File params.
			 */
			$trust = (bool) apply_filters( 'vbfc_trust_caption_tmp_file', defined( 'WP_TESTS_DOMAIN' ) || ( defined( 'VBFC_TESTING' ) && VBFC_TESTING ), $file );
			if ( '' === $tmp || ! is_readable( $tmp ) || ( ! is_uploaded_file( $tmp ) && ! $trust ) ) {
				return new WP_Error( 'vbfc_caption_upload', __( 'The caption file could not be read.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
			}
			if ( (int) ( $file['size'] ?? filesize( $file['tmp_name'] ) ) > self::MAX_CAPTION_BYTES ) {
				return new WP_Error( 'vbfc_caption_too_large', __( 'Caption files must be smaller than 10 MB.', 'video-block-for-cloudflare' ), array( 'status' => 413 ) );
			}
			$filename = isset( $file['name'] ) ? sanitize_file_name( (string) $file['name'] ) : '';
			$ext      = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
			if ( '' !== $ext && ! in_array( $ext, array( 'vtt', 'srt', 'txt' ), true ) ) {
				return new WP_Error( 'vbfc_caption_type', __( 'Captions must be WebVTT (.vtt) or SubRip (.srt) files.', 'video-block-for-cloudflare' ), array( 'status' => 415 ) );
			}
			$text = file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		} elseif ( null !== $request['vtt'] ) {
			$text = (string) $request['vtt'];
			if ( strlen( $text ) > self::MAX_CAPTION_BYTES ) {
				return new WP_Error( 'vbfc_caption_too_large', __( 'Caption files must be smaller than 10 MB.', 'video-block-for-cloudflare' ), array( 'status' => 413 ) );
			}
		}

		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return new WP_Error( 'vbfc_caption_missing', __( 'No caption file was provided.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}

		$text   = self::normalize_text( $text );
		$is_srt = 'srt' === strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) ) || self::looks_like_srt( $text );
		$vtt    = $is_srt ? self::srt_to_vtt( $text ) : $text;

		if ( ! self::is_valid_vtt( $vtt ) ) {
			return new WP_Error( 'vbfc_caption_invalid', __( 'The caption file is not valid WebVTT or SubRip.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}

		$client = Plugin::instance()->client();
		try {
			// One caption per language: remove an existing (e.g. auto-generated) track first.
			$existing = get_post_meta( $id, '_vbfc_captions', true );
			foreach ( is_array( $existing ) ? $existing : array() as $caption ) {
				if ( isset( $caption['language'] ) && strtolower( $caption['language'] ) === strtolower( $lang ) ) {
					try {
						$client->delete_caption( $uid, $caption['language'] );
					} catch ( Api_Exception $e ) {
						if ( 404 !== $e->get_status() ) {
							throw $e;
						}
					}
					break;
				}
			}

			$client->upload_caption( $uid, $lang, $vtt );
			self::clear_vtt_cache( $uid, $lang );
			$captions = Attachment_Sync::refresh_captions( $id );
		} catch ( Api_Exception $e ) {
			return $e->to_wp_error();
		}

		return rest_ensure_response( $this->with_src( $uid, $captions ) );
	}

	/**
	 * POST /videos/{id}/captions/{lang}/generate.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function generate( WP_REST_Request $request ) {
		$ctx = $this->context( $request );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		list( $id, $uid, $lang ) = $ctx;

		if ( ! get_post_meta( $id, '_vbfc_ready', true ) ) {
			return new WP_Error( 'vbfc_not_ready', __( 'Captions can be generated once the video has finished processing.', 'video-block-for-cloudflare' ), array( 'status' => 409 ) );
		}
		$base = strtolower( substr( $lang, 0, 2 ) );
		if ( ! in_array( $base, Attachment_Sync::GENERATABLE_LANGUAGES, true ) ) {
			return new WP_Error( 'vbfc_caption_language', __( 'Cloudflare cannot generate captions in this language.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}

		try {
			Plugin::instance()->client()->generate_caption( $uid, $base );
			self::clear_vtt_cache( $uid, $base );
			$captions = Attachment_Sync::refresh_captions( $id );
		} catch ( Api_Exception $e ) {
			return $e->to_wp_error();
		}

		return rest_ensure_response( $this->with_src( $uid, $captions ) );
	}

	/**
	 * DELETE /videos/{id}/captions/{lang}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete( WP_REST_Request $request ) {
		$ctx = $this->context( $request );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		list( $id, $uid, $lang ) = $ctx;

		try {
			Plugin::instance()->client()->delete_caption( $uid, $lang );
		} catch ( Api_Exception $e ) {
			if ( 404 !== $e->get_status() ) {
				return $e->to_wp_error();
			}
		}
		self::clear_vtt_cache( $uid, $lang );

		try {
			$captions = Attachment_Sync::refresh_captions( $id );
		} catch ( Api_Exception $e ) {
			$captions = array_values(
				array_filter(
					(array) get_post_meta( $id, '_vbfc_captions', true ),
					static function ( $c ) use ( $lang ) {
						return is_array( $c ) && isset( $c['language'] ) && strtolower( $c['language'] ) !== strtolower( $lang );
					}
				)
			);
			update_post_meta( $id, '_vbfc_captions', $captions );
		}

		return rest_ensure_response( $this->with_src( $uid, $captions ) );
	}

	/**
	 * GET /captions/{uid}/{lang}.vtt.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function serve_caption( WP_REST_Request $request ) {
		$uid  = Utils::sanitize_uid( (string) $request['uid'] );
		$lang = self::sanitize_lang( (string) $request['lang'] );
		if ( '' === $lang ) {
			return new WP_Error( 'vbfc_invalid_language', __( 'Invalid language code.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}

		$not_found = new WP_Error( 'vbfc_not_found', __( 'Captions not available yet.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );

		// Only languages the library knows about reach the Cloudflare API: this
		// route is public, and every distinct language would otherwise cost an
		// authenticated API request.
		$id = Attachment::find_by_uid( $uid );
		if ( ! $id || ! self::has_ready_caption( $id, $lang ) ) {
			return $not_found;
		}

		$key = self::vtt_cache_key( $uid, $lang );
		$vtt = get_transient( $key );
		if ( '' === $vtt ) {
			// Recent failure, cached briefly.
			return $not_found;
		}
		if ( false === $vtt ) {
			if ( ! Status::has_credentials() ) {
				return new WP_Error( 'vbfc_not_configured', __( 'Cloudflare Stream is not configured.', 'video-block-for-cloudflare' ), array( 'status' => 503 ) );
			}
			$wait = self::rate_limit();
			if ( $wait > 0 ) {
				$response = new WP_REST_Response(
					array(
						'code'    => 'vbfc_rate_limited',
						'message' => __( 'Too many requests. Please try again shortly.', 'video-block-for-cloudflare' ),
						'data'    => array( 'status' => 429 ),
					),
					429
				);
				$response->header( 'Retry-After', (string) $wait );
				return $response;
			}
			try {
				$vtt = Plugin::instance()->client()->get_caption_vtt( $uid, $lang );
			} catch ( Api_Exception $e ) {
				set_transient( $key, '', 5 * MINUTE_IN_SECONDS );
				return $e->to_wp_error();
			}
			$vtt = self::normalize_text( (string) $vtt );
			if ( ! self::is_valid_vtt( $vtt ) ) {
				set_transient( $key, '', 5 * MINUTE_IN_SECONDS );
				return $not_found;
			}
			set_transient( $key, $vtt, 12 * HOUR_IN_SECONDS );
		}

		return $this->raw_response( (string) $vtt, Access_Control::is_uid_private( $uid ) );
	}

	/**
	 * Whether the attachment's cached captions list has a ready track for a language.
	 *
	 * @param int    $id   Attachment id.
	 * @param string $lang Language.
	 * @return bool
	 */
	private static function has_ready_caption( int $id, string $lang ): bool {
		$captions = get_post_meta( $id, '_vbfc_captions', true );
		foreach ( is_array( $captions ) ? $captions : array() as $caption ) {
			if ( ! is_array( $caption ) || ! isset( $caption['language'] ) || 0 !== strcasecmp( (string) $caption['language'], $lang ) ) {
				continue;
			}
			$status = isset( $caption['status'] ) ? (string) $caption['status'] : 'ready';
			return '' === $status || 'ready' === $status;
		}
		return false;
	}

	/**
	 * Per-IP limit for requests that reach the Cloudflare API (cache misses).
	 *
	 * @return int Seconds to wait (0 = allowed).
	 */
	private static function rate_limit(): int {
		if ( current_user_can( 'upload_files' ) ) {
			return 0;
		}
		/**
		 * Filters the number of uncached caption requests allowed per IP per minute.
		 *
		 * @param int $limit Default 30.
		 */
		$limit = (int) apply_filters( 'vbfc_caption_rate_limit', 30 );
		if ( $limit <= 0 ) {
			return 0;
		}
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/** This filter is documented in includes/rest/class-token-controller.php */
		$ip = (string) apply_filters( 'vbfc_client_ip', $ip );

		$key   = 'vbfc_rlc_' . md5( $ip );
		$now   = time();
		$entry = get_transient( $key );
		if ( ! is_array( $entry ) || ! isset( $entry['start'], $entry['count'] ) || ( $now - (int) $entry['start'] ) >= MINUTE_IN_SECONDS ) {
			$entry = array(
				'start' => $now,
				'count' => 0,
			);
		}
		if ( (int) $entry['count'] >= $limit ) {
			return max( 1, MINUTE_IN_SECONDS - ( $now - (int) $entry['start'] ) );
		}
		++$entry['count'];
		set_transient( $key, $entry, MINUTE_IN_SECONDS );
		return 0;
	}

	/**
	 * GET /chapters/{uid}.vtt.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function serve_chapters( WP_REST_Request $request ) {
		$uid = Utils::sanitize_uid( (string) $request['uid'] );
		$id  = Attachment::find_by_uid( $uid );
		$vtt = $id ? (string) get_post_meta( $id, '_vbfc_chapters_vtt', true ) : '';
		if ( $id && '' === trim( $vtt ) && class_exists( Chapters::class ) && '' !== trim( (string) get_post_field( 'post_content', $id ) ) ) {
			// Lazily (re)build chapters for videos described before chapters were tracked.
			Chapters::update_for_attachment( $id );
			$vtt = (string) get_post_meta( $id, '_vbfc_chapters_vtt', true );
		}
		if ( '' === trim( $vtt ) ) {
			return new WP_Error( 'vbfc_not_found', __( 'This video has no chapters.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}
		return $this->raw_response( $vtt, Access_Control::is_uid_private( $uid ) );
	}

	/**
	 * Build a raw text/vtt response.
	 *
	 * @param string $body    VTT body.
	 * @param bool   $is_private Whether the video is private.
	 * @return WP_REST_Response
	 */
	private function raw_response( string $body, bool $is_private ): WP_REST_Response {
		$response = new WP_REST_Response( $body, 200 );
		$response->header( 'Content-Type', 'text/vtt; charset=utf-8' );
		$response->header( self::RAW_HEADER, '1' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		if ( $is_private ) {
			$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		} else {
			$response->header( 'Cache-Control', 'public, max-age=3600' );
			$response->header( 'Access-Control-Allow-Origin', '*' );
		}
		return $response;
	}

	/**
	 * Echo raw (non-JSON) responses produced by this controller.
	 *
	 * @param bool             $served Whether already served.
	 * @param WP_HTTP_Response $result Result.
	 * @return bool
	 */
	public function serve_raw( $served, $result ) {
		if ( $served || ! $result instanceof WP_HTTP_Response ) {
			return $served;
		}
		$headers = $result->get_headers();
		if ( empty( $headers[ self::RAW_HEADER ] ) || ! is_string( $result->get_data() ) ) {
			return $served;
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/vtt; charset=utf-8' );
			header_remove( self::RAW_HEADER );
		}
		echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw text/vtt body.
		return true;
	}

	/**
	 * Normalise encoding, BOM and line endings.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function normalize_text( string $text ): string {
		if ( 0 === strpos( $text, "\xEF\xBB\xBF" ) ) {
			$text = substr( $text, 3 );
		} elseif ( 0 === strpos( $text, "\xFF\xFE" ) || 0 === strpos( $text, "\xFE\xFF" ) ) {
			if ( function_exists( 'mb_convert_encoding' ) ) {
				$text = mb_convert_encoding( substr( $text, 2 ), 'UTF-8', 0 === strpos( $text, "\xFF\xFE" ) ? 'UTF-16LE' : 'UTF-16BE' );
			}
		}
		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $text, 'UTF-8' ) && function_exists( 'mb_convert_encoding' ) ) {
			$text = mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' );
		}
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		return $text;
	}

	/**
	 * Whether text looks like SubRip.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public static function looks_like_srt( string $text ): bool {
		if ( 0 === strpos( ltrim( $text ), 'WEBVTT' ) ) {
			return false;
		}
		return (bool) preg_match( '/\d{1,2}:\d{2}:\d{2}[,.]\d{1,3}\s*-->\s*\d{1,2}:\d{2}:\d{2}[,.]\d{1,3}/', $text );
	}

	/**
	 * Minimal WebVTT validation.
	 *
	 * @param string $vtt Text.
	 * @return bool
	 */
	public static function is_valid_vtt( string $vtt ): bool {
		if ( ! preg_match( '/^WEBVTT(?:[ \t][^\n]*)?(?:\n|$)/', $vtt ) ) {
			return false;
		}
		return (bool) preg_match( '/(?:\d+:)?\d{2}:\d{2}\.\d{3}\s+-->\s+(?:\d+:)?\d{2}:\d{2}\.\d{3}/', $vtt ) || '' === trim( substr( $vtt, 6 ) );
	}

	/**
	 * Convert SubRip (.srt) text to WebVTT.
	 *
	 * @param string $srt SRT text.
	 * @return string
	 */
	public static function srt_to_vtt( string $srt ): string {
		$srt    = trim( self::normalize_text( $srt ) );
		$blocks = preg_split( '/\n{2,}/', $srt );
		$cues   = array();

		foreach ( (array) $blocks as $block ) {
			$lines = explode( "\n", trim( $block ) );
			if ( ! $lines || '' === $lines[0] ) {
				continue;
			}

			// Optional numeric cue index.
			$identifier = '';
			if ( preg_match( '/^\d+$/', trim( $lines[0] ) ) && isset( $lines[1] ) && false !== strpos( $lines[1], '-->' ) ) {
				$identifier = trim( array_shift( $lines ) );
			}

			$timing = array_shift( $lines );
			if ( null === $timing || ! preg_match( '/^\s*(\d{1,2}):(\d{1,2}):(\d{1,2})[,.](\d{1,3})\s*-->\s*(\d{1,2}):(\d{1,2}):(\d{1,2})[,.](\d{1,3})(.*)$/', $timing, $m ) ) {
				continue;
			}

			$start = sprintf( '%02d:%02d:%02d.%03d', $m[1], $m[2], $m[3], (int) str_pad( $m[4], 3, '0' ) );
			$end   = sprintf( '%02d:%02d:%02d.%03d', $m[5], $m[6], $m[7], (int) str_pad( $m[8], 3, '0' ) );

			// SRT position hints (X1:… Y1:…) have no WebVTT equivalent; drop them.
			$text = array();
			foreach ( $lines as $line ) {
				// Strip ASS-style override tags like {\an8}; keep <i>, <b>, <u> which WebVTT supports.
				$line = preg_replace( '/\{\\\\[^}]*\}/', '', $line );
				$line = preg_replace( '#</?font[^>]*>#i', '', $line );
				// "-->" is not allowed inside cue text.
				$line   = str_replace( '-->', '→', $line );
				$text[] = $line;
			}
			$text = trim( implode( "\n", $text ) );
			if ( '' === $text ) {
				continue;
			}

			$cue    = ( '' !== $identifier ? $identifier . "\n" : '' ) . $start . ' --> ' . $end . "\n" . $text;
			$cues[] = $cue;
		}

		return "WEBVTT\n\n" . implode( "\n\n", $cues ) . "\n";
	}
}
