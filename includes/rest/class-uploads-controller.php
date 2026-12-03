<?php
/**
 * REST: browser upload endpoints (direct creator URL and tus creation proxy).
 *
 * The browser never sees the API token: WordPress asks Cloudflare for a
 * one-time upload URL and the browser sends the bytes straight to Stream.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare\Rest;

use VideoBlockForCloudflare\Api\Api_Exception;
use VideoBlockForCloudflare\Attachment;
use VideoBlockForCloudflare\Attachment_Sync;
use VideoBlockForCloudflare\Plugin;
use VideoBlockForCloudflare\Privacy;
use VideoBlockForCloudflare\Uploader;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `vbfc/v1/uploads*` routes.
 */
final class Uploads_Controller {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	const NAMESPACE = 'vbfc/v1';

	/**
	 * Tus creation route.
	 *
	 * @var string
	 */
	const TUS_ROUTE = '/vbfc/v1/uploads/tus';

	/**
	 * Max Stream file size (30 GB).
	 *
	 * @var int
	 */
	const MAX_FILE_BYTES = 32212254720;

	/**
	 * Headers exposed to the browser on the tus creation response.
	 *
	 * @var string[]
	 */
	const EXPOSE_HEADERS = array( 'Location', 'Stream-Media-Id', 'X-VBFC-Attachment-Id', 'Tus-Resumable' );

	/**
	 * Request headers tus-js-client sends to the creation endpoint.
	 *
	 * @var string[]
	 */
	const TUS_REQUEST_HEADERS = array( 'Tus-Resumable', 'Upload-Length', 'Upload-Metadata', 'Upload-Offset', 'Upload-Defer-Length', 'Upload-Creator', 'X-HTTP-Method-Override' );

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_dispatch', array( $this, 'handle_tus_options' ), 9, 3 );
		add_filter( 'rest_allowed_cors_headers', array( $this, 'allowed_cors_headers' ) );
		add_filter( 'rest_exposed_cors_headers', array( $this, 'exposed_cors_headers' ), 10, 2 );
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/uploads/direct',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'direct' ),
					'permission_callback' => array( $this, 'can_upload' ),
					'args'                => array(
						'name'     => array(
							'type'     => 'string',
							'required' => true,
						),
						'size'     => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'duration' => array(
							'description' => __( 'Video duration in seconds read by the browser; sizes the Stream storage reservation.', 'video-block-for-cloudflare' ),
							'type'        => 'number',
							'minimum'     => 0,
						),
						'privacy'  => array(
							'type' => 'integer',
							'enum' => array( Privacy::PUBLIC, Privacy::PRIVATE, Privacy::SITE_DEFAULT ),
						),
						'post_id'  => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/uploads/tus',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'tus' ),
					'permission_callback' => array( $this, 'can_upload' ),
					'args'                => array(
						'duration' => array(
							'description' => __( 'Video duration in seconds read by the browser; sizes the Stream storage reservation.', 'video-block-for-cloudflare' ),
							'type'        => 'number',
							'minimum'     => 0,
						),
						'privacy'  => array(
							'type' => 'integer',
							'enum' => array( Privacy::PUBLIC, Privacy::PRIVATE, Privacy::SITE_DEFAULT ),
						),
						'post_id'  => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					),
				),
				array(
					'methods'             => 'OPTIONS',
					'callback'            => array( $this, 'tus_options' ),
					'permission_callback' => '__return_true',
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/uploads/(?P<id>\d+)/complete',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'complete' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id' => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Permission: upload_files.
	 *
	 * @return bool
	 */
	public function can_upload() {
		return current_user_can( 'upload_files' );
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
			return new WP_Error( 'vbfc_not_found', __( 'Upload not found.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}
		return current_user_can( 'edit_post', $id );
	}

	/**
	 * Validate an optional parent post id.
	 *
	 * @param int $post_id Post id.
	 * @return int|WP_Error
	 */
	private function parent_id( int $post_id ) {
		if ( $post_id <= 0 ) {
			return 0;
		}
		if ( ! get_post( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'vbfc_forbidden', __( 'You cannot attach videos to this post.', 'video-block-for-cloudflare' ), array( 'status' => 403 ) );
		}
		return $post_id;
	}

	/**
	 * Attachment title from a file name.
	 *
	 * @param string $name File name.
	 * @return string
	 */
	private function title_from_name( string $name ): string {
		$name  = sanitize_text_field( wp_basename( $name ) );
		$title = preg_replace( '/\.[^.]+$/', '', $name );
		$title = trim( str_replace( array( '_', '-' ), ' ', (string) $title ) );
		return '' !== $title ? $title : $name;
	}

	/**
	 * POST /uploads/direct — basic direct creator upload URL.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function direct( WP_REST_Request $request ) {
		$error = Videos_Controller::require_credentials();
		if ( $error ) {
			return $error;
		}

		$size = (int) $request['size'];
		if ( $size > Uploader::MAX_BASIC_BYTES ) {
			return new WP_Error( 'vbfc_too_large', __( 'Files larger than 200 MB must use resumable uploads.', 'video-block-for-cloudflare' ), array( 'status' => 413 ) );
		}

		$parent = $this->parent_id( (int) $request['post_id'] );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}

		$name    = (string) $request['name'];
		$title   = $this->title_from_name( $name );
		$privacy = null !== $request['privacy'] ? Privacy::sanitize( $request['privacy'] ) : Privacy::SITE_DEFAULT;

		$args                       = Uploader::upload_args(
			array(
				'privacy' => $privacy,
				'name'    => $title,
			)
		);
		$args['maxDurationSeconds'] = Uploader::max_duration_for( $size, (float) $request['duration'], 'direct' );
		$args['meta']['filename']   = sanitize_file_name( wp_basename( $name ) );

		try {
			$result = Plugin::instance()->client()->create_direct_upload( $args );
		} catch ( Api_Exception $e ) {
			return $e->to_wp_error();
		}

		$uid        = isset( $result['uid'] ) ? (string) $result['uid'] : '';
		$upload_url = isset( $result['uploadURL'] ) ? (string) $result['uploadURL'] : '';
		if ( '' === $uid || '' === $upload_url ) {
			return new WP_Error( 'vbfc_upload_failed', __( 'Cloudflare Stream did not return an upload URL.', 'video-block-for-cloudflare' ), array( 'status' => 502 ) );
		}

		$id = Attachment::create_for_uid(
			$uid,
			array(),
			array(
				'title'       => $title,
				'privacy'     => $privacy,
				'post_parent' => $parent,
				'author'      => get_current_user_id(),
				'status'      => 'pendingupload',
			)
		);
		if ( ! $id ) {
			return new WP_Error( 'vbfc_attachment_failed', __( 'Could not create the media library item.', 'video-block-for-cloudflare' ), array( 'status' => 500 ) );
		}
		update_post_meta( $id, '_vbfc_require_signed', (bool) $args['requireSignedURLs'] );
		if ( $size > 0 ) {
			update_post_meta( $id, '_vbfc_size', $size );
		}

		return rest_ensure_response(
			array(
				'upload_url'    => esc_url_raw( $upload_url ),
				'uid'           => $uid,
				'attachment_id' => $id,
			)
		);
	}

	/**
	 * Answer OPTIONS on the tus endpoint ourselves (WordPress' default handler
	 * would return the route index without tus headers).
	 *
	 * @param mixed           $result  Pre-dispatch result.
	 * @param WP_REST_Server  $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function handle_tus_options( $result, $server, $request ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request ) {
			return $result;
		}
		if ( 'OPTIONS' !== $request->get_method() || untrailingslashit( $request->get_route() ) !== self::TUS_ROUTE ) {
			return $result;
		}
		return $this->tus_options();
	}

	/**
	 * OPTIONS /uploads/tus.
	 *
	 * @return WP_REST_Response
	 */
	public function tus_options() {
		$response = new WP_REST_Response( null, 204 );
		$response->header( 'Tus-Resumable', '1.0.0' );
		$response->header( 'Tus-Version', '1.0.0' );
		$response->header( 'Tus-Extension', 'creation' );
		$response->header( 'Tus-Max-Size', (string) self::MAX_FILE_BYTES );
		$response->header( 'Allow', 'POST, OPTIONS' );
		$response->header( 'Access-Control-Allow-Methods', 'POST, OPTIONS' );
		$response->header( 'Access-Control-Allow-Headers', implode( ', ', array_merge( array( 'Authorization', 'X-WP-Nonce', 'Content-Type' ), self::TUS_REQUEST_HEADERS ) ) );
		$response->header( 'Access-Control-Expose-Headers', implode( ', ', self::EXPOSE_HEADERS ) );
		$response->header( 'Access-Control-Max-Age', '86400' );
		return $response;
	}

	/**
	 * Allow tus request headers through REST CORS.
	 *
	 * @param string[] $headers Allowed headers.
	 * @return string[]
	 */
	public function allowed_cors_headers( $headers ) {
		return array_values( array_unique( array_merge( (array) $headers, self::TUS_REQUEST_HEADERS ) ) );
	}

	/**
	 * Expose tus response headers on our route.
	 *
	 * @param string[]             $headers Exposed headers.
	 * @param WP_REST_Request|null $request Request (WP 6.3+).
	 * @return string[]
	 */
	public function exposed_cors_headers( $headers, $request = null ) {
		if ( $request instanceof WP_REST_Request && 0 !== strpos( $request->get_route(), '/vbfc/v1/uploads' ) ) {
			return $headers;
		}
		return array_values( array_unique( array_merge( (array) $headers, self::EXPOSE_HEADERS ) ) );
	}

	/**
	 * Parse a tus Upload-Metadata header.
	 *
	 * @param string $header Header value.
	 * @return array<string, string|null> key => decoded value (null for flag keys).
	 */
	public static function parse_upload_metadata( string $header ): array {
		$out = array();
		foreach ( explode( ',', $header ) as $pair ) {
			$pair = trim( $pair );
			if ( '' === $pair ) {
				continue;
			}
			$parts = preg_split( '/\s+/', $pair, 2 );
			$key   = strtolower( (string) $parts[0] );
			if ( ! preg_match( '/^[a-z0-9_.-]+$/', $key ) ) {
				continue;
			}
			if ( isset( $parts[1] ) && '' !== $parts[1] ) {
				$decoded     = base64_decode( $parts[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				$out[ $key ] = false === $decoded ? null : $decoded;
			} else {
				$out[ $key ] = null;
			}
		}
		return $out;
	}

	/**
	 * Build a tus Upload-Metadata header.
	 *
	 * @param array<string, string|null> $pairs key => value (null = flag key).
	 * @return string
	 */
	public static function build_upload_metadata( array $pairs ): string {
		$parts = array();
		foreach ( $pairs as $key => $value ) {
			$parts[] = null === $value ? $key : $key . ' ' . base64_encode( (string) $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		return implode( ',', $parts );
	}

	/**
	 * POST /uploads/tus — tus creation proxy.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function tus( WP_REST_Request $request ) {
		$error = Videos_Controller::require_credentials();
		if ( $error ) {
			return $error;
		}

		$version = (string) $request->get_header( 'tus_resumable' );
		if ( '' !== $version && '1.0.0' !== $version ) {
			$response = new WP_REST_Response(
				array(
					'code'    => 'vbfc_tus_version',
					'message' => __( 'Unsupported tus version.', 'video-block-for-cloudflare' ),
				),
				412
			);
			$response->header( 'Tus-Version', '1.0.0' );
			return $response;
		}

		$length_header = (string) $request->get_header( 'upload_length' );
		if ( '' === $length_header || ! ctype_digit( $length_header ) || (int) $length_header <= 0 ) {
			return new WP_Error( 'vbfc_tus_length', __( 'A valid Upload-Length header is required.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}
		$length = (int) $length_header;
		if ( $length > self::MAX_FILE_BYTES ) {
			return new WP_Error( 'vbfc_too_large', __( 'The file exceeds the 30 GB Cloudflare Stream limit.', 'video-block-for-cloudflare' ), array( 'status' => 413 ) );
		}

		$parent = $this->parent_id( (int) $request['post_id'] );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}

		$incoming = self::parse_upload_metadata( (string) $request->get_header( 'upload_metadata' ) );
		$filename = '';
		foreach ( array( 'filename', 'name' ) as $key ) {
			if ( ! empty( $incoming[ $key ] ) ) {
				$filename = sanitize_file_name( wp_basename( (string) $incoming[ $key ] ) );
				break;
			}
		}
		$filetype = ! empty( $incoming['filetype'] ) ? sanitize_mime_type( (string) $incoming['filetype'] ) : '';
		if ( '' !== $filetype && 0 !== strpos( $filetype, 'video/' ) && 'application/mxf' !== $filetype && 'application/octet-stream' !== $filetype ) {
			return new WP_Error( 'vbfc_invalid_type', __( 'Only video files can be uploaded to Cloudflare Stream.', 'video-block-for-cloudflare' ), array( 'status' => 415 ) );
		}

		$title   = '' !== $filename ? $this->title_from_name( $filename ) : __( 'Untitled video', 'video-block-for-cloudflare' );
		$privacy = null !== $request['privacy'] ? Privacy::sanitize( $request['privacy'] ) : Privacy::SITE_DEFAULT;
		$args    = Uploader::upload_args(
			array(
				'privacy' => $privacy,
				'name'    => $title,
			)
		);

		$metadata = array(
			'name'               => $title,
			'maxdurationseconds' => (string) Uploader::max_duration_for( $length, (float) $request['duration'], 'tus' ),
		);
		if ( '' !== $filename ) {
			$metadata['filename'] = $filename;
		}
		if ( '' !== $filetype ) {
			$metadata['filetype'] = $filetype;
		}
		if ( ! empty( $args['requireSignedURLs'] ) ) {
			$metadata['requiresignedurls'] = null;
		}
		if ( ! empty( $args['allowedOrigins'] ) && is_array( $args['allowedOrigins'] ) ) {
			$metadata['allowedorigins'] = implode( ',', $args['allowedOrigins'] );
		}
		$metadata['wp_site'] = home_url();

		try {
			$result = Plugin::instance()->client()->create_tus_upload(
				$length,
				self::build_upload_metadata( $metadata ),
				array( 'Upload-Creator' => $args['creator'] )
			);
		} catch ( Api_Exception $e ) {
			return $e->to_wp_error();
		}

		$location = isset( $result['location'] ) ? (string) $result['location'] : '';
		$uid      = isset( $result['uid'] ) ? (string) $result['uid'] : '';
		if ( '' === $location || '' === $uid ) {
			return new WP_Error( 'vbfc_upload_failed', __( 'Cloudflare Stream did not return an upload location.', 'video-block-for-cloudflare' ), array( 'status' => 502 ) );
		}

		$id = Attachment::create_for_uid(
			$uid,
			array(),
			array(
				'title'       => $title,
				'privacy'     => $privacy,
				'post_parent' => $parent,
				'author'      => get_current_user_id(),
				'status'      => 'pendingupload',
			)
		);
		if ( ! $id ) {
			return new WP_Error( 'vbfc_attachment_failed', __( 'Could not create the media library item.', 'video-block-for-cloudflare' ), array( 'status' => 500 ) );
		}
		update_post_meta( $id, '_vbfc_require_signed', ! empty( $args['requireSignedURLs'] ) );
		update_post_meta( $id, '_vbfc_size', $length );

		Attachment_Sync::schedule_poll( 120 );

		$response = new WP_REST_Response(
			array(
				'uid'           => $uid,
				'attachment_id' => $id,
			),
			201
		);
		$response->header( 'Location', esc_url_raw( $location ) );
		$response->header( 'Tus-Resumable', '1.0.0' );
		$response->header( 'Access-Control-Expose-Headers', 'Location, Stream-Media-Id, X-VBFC-Attachment-Id' );
		$response->header( 'Stream-Media-Id', $uid );
		$response->header( 'X-VBFC-Attachment-Id', (string) $id );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * POST /uploads/{id}/complete.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function complete( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( '' === Attachment::get_uid( $id ) ) {
			return new WP_Error( 'vbfc_not_stream_video', __( 'This attachment is not on Cloudflare Stream.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}

		if ( 'pendingupload' === (string) get_post_meta( $id, '_vbfc_status', true ) ) {
			update_post_meta( $id, '_vbfc_status', 'queued' );
		}

		// Best effort: pick up the real state right away.
		Attachment::sync( $id );
		if ( 'pendingupload' === (string) get_post_meta( $id, '_vbfc_status', true ) ) {
			// Stream may lag a moment behind the final PATCH.
			update_post_meta( $id, '_vbfc_status', 'queued' );
		}

		if ( Attachment::is_processing( $id ) ) {
			Attachment_Sync::schedule_poll( 30 );
		}

		/**
		 * Fires when the browser reports an upload finished.
		 *
		 * @param int $id Attachment id.
		 */
		do_action( 'vbfc_upload_complete', $id );

		return rest_ensure_response( Attachment::to_rest( $id ) );
	}
}
