<?php
/**
 * Cloudflare Stream API client.
 *
 * Every Cloudflare call goes through WordPress server-side (api.cloudflare.com
 * sends no CORS headers). Replaces the WPCOM REST requests VideoPress makes
 * through the Jetpack connection.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare\Api;

use VideoBlockForCloudflare\Options;
use VideoBlockForCloudflare\Utils;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are never echoed; callers convert them to WP_Error (escaped on output).

/**
 * Thin, exception-based wrapper around the Cloudflare v4 API.
 */
class Client {

	/**
	 * Default API base URL.
	 */
	const DEFAULT_BASE = 'https://api.cloudflare.com/client/v4';

	/**
	 * Largest file accepted by a basic (non-tus) upload.
	 */
	const MAX_BASIC_UPLOAD_BYTES = 209715200;

	/**
	 * Largest caption file Cloudflare accepts.
	 */
	const MAX_CAPTION_BYTES = 10485760;

	/**
	 * Chunk constraints for tus uploads: ≥ 5 MiB, ≤ 200 MiB, multiple of 256 KiB.
	 */
	const TUS_CHUNK_MIN   = 5242880;
	const TUS_CHUNK_MAX   = 209715200;
	const TUS_CHUNK_ALIGN = 262144;

	/**
	 * Attempts per tus chunk before giving up.
	 */
	const TUS_MAX_RETRIES = 5;

	/**
	 * Top-level video fields accepted by upload / update / copy / clip endpoints.
	 */
	const VIDEO_FIELDS = array(
		'meta',
		'requireSignedURLs',
		'allowedOrigins',
		'thumbnailTimestampPct',
		'scheduledDeletion',
		'creator',
		'maxDurationSeconds',
		'uploadExpiry',
		'publicDetails',
		'watermark',
		'expiry',
		'encodingMode',
	);

	/**
	 * Account ID.
	 *
	 * @var string
	 */
	private $account_id;

	/**
	 * API token.
	 *
	 * @var string
	 */
	private $api_token;

	/**
	 * Constructor.
	 *
	 * @param string $account_id Cloudflare account ID.
	 * @param string $api_token  API token with Stream:Edit.
	 */
	public function __construct( string $account_id, string $api_token ) {
		$this->account_id = trim( $account_id );
		$this->api_token  = trim( $api_token );
	}

	/**
	 * Build a client from stored settings / constants.
	 *
	 * @return Client
	 */
	public static function from_options(): Client {
		return new self( Options::get_account_id(), Options::get_api_token() );
	}

	/**
	 * Account ID in use.
	 *
	 * @return string
	 */
	public function get_account_id(): string {
		return $this->account_id;
	}

	/**
	 * Whether both credentials are present.
	 *
	 * @return bool
	 */
	public function has_credentials(): bool {
		return '' !== $this->account_id && '' !== $this->api_token;
	}

	/**
	 * Whether this client was built for the given credentials.
	 *
	 * @param string $account_id Account ID.
	 * @param string $api_token  API token.
	 * @return bool
	 */
	public function matches( string $account_id, string $api_token ): bool {
		return hash_equals( $this->account_id, trim( $account_id ) ) && hash_equals( $this->api_token, trim( $api_token ) );
	}

	/**
	 * API base URL (filterable via `vbfc_api_base`).
	 *
	 * @return string
	 */
	public function base_url(): string {
		return untrailingslashit( (string) apply_filters( 'vbfc_api_base', self::DEFAULT_BASE ) );
	}

	/**
	 * Account-scoped base URL.
	 *
	 * @return string
	 */
	public function account_url(): string {
		return $this->base_url() . '/accounts/' . rawurlencode( $this->account_id );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Core request handling.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Perform an API request.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path relative to `/accounts/{id}` (or to the API base when `absolute`).
	 * @param array  $args {
	 *     Optional.
	 *
	 *     @type array       $query       Query parameters.
	 *     @type array|null  $body        JSON body.
	 *     @type array       $headers     Extra headers.
	 *     @type string|null $raw_body    Raw body (caller sets Content-Type).
	 *     @type bool        $raw         Return the full decoded envelope instead of `result`.
	 *     @type bool        $expect_json Decode JSON (false → return body string).
	 *     @type bool        $absolute    Path is relative to the API base, not the account.
	 *     @type int         $timeout     Override timeout (seconds).
	 * }
	 * @return mixed `result` member (array), envelope, or string body.
	 * @throws Api_Exception On transport or API failure.
	 */
	public function request( string $method, string $path, array $args = array() ) {
		$args = array_merge(
			array(
				'query'       => array(),
				'body'        => null,
				'headers'     => array(),
				'raw_body'    => null,
				'raw'         => false,
				'expect_json' => true,
				'absolute'    => false,
				'timeout'     => null,
			),
			$args
		);

		if ( '' === $this->api_token ) {
			throw new Api_Exception( __( 'Cloudflare API token is not configured.', 'video-block-for-cloudflare' ), 401 );
		}
		if ( ! $args['absolute'] && '' === $this->account_id ) {
			throw new Api_Exception( __( 'Cloudflare account ID is not configured.', 'video-block-for-cloudflare' ), 400 );
		}

		$url = $args['absolute'] ? $this->base_url() : $this->account_url();
		$url = $this->append_query( $url . '/' . ltrim( $path, '/' ), (array) $args['query'] );

		$headers = array(
			'Authorization' => 'Bearer ' . $this->api_token,
			'Accept'        => 'application/json',
		);

		$body = null;
		if ( null !== $args['raw_body'] ) {
			$body = (string) $args['raw_body'];
		} elseif ( null !== $args['body'] ) {
			$body = wp_json_encode( $args['body'] );
			if ( false === $body ) {
				throw new Api_Exception( __( 'Could not encode the request body.', 'video-block-for-cloudflare' ), 400 );
			}
		}

		$headers = array_merge( $headers, $this->clean_headers( (array) $args['headers'] ) );
		if ( ! $this->has_header( $headers, 'Content-Type' ) && ! $this->has_header( $headers, 'Tus-Resumable' ) ) {
			$headers['Content-Type'] = 'application/json';
		}

		$response = $this->perform( strtoupper( $method ), $url, $headers, $body, $args['timeout'] );

		return $this->handle_response( $response, (bool) $args['expect_json'], (bool) $args['raw'] );
	}

	/**
	 * Send an HTTP request.
	 *
	 * @param string      $method  Method.
	 * @param string      $url     Absolute URL.
	 * @param array       $headers Headers.
	 * @param string|null $body    Body.
	 * @param int|null    $timeout Timeout override.
	 * @return array{status:int,body:string,response:array}
	 * @throws Api_Exception On transport errors.
	 */
	protected function perform( string $method, string $url, array $headers, ?string $body = null, ?int $timeout = null ): array {
		$http_args = array(
			'method'      => $method,
			'headers'     => $headers,
			'timeout'     => null !== $timeout ? $timeout : $this->timeout(),
			'redirection' => 0,
			'user-agent'  => $this->user_agent(),
		);
		if ( null !== $body ) {
			$http_args['body'] = $body;
		}

		/**
		 * Filters HTTP arguments for Cloudflare API requests.
		 *
		 * @param array  $http_args wp_remote_request() arguments.
		 * @param string $url       Request URL.
		 */
		$http_args = apply_filters( 'vbfc_api_request_args', $http_args, $url );

		$response = wp_remote_request( $url, $http_args );

		if ( is_wp_error( $response ) ) {
			throw new Api_Exception(
				sprintf(
					/* translators: %s: transport error message. */
					__( 'Could not connect to Cloudflare: %s', 'video-block-for-cloudflare' ),
					$response->get_error_message()
				),
				0
			);
		}

		return array(
			'status'   => (int) wp_remote_retrieve_response_code( $response ),
			'body'     => (string) wp_remote_retrieve_body( $response ),
			'response' => $response,
		);
	}

	/**
	 * Turn a response into a return value or an exception.
	 *
	 * @param array $response    Response from perform().
	 * @param bool  $expect_json Decode JSON.
	 * @param bool  $raw         Return whole envelope.
	 * @return mixed
	 * @throws Api_Exception On error responses.
	 */
	protected function handle_response( array $response, bool $expect_json, bool $raw ) {
		$status = $response['status'];
		$body   = $response['body'];

		if ( ! $expect_json ) {
			if ( $status >= 200 && $status < 400 ) {
				return $body;
			}
			throw $this->exception_from_response( $response, json_decode( $body, true ) );
		}

		$decoded = '' === trim( $body ) ? array() : json_decode( $body, true );

		if ( $status >= 400 || ! is_array( $decoded ) || ( array_key_exists( 'success', $decoded ) && ! $decoded['success'] ) ) {
			if ( $status < 400 && ! is_array( $decoded ) ) {
				throw new Api_Exception( __( 'Cloudflare returned an invalid response.', 'video-block-for-cloudflare' ), $status );
			}
			throw $this->exception_from_response( $response, $decoded );
		}

		if ( $raw ) {
			return $decoded;
		}

		if ( ! array_key_exists( 'result', $decoded ) || null === $decoded['result'] ) {
			return array();
		}

		return $decoded['result'];
	}

	/**
	 * Build an exception from an error response.
	 *
	 * @param array $response Response from perform().
	 * @param mixed $decoded  Decoded body.
	 * @return Api_Exception
	 */
	protected function exception_from_response( array $response, $decoded ): Api_Exception {
		$status = (int) $response['status'];
		$errors = ( is_array( $decoded ) && isset( $decoded['errors'] ) && is_array( $decoded['errors'] ) ) ? $decoded['errors'] : array();

		$messages = array();
		foreach ( $errors as $error ) {
			if ( is_array( $error ) && ! empty( $error['message'] ) && is_string( $error['message'] ) ) {
				$messages[] = $error['message'];
			} elseif ( is_string( $error ) && '' !== $error ) {
				$messages[] = $error;
			}
		}

		$retry_after = 0;
		if ( 429 === $status ) {
			$retry_after = $this->parse_retry_after( $this->header( $response, 'retry-after' ) );
			if ( $retry_after <= 0 ) {
				$retry_after = 60;
			}
		}

		$message = ! empty( $messages ) ? implode( ' ', array_unique( $messages ) ) : $this->default_message( $status );

		return new Api_Exception( sanitize_text_field( $message ), $status, $errors, $retry_after );
	}

	/**
	 * Generic message for a status code.
	 *
	 * @param int $status HTTP status.
	 * @return string
	 */
	private function default_message( int $status ): string {
		switch ( $status ) {
			case 400:
				return __( 'Cloudflare rejected the request as invalid.', 'video-block-for-cloudflare' );
			case 401:
				return __( 'Cloudflare rejected the API token.', 'video-block-for-cloudflare' );
			case 403:
				return __( 'The Cloudflare API token does not have permission for this action.', 'video-block-for-cloudflare' );
			case 404:
				return __( 'The requested Cloudflare Stream resource was not found.', 'video-block-for-cloudflare' );
			case 413:
				return __( 'The file is too large for Cloudflare Stream.', 'video-block-for-cloudflare' );
			case 429:
				return __( 'Cloudflare is rate limiting requests. Please try again shortly.', 'video-block-for-cloudflare' );
		}
		return sprintf(
			/* translators: %d: HTTP status code. */
			__( 'Cloudflare API request failed (HTTP %d).', 'video-block-for-cloudflare' ),
			$status
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Account / token.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Verify the API token. Tries the user-token endpoint first and falls back
	 * to the account-token endpoint (account-owned tokens).
	 *
	 * @return array Token info ( id, status, expires_on, … ).
	 * @throws Api_Exception On failure.
	 */
	public function verify_token(): array {
		try {
			return (array) $this->request( 'GET', '/user/tokens/verify', array( 'absolute' => true ) );
		} catch ( Api_Exception $e ) {
			if ( '' === $this->account_id || ! in_array( $e->get_status(), array( 400, 401, 403, 404 ), true ) ) {
				throw $e;
			}
			return (array) $this->request( 'GET', '/tokens/verify' );
		}
	}

	/*
	 * ---------------------------------------------------------------------
	 * Videos.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * List videos.
	 *
	 * @param array    $q       search, status, after, before, start, end, limit, asc,
	 *                          creator, include_counts, type, video_name, id (string|array).
	 * @param int|null $timeout Optional timeout override (seconds).
	 * @return array{videos:array,total:int|null,range:int|null}
	 * @throws Api_Exception On failure.
	 */
	public function list_videos( array $q = array(), ?int $timeout = null ): array {
		$allowed = array( 'search', 'status', 'after', 'before', 'start', 'end', 'limit', 'asc', 'creator', 'include_counts', 'type', 'video_name', 'id', 'name' );
		$query   = array();

		foreach ( $q as $key => $value ) {
			if ( ! in_array( $key, $allowed, true ) || null === $value || '' === $value || array() === $value ) {
				continue;
			}
			if ( 'limit' === $key ) {
				$value = max( 1, min( 1000, (int) $value ) );
			} elseif ( 'asc' === $key || 'include_counts' === $key ) {
				$value = Utils::bool_attr( $value );
			} elseif ( is_array( $value ) ) {
				$value = implode( ',', array_map( 'strval', $value ) );
			}
			$query[ $key ] = $value;
		}

		$envelope = $this->request(
			'GET',
			'/stream',
			array(
				'query'   => $query,
				'raw'     => true,
				'timeout' => $timeout,
			)
		);

		$videos = isset( $envelope['result'] ) && is_array( $envelope['result'] ) ? array_values( $envelope['result'] ) : array();

		$total = null;
		$range = null;
		if ( isset( $envelope['total'] ) && is_numeric( $envelope['total'] ) ) {
			$total = (int) $envelope['total'];
		} elseif ( isset( $envelope['result_info']['total_count'] ) && is_numeric( $envelope['result_info']['total_count'] ) ) {
			$total = (int) $envelope['result_info']['total_count'];
		}
		if ( isset( $envelope['range'] ) && is_numeric( $envelope['range'] ) ) {
			$range = (int) $envelope['range'];
		}

		return array(
			'videos' => $videos,
			'total'  => $total,
			'range'  => $range,
		);
	}

	/**
	 * Get a video.
	 *
	 * @param string   $uid     UID.
	 * @param int|null $timeout Optional timeout override (seconds).
	 * @return array Video object.
	 * @throws Api_Exception On failure.
	 */
	public function get_video( string $uid, ?int $timeout = null ): array {
		return (array) $this->request( 'GET', '/stream/' . $this->uid( $uid ), array( 'timeout' => $timeout ) );
	}

	/**
	 * Update a video.
	 *
	 * @param string $uid    UID.
	 * @param array  $fields Fields: meta, requireSignedURLs, allowedOrigins, thumbnailTimestampPct, scheduledDeletion, creator.
	 * @return array Updated video object.
	 * @throws Api_Exception On failure.
	 */
	public function update_video( string $uid, array $fields ): array {
		$uid = $this->uid( $uid );
		if ( array_key_exists( 'meta', $fields ) && empty( $fields['meta'] ) ) {
			$fields['meta'] = new \stdClass();
		}
		return (array) $this->request( 'POST', '/stream/' . $uid, array( 'body' => (object) $fields ) );
	}

	/**
	 * Delete a video. A missing video counts as deleted.
	 *
	 * @param string $uid UID.
	 * @return bool
	 * @throws Api_Exception On failure other than 404.
	 */
	public function delete_video( string $uid ): bool {
		return $this->delete( '/stream/' . $this->uid( $uid ) );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Uploads.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Create a direct creator (basic POST) upload URL.
	 *
	 * @param array $args maxDurationSeconds, expiry, meta, creator, requireSignedURLs, allowedOrigins, thumbnailTimestampPct, scheduledDeletion, watermark, encodingMode.
	 * @return array ['uploadURL' => string, 'uid' => string, …]
	 * @throws Api_Exception On failure.
	 */
	public function create_direct_upload( array $args ): array {
		if ( ! isset( $args['maxDurationSeconds'] ) ) {
			$args['maxDurationSeconds'] = 21600;
		}
		$args['maxDurationSeconds'] = max( 1, min( 36000, (int) $args['maxDurationSeconds'] ) );

		$headers = array();
		if ( ! empty( $args['creator'] ) && is_string( $args['creator'] ) ) {
			$headers['Upload-Creator'] = $args['creator'];
		}

		$result = (array) $this->request(
			'POST',
			'/stream/direct_upload',
			array(
				'body'    => $this->normalize_video_args( $args ),
				'headers' => $headers,
			)
		);

		if ( empty( $result['uploadURL'] ) || empty( $result['uid'] ) ) {
			throw new Api_Exception( __( 'Cloudflare did not return an upload URL.', 'video-block-for-cloudflare' ), 502 );
		}

		return $result;
	}

	/**
	 * Create a direct-creator tus upload (used by the browser tus proxy).
	 *
	 * @param int    $length          Upload-Length in bytes.
	 * @param string $metadata_header Upload-Metadata header value.
	 * @param array  $extra_headers   Extra headers (e.g. Upload-Creator).
	 * @return array{location:string,uid:string}
	 * @throws Api_Exception On failure.
	 */
	public function create_tus_upload( int $length, string $metadata_header, array $extra_headers = array() ): array {
		return $this->create_tus( $length, $metadata_header, $extra_headers, true );
	}

	/**
	 * Create a tus upload.
	 *
	 * @param int    $length          Bytes.
	 * @param string $metadata_header Upload-Metadata.
	 * @param array  $extra_headers   Extra headers.
	 * @param bool   $direct_user     Use a one-time direct-creator URL.
	 * @return array{location:string,uid:string}
	 * @throws Api_Exception On failure.
	 */
	protected function create_tus( int $length, string $metadata_header, array $extra_headers, bool $direct_user ): array {
		if ( $length <= 0 ) {
			throw new Api_Exception( __( 'Upload length must be greater than zero.', 'video-block-for-cloudflare' ), 400 );
		}
		if ( '' === $this->api_token || '' === $this->account_id ) {
			throw new Api_Exception( __( 'Cloudflare credentials are not configured.', 'video-block-for-cloudflare' ), 400 );
		}

		$headers = array_merge(
			array(
				'Authorization'   => 'Bearer ' . $this->api_token,
				'Tus-Resumable'   => '1.0.0',
				'Upload-Length'   => (string) $length,
				'Upload-Metadata' => $this->clean_header_value( $metadata_header ),
			),
			$this->clean_headers( $extra_headers )
		);
		if ( '' === $headers['Upload-Metadata'] ) {
			unset( $headers['Upload-Metadata'] );
		}

		$url = $this->account_url() . '/stream';
		if ( $direct_user ) {
			$url = $this->append_query( $url, array( 'direct_user' => 'true' ) );
		}

		$response = $this->perform( 'POST', $url, $headers, null );

		if ( $response['status'] >= 400 || $response['status'] < 200 ) {
			throw $this->exception_from_response( $response, json_decode( $response['body'], true ) );
		}

		$location = $this->header( $response, 'location' );
		$uid      = Utils::sanitize_uid( $this->header( $response, 'stream-media-id' ) );

		if ( '' === $location ) {
			throw new Api_Exception( __( 'Cloudflare did not return a tus upload location.', 'video-block-for-cloudflare' ), 502 );
		}
		if ( '' === $uid && preg_match( '#/([a-f0-9]{32})(?:[/?]|$)#i', $location, $m ) ) {
			$uid = strtolower( $m[1] );
		}
		if ( '' === $uid ) {
			throw new Api_Exception( __( 'Cloudflare did not return a video ID for the upload.', 'video-block-for-cloudflare' ), 502 );
		}

		return array(
			'location' => $location,
			'uid'      => $uid,
		);
	}

	/**
	 * Import a video from a public URL.
	 *
	 * @param string $url  Publicly reachable media URL.
	 * @param array  $args meta, requireSignedURLs, allowedOrigins, thumbnailTimestampPct, creator, scheduledDeletion, watermark.
	 * @return array Video object (state `downloading`).
	 * @throws Api_Exception On failure.
	 */
	public function copy_from_url( string $url, array $args = array() ): array {
		$url = esc_url_raw( trim( $url ), array( 'http', 'https' ) );
		if ( '' === $url ) {
			throw new Api_Exception( __( 'A valid http(s) URL is required.', 'video-block-for-cloudflare' ), 400 );
		}

		$headers = array();
		if ( ! empty( $args['creator'] ) && is_string( $args['creator'] ) ) {
			$headers['Upload-Creator'] = $args['creator'];
		}

		$body        = $this->normalize_video_args( $args );
		$body['url'] = $url;

		return (array) $this->request(
			'POST',
			'/stream/copy',
			array(
				'body'    => $body,
				'headers' => $headers,
			)
		);
	}

	/**
	 * Server-side basic (multipart) upload of a local file (≤ 200 MB).
	 *
	 * Video settings are applied with a follow-up update because the basic
	 * upload endpoint only accepts the `file` field.
	 *
	 * @param string $path Local file path.
	 * @param array  $meta Either upload args (meta, requireSignedURLs, allowedOrigins, creator, …)
	 *                     or a flat meta key/value array (e.g. ['name' => 'Title']).
	 * @return array Video object.
	 * @throws Api_Exception On failure.
	 */
	public function upload_file_basic( string $path, array $meta = array() ): array {
		$size = $this->readable_file_size( $path );
		if ( $size > self::MAX_BASIC_UPLOAD_BYTES ) {
			throw new Api_Exception( __( 'Files larger than 200 MB must be uploaded with tus.', 'video-block-for-cloudflare' ), 413 );
		}

		$args     = $this->split_upload_args( $meta, basename( $path ) );
		$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $contents ) {
			throw new Api_Exception( __( 'The video file could not be read.', 'video-block-for-cloudflare' ), 400 );
		}

		$multipart = self::build_multipart(
			array(),
			array(
				'file' => array(
					'filename' => basename( $path ),
					'type'     => $this->mime_for( $path ),
					'content'  => $contents,
				),
			)
		);
		unset( $contents );

		$headers = array( 'Content-Type' => $multipart['content_type'] );
		if ( ! empty( $args['creator'] ) && is_string( $args['creator'] ) ) {
			$headers['Upload-Creator'] = $args['creator'];
		}

		$video = (array) $this->request(
			'POST',
			'/stream',
			array(
				'raw_body' => $multipart['body'],
				'headers'  => $headers,
				'timeout'  => max( 300, $this->timeout() ),
			)
		);
		unset( $multipart );

		$uid = isset( $video['uid'] ) ? Utils::sanitize_uid( $video['uid'] ) : '';
		if ( '' === $uid ) {
			throw new Api_Exception( __( 'Cloudflare did not return a video ID for the upload.', 'video-block-for-cloudflare' ), 502 );
		}

		$fields = $this->normalize_video_args( $args );
		unset( $fields['maxDurationSeconds'], $fields['expiry'], $fields['watermark'], $fields['encodingMode'] );
		if ( ! empty( $fields ) ) {
			try {
				$video = $this->update_video( $uid, $fields );
			} catch ( Api_Exception $e ) {
				// The upload succeeded; settings can be re-applied later by sync.
				$video['vbfc_update_error'] = $e->getMessage();
			}
		}

		return $video;
	}

	/**
	 * Server-side resumable (tus) upload of a local file of any size.
	 *
	 * Fires `vbfc_tus_progress` ( string $uid, int $offset, int $size ) after each chunk.
	 *
	 * @param string $path  Local file path.
	 * @param array  $meta  Upload args (see upload_file_basic()).
	 * @param int    $chunk Chunk size in bytes (normalized to tus/Cloudflare limits).
	 * @return string UID.
	 * @throws Api_Exception On failure.
	 */
	public function tus_upload_file( string $path, array $meta = array(), int $chunk = 52428800 ): string {
		$size  = $this->readable_file_size( $path );
		$args  = $this->split_upload_args( $meta, basename( $path ) );
		$chunk = self::normalize_chunk_size( $chunk );

		$extra = array();
		if ( ! empty( $args['creator'] ) && is_string( $args['creator'] ) ) {
			$extra['Upload-Creator'] = $args['creator'];
		}

		$created  = $this->create_tus( $size, self::encode_tus_metadata( self::tus_metadata_from_args( $args ) ), $extra, false );
		$location = $created['location'];
		$uid      = $created['uid'];

		if ( function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		}

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			throw new Api_Exception( __( 'The video file could not be read.', 'video-block-for-cloudflare' ), 400 );
		}

		$offset   = 0;
		$failures = 0;
		$timeout  = max( 300, $this->timeout() );

		try {
			while ( $offset < $size ) {
				if ( 0 !== fseek( $handle, $offset ) ) {
					throw new Api_Exception( __( 'The video file could not be read.', 'video-block-for-cloudflare' ), 400 );
				}
				$data = fread( $handle, (int) min( $chunk, $size - $offset ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $data || '' === $data ) {
					throw new Api_Exception( __( 'The video file could not be read.', 'video-block-for-cloudflare' ), 400 );
				}

				$headers = array_merge(
					$this->tus_auth_headers( $location ),
					array(
						'Tus-Resumable' => '1.0.0',
						'Upload-Offset' => (string) $offset,
						'Content-Type'  => 'application/offset+octet-stream',
					)
				);

				$error = null;
				try {
					$response = $this->perform( 'PATCH', $location, $headers, $data, $timeout );
					if ( $response['status'] >= 200 && $response['status'] < 300 ) {
						$new_offset = $this->header( $response, 'upload-offset' );
						$offset     = is_numeric( $new_offset ) ? (int) $new_offset : $offset + strlen( $data );
						$failures   = 0;

						/**
						 * Fires after a tus chunk was accepted.
						 *
						 * @param string $uid    UID.
						 * @param int    $offset Bytes uploaded.
						 * @param int    $size   Total bytes.
						 */
						do_action( 'vbfc_tus_progress', $uid, $offset, $size );
						continue;
					}

					$error = $this->exception_from_response( $response, json_decode( $response['body'], true ) );
					// Client errors other than offset conflicts / timeouts are fatal.
					if ( $response['status'] >= 400 && $response['status'] < 500 && ! in_array( $response['status'], array( 408, 409, 423, 429 ), true ) ) {
						throw $error;
					}
				} catch ( Api_Exception $e ) {
					if ( $e->get_status() >= 400 && $e->get_status() < 500 && ! in_array( $e->get_status(), array( 408, 409, 423, 429 ), true ) ) {
						throw $e;
					}
					$error = $e;
				}

				++$failures;
				if ( $failures > self::TUS_MAX_RETRIES ) {
					throw $error;
				}

				sleep( min( 30, (int) pow( 2, $failures - 1 ) ) );

				$server_offset = $this->tus_offset( $location );
				if ( null !== $server_offset ) {
					$offset = $server_offset;
				}
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		return $uid;
	}

	/**
	 * Ask the tus server for the current offset (HEAD).
	 *
	 * @param string $location Upload URL.
	 * @return int|null
	 */
	protected function tus_offset( string $location ): ?int {
		try {
			$response = $this->perform(
				'HEAD',
				$location,
				array_merge( $this->tus_auth_headers( $location ), array( 'Tus-Resumable' => '1.0.0' ) ),
				null
			);
		} catch ( Api_Exception $e ) {
			return null;
		}
		$offset = $this->header( $response, 'upload-offset' );
		return is_numeric( $offset ) ? (int) $offset : null;
	}

	/**
	 * Authorization header for a tus Location, only for Cloudflare-owned hosts.
	 *
	 * @param string $location URL.
	 * @return array
	 */
	private function tus_auth_headers( string $location ): array {
		$host = strtolower( (string) wp_parse_url( $location, PHP_URL_HOST ) );
		$base = strtolower( (string) wp_parse_url( $this->base_url(), PHP_URL_HOST ) );
		if ( $host === $base || preg_match( '/(^|\.)(cloudflare\.com|cloudflarestream\.com|videodelivery\.net)$/', $host ) ) {
			return array( 'Authorization' => 'Bearer ' . $this->api_token );
		}
		return array();
	}

	/**
	 * Clamp a tus chunk size to Cloudflare's limits (multiple of 256 KiB, 5–200 MiB).
	 *
	 * @param int $chunk Requested bytes.
	 * @return int
	 */
	public static function normalize_chunk_size( int $chunk ): int {
		$chunk = max( self::TUS_CHUNK_MIN, min( self::TUS_CHUNK_MAX, $chunk ) );
		$chunk = (int) ( floor( $chunk / self::TUS_CHUNK_ALIGN ) * self::TUS_CHUNK_ALIGN );
		return max( self::TUS_CHUNK_MIN, $chunk );
	}

	/**
	 * Encode tus Upload-Metadata. `true`/null values produce flag keys (no value);
	 * `false` values are skipped.
	 *
	 * @param array $pairs key => value.
	 * @return string
	 */
	public static function encode_tus_metadata( array $pairs ): string {
		$out = array();
		foreach ( $pairs as $key => $value ) {
			$key = preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) $key );
			if ( '' === $key || false === $value ) {
				continue;
			}
			if ( true === $value || null === $value ) {
				$out[] = $key;
				continue;
			}
			if ( is_array( $value ) ) {
				$value = implode( ',', array_map( 'strval', $value ) );
			}
			$out[] = $key . ' ' . base64_encode( (string) $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		return implode( ',', $out );
	}

	/**
	 * Decode a tus Upload-Metadata header. Flag keys decode to `true`.
	 * Keys are returned as sent (case preserved).
	 *
	 * @param string $header Header value.
	 * @return array key => string|true
	 */
	public static function decode_tus_metadata( string $header ): array {
		$out = array();
		foreach ( explode( ',', $header ) as $pair ) {
			$pair = trim( $pair );
			if ( '' === $pair ) {
				continue;
			}
			$bits = preg_split( '/\s+/', $pair, 2 );
			$key  = (string) $bits[0];
			if ( ! preg_match( '/^[A-Za-z0-9_.\-]+$/', $key ) ) {
				continue;
			}
			if ( ! isset( $bits[1] ) || '' === $bits[1] ) {
				$out[ $key ] = true;
				continue;
			}
			$value = base64_decode( $bits[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Map upload args to tus metadata pairs.
	 *
	 * @param array $args Upload args (normalized by split_upload_args()).
	 * @return array
	 */
	public static function tus_metadata_from_args( array $args ): array {
		$pairs = array();

		if ( isset( $args['meta'] ) && is_array( $args['meta'] ) ) {
			foreach ( $args['meta'] as $key => $value ) {
				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$pairs[ (string) $key ] = (string) $value;
				}
			}
		}
		if ( ! empty( $args['requireSignedURLs'] ) ) {
			$pairs['requiresignedurls'] = true;
		}
		if ( ! empty( $args['allowedOrigins'] ) && is_array( $args['allowedOrigins'] ) ) {
			$pairs['allowedorigins'] = implode( ',', $args['allowedOrigins'] );
		}
		if ( isset( $args['thumbnailTimestampPct'] ) && is_numeric( $args['thumbnailTimestampPct'] ) ) {
			$pairs['thumbnailtimestamppct'] = (string) max( 0, min( 1, (float) $args['thumbnailTimestampPct'] ) );
		}
		if ( ! empty( $args['scheduledDeletion'] ) && is_string( $args['scheduledDeletion'] ) ) {
			$pairs['scheduleddeletion'] = $args['scheduledDeletion'];
		}
		if ( ! empty( $args['maxDurationSeconds'] ) ) {
			$pairs['maxdurationseconds'] = (string) max( 1, min( 36000, (int) $args['maxDurationSeconds'] ) );
		}
		if ( ! empty( $args['expiry'] ) && is_string( $args['expiry'] ) ) {
			$pairs['expiry'] = $args['expiry'];
		}
		if ( ! empty( $args['watermark'] ) ) {
			$watermark = is_array( $args['watermark'] ) ? ( $args['watermark']['uid'] ?? '' ) : $args['watermark'];
			if ( is_string( $watermark ) && '' !== $watermark ) {
				$pairs['watermark'] = $watermark;
			}
		}
		if ( ! empty( $args['encodingMode'] ) && is_string( $args['encodingMode'] ) ) {
			$pairs['encodingmode'] = $args['encodingMode'];
		}

		return $pairs;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Captions.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * List captions.
	 *
	 * @param string $uid UID.
	 * @return array [ ['language','label','generated','status'], … ]
	 * @throws Api_Exception On failure.
	 */
	public function list_captions( string $uid ): array {
		$result = $this->request( 'GET', '/stream/' . $this->uid( $uid ) . '/captions' );
		return is_array( $result ) ? array_values( $result ) : array();
	}

	/**
	 * Upload or replace a WebVTT caption.
	 *
	 * @param string $uid  UID.
	 * @param string $lang BCP-47 language tag.
	 * @param string $vtt  WebVTT contents.
	 * @return array Caption object.
	 * @throws Api_Exception On failure.
	 */
	public function upload_caption( string $uid, string $lang, string $vtt ): array {
		$uid  = $this->uid( $uid );
		$lang = $this->lang( $lang );

		$vtt = preg_replace( '/^\xEF\xBB\xBF/', '', $vtt );
		if ( '' === trim( $vtt ) ) {
			throw new Api_Exception( __( 'The caption file is empty.', 'video-block-for-cloudflare' ), 400 );
		}
		if ( 0 !== strpos( ltrim( $vtt ), 'WEBVTT' ) ) {
			$vtt = "WEBVTT\n\n" . ltrim( $vtt );
		}
		if ( strlen( $vtt ) > self::MAX_CAPTION_BYTES ) {
			throw new Api_Exception( __( 'Caption files must be 10 MB or smaller.', 'video-block-for-cloudflare' ), 413 );
		}

		$multipart = self::build_multipart(
			array(),
			array(
				'file' => array(
					'filename' => $lang . '.vtt',
					'type'     => 'text/vtt',
					'content'  => $vtt,
				),
			)
		);

		return (array) $this->request(
			'PUT',
			'/stream/' . $uid . '/captions/' . rawurlencode( $lang ),
			array(
				'raw_body' => $multipart['body'],
				'headers'  => array( 'Content-Type' => $multipart['content_type'] ),
			)
		);
	}

	/**
	 * Start AI caption generation.
	 *
	 * @param string $uid  UID.
	 * @param string $lang Language.
	 * @return array Caption object (status inprogress).
	 * @throws Api_Exception On failure.
	 */
	public function generate_caption( string $uid, string $lang ): array {
		return (array) $this->request( 'POST', '/stream/' . $this->uid( $uid ) . '/captions/' . rawurlencode( $this->lang( $lang ) ) . '/generate' );
	}

	/**
	 * Delete a caption. Missing captions count as deleted.
	 *
	 * @param string $uid  UID.
	 * @param string $lang Language.
	 * @return bool
	 * @throws Api_Exception On failure other than 404.
	 */
	public function delete_caption( string $uid, string $lang ): bool {
		return $this->delete( '/stream/' . $this->uid( $uid ) . '/captions/' . rawurlencode( $this->lang( $lang ) ) );
	}

	/**
	 * Download a caption as WebVTT text.
	 *
	 * @param string $uid  UID.
	 * @param string $lang Language.
	 * @return string
	 * @throws Api_Exception On failure.
	 */
	public function get_caption_vtt( string $uid, string $lang ): string {
		return (string) $this->request(
			'GET',
			'/stream/' . $this->uid( $uid ) . '/captions/' . rawurlencode( $this->lang( $lang ) ) . '/vtt',
			array(
				'expect_json' => false,
				'headers'     => array( 'Accept' => 'text/vtt, text/plain, */*' ),
			)
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Clips, keys, tokens, webhook, downloads, usage, analytics.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Create a clip (trim) of a video. Produces a new video UID.
	 *
	 * @param string $uid   Source UID.
	 * @param float  $start Start (seconds).
	 * @param float  $end   End (seconds).
	 * @param array  $args  meta, requireSignedURLs, allowedOrigins, thumbnailTimestampPct, creator, watermark, scheduledDeletion.
	 * @return array New video object.
	 * @throws Api_Exception On failure.
	 */
	public function create_clip( string $uid, float $start, float $end, array $args = array() ): array {
		$uid       = $this->uid( $uid );
		$start_int = (int) floor( max( 0.0, $start ) );
		$end_int   = (int) ceil( $end );
		if ( $end_int <= $start_int ) {
			throw new Api_Exception( __( 'The clip end time must be after the start time.', 'video-block-for-cloudflare' ), 400 );
		}

		$body                        = $this->normalize_video_args( $args );
		$body['clippedFromVideoUID'] = $uid;
		$body['startTimeSeconds']    = $start_int;
		$body['endTimeSeconds']      = $end_int;

		return (array) $this->request( 'POST', '/stream/clip', array( 'body' => $body ) );
	}

	/**
	 * Create a signing key.
	 *
	 * @return array ['id', 'pem' (base64), 'jwk' (base64), 'created']
	 * @throws Api_Exception On failure.
	 */
	public function create_signing_key(): array {
		$result = (array) $this->request( 'POST', '/stream/keys' );
		if ( empty( $result['id'] ) || empty( $result['pem'] ) ) {
			throw new Api_Exception( __( 'Cloudflare did not return a signing key.', 'video-block-for-cloudflare' ), 502 );
		}
		return $result;
	}

	/**
	 * List signing keys.
	 *
	 * @return array [ ['id', 'created'], … ]
	 * @throws Api_Exception On failure.
	 */
	public function list_signing_keys(): array {
		$result = $this->request( 'GET', '/stream/keys' );
		return is_array( $result ) ? array_values( $result ) : array();
	}

	/**
	 * Revoke a signing key.
	 *
	 * @param string $id Key id.
	 * @return bool
	 * @throws Api_Exception On failure other than 404.
	 */
	public function delete_signing_key( string $id ): bool {
		$id = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $id );
		if ( '' === $id ) {
			throw new Api_Exception( __( 'Invalid signing key ID.', 'video-block-for-cloudflare' ), 400 );
		}
		return $this->delete( '/stream/keys/' . $id );
	}

	/**
	 * Ask Cloudflare to sign a token (low-volume fallback when no signing key).
	 *
	 * @param string $uid  UID.
	 * @param array  $args exp, nbf, downloadable, accessRules.
	 * @return string Token.
	 * @throws Api_Exception On failure.
	 */
	public function create_token( string $uid, array $args = array() ): string {
		$allowed = array_intersect_key( $args, array_flip( array( 'exp', 'nbf', 'downloadable', 'accessRules', 'id', 'pem', 'flags' ) ) );
		$result  = (array) $this->request( 'POST', '/stream/' . $this->uid( $uid ) . '/token', array( 'body' => (object) $allowed ) );
		return isset( $result['token'] ) && is_string( $result['token'] ) ? $result['token'] : '';
	}

	/**
	 * Get the account webhook.
	 *
	 * @return array ['notificationUrl', 'modified', 'secret']
	 * @throws Api_Exception On failure.
	 */
	public function get_webhook(): array {
		return (array) $this->request( 'GET', '/stream/webhook' );
	}

	/**
	 * Set the account webhook (one per account).
	 *
	 * @param string $url Notification URL.
	 * @return array ['notificationUrl', 'modified', 'secret']
	 * @throws Api_Exception On failure.
	 */
	public function set_webhook( string $url ): array {
		$url = esc_url_raw( $url, array( 'http', 'https' ) );
		if ( '' === $url ) {
			throw new Api_Exception( __( 'A valid webhook URL is required.', 'video-block-for-cloudflare' ), 400 );
		}
		return (array) $this->request( 'PUT', '/stream/webhook', array( 'body' => array( 'notificationUrl' => $url ) ) );
	}

	/**
	 * Delete the account webhook.
	 *
	 * @return bool
	 * @throws Api_Exception On failure other than 404.
	 */
	public function delete_webhook(): bool {
		return $this->delete( '/stream/webhook' );
	}

	/**
	 * Enable MP4 downloads.
	 *
	 * @param string $uid UID.
	 * @return array ['default' => ['status','url','percentComplete'], …]
	 * @throws Api_Exception On failure.
	 */
	public function create_downloads( string $uid ): array {
		return (array) $this->request( 'POST', '/stream/' . $this->uid( $uid ) . '/downloads' );
	}

	/**
	 * Get download status.
	 *
	 * @param string $uid UID.
	 * @return array
	 * @throws Api_Exception On failure.
	 */
	public function get_downloads( string $uid ): array {
		return (array) $this->request( 'GET', '/stream/' . $this->uid( $uid ) . '/downloads' );
	}

	/**
	 * Disable downloads.
	 *
	 * @param string $uid UID.
	 * @return bool
	 * @throws Api_Exception On failure other than 404.
	 */
	public function delete_downloads( string $uid ): bool {
		return $this->delete( '/stream/' . $this->uid( $uid ) . '/downloads' );
	}

	/**
	 * Storage usage.
	 *
	 * @return array ['totalStorageMinutes', 'totalStorageMinutesLimit', 'videoCount', 'creator']
	 * @throws Api_Exception On failure.
	 */
	public function storage_usage(): array {
		return (array) $this->request( 'GET', '/stream/storage-usage' );
	}

	/**
	 * Run a GraphQL Analytics query.
	 *
	 * @param string $query     GraphQL query.
	 * @param array  $variables Variables.
	 * @return array The GraphQL `data` member.
	 * @throws Api_Exception On HTTP or GraphQL errors.
	 */
	public function graphql( string $query, array $variables ): array {
		$response = $this->request(
			'POST',
			'/graphql',
			array(
				'absolute' => true,
				'raw'      => true,
				'body'     => array(
					'query'     => $query,
					'variables' => empty( $variables ) ? new \stdClass() : $variables,
				),
			)
		);

		$errors = isset( $response['errors'] ) && is_array( $response['errors'] ) ? $response['errors'] : array();
		if ( ! empty( $errors ) ) {
			$messages = array();
			foreach ( $errors as $error ) {
				if ( is_array( $error ) && ! empty( $error['message'] ) ) {
					$messages[] = (string) $error['message'];
				}
			}
			$message = ! empty( $messages ) ? implode( ' ', array_unique( $messages ) ) : __( 'The analytics query failed.', 'video-block-for-cloudflare' );
			$status  = preg_match( '/not authori[sz]ed|permission|access denied|authz/i', $message ) ? 403 : 502;
			throw new Api_Exception( sanitize_text_field( $message ), $status, $errors );
		}

		if ( ! isset( $response['data'] ) || ! is_array( $response['data'] ) ) {
			throw new Api_Exception( __( 'The analytics query returned no data.', 'video-block-for-cloudflare' ), 502 );
		}

		return $response['data'];
	}

	/*
	 * ---------------------------------------------------------------------
	 * Helpers.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Build a multipart/form-data body.
	 *
	 * @param array $fields name => string value.
	 * @param array $files  name => ['filename' => string, 'type' => string, 'content' => string].
	 * @return array{body:string,content_type:string,boundary:string}
	 */
	public static function build_multipart( array $fields, array $files ): array {
		$boundary = '----vbfc' . bin2hex( random_bytes( 16 ) );
		$eol      = "\r\n";
		$body     = '';

		foreach ( $fields as $name => $value ) {
			$body .= '--' . $boundary . $eol;
			$body .= 'Content-Disposition: form-data; name="' . self::multipart_token( (string) $name ) . '"' . $eol . $eol;
			$body .= (string) $value . $eol;
		}

		foreach ( $files as $name => $file ) {
			$filename = isset( $file['filename'] ) ? self::multipart_token( (string) $file['filename'] ) : 'file';
			$type     = isset( $file['type'] ) && '' !== $file['type'] ? preg_replace( '/[^A-Za-z0-9!#$&^_.+\/-]/', '', (string) $file['type'] ) : 'application/octet-stream';

			$body .= '--' . $boundary . $eol;
			$body .= 'Content-Disposition: form-data; name="' . self::multipart_token( (string) $name ) . '"; filename="' . $filename . '"' . $eol;
			$body .= 'Content-Type: ' . $type . $eol . $eol;
			$body .= ( isset( $file['content'] ) ? (string) $file['content'] : '' ) . $eol;
		}

		$body .= '--' . $boundary . '--' . $eol;

		return array(
			'body'         => $body,
			'content_type' => 'multipart/form-data; boundary=' . $boundary,
			'boundary'     => $boundary,
		);
	}

	/**
	 * Make a value safe for a quoted multipart header parameter.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function multipart_token( string $value ): string {
		$value = preg_replace( '/[\r\n"\\\\]+/', '', $value );
		return '' === $value ? 'file' : $value;
	}

	/**
	 * Separate upload args from plain meta pairs and ensure meta.name.
	 *
	 * @param array  $meta     Upload args or meta pairs.
	 * @param string $filename File name (default title).
	 * @return array Upload args.
	 */
	protected function split_upload_args( array $meta, string $filename ): array {
		$is_args = (bool) array_intersect( array_keys( $meta ), self::VIDEO_FIELDS );
		$args    = $is_args ? $meta : array( 'meta' => $meta );

		if ( ! isset( $args['meta'] ) || ! is_array( $args['meta'] ) ) {
			$args['meta'] = array();
		}
		if ( empty( $args['meta']['name'] ) && '' !== $filename ) {
			$args['meta']['name'] = $filename;
		}
		return $args;
	}

	/**
	 * Keep only known video fields and coerce their types.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	protected function normalize_video_args( array $args ): array {
		$out = array();
		foreach ( self::VIDEO_FIELDS as $field ) {
			if ( ! array_key_exists( $field, $args ) ) {
				continue;
			}
			$value = $args[ $field ];
			switch ( $field ) {
				case 'requireSignedURLs':
					$out[ $field ] = (bool) $value;
					break;
				case 'allowedOrigins':
					$out[ $field ] = array_values( array_filter( array_map( 'strval', (array) $value ), 'strlen' ) );
					break;
				case 'thumbnailTimestampPct':
					$out[ $field ] = max( 0.0, min( 1.0, (float) $value ) );
					break;
				case 'maxDurationSeconds':
					$out[ $field ] = max( 1, min( 36000, (int) $value ) );
					break;
				case 'meta':
					$out[ $field ] = empty( $value ) ? new \stdClass() : (array) $value;
					break;
				case 'creator':
					$out[ $field ] = substr( (string) $value, 0, 64 );
					break;
				default:
					$out[ $field ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Validate a UID argument.
	 *
	 * @param string $uid UID.
	 * @return string
	 * @throws Api_Exception When invalid.
	 */
	protected function uid( string $uid ): string {
		$clean = Utils::sanitize_uid( $uid );
		if ( '' === $clean ) {
			throw new Api_Exception( __( 'Invalid Cloudflare Stream video ID.', 'video-block-for-cloudflare' ), 400 );
		}
		return $clean;
	}

	/**
	 * Validate a caption language argument.
	 *
	 * @param string $lang Language.
	 * @return string
	 * @throws Api_Exception When invalid.
	 */
	protected function lang( string $lang ): string {
		$lang = trim( $lang );
		if ( ! preg_match( '/^[A-Za-z0-9-]{2,35}$/', $lang ) ) {
			throw new Api_Exception( __( 'Invalid caption language.', 'video-block-for-cloudflare' ), 400 );
		}
		return $lang;
	}

	/**
	 * DELETE helper where 404 counts as success.
	 *
	 * @param string $path Path.
	 * @return bool
	 * @throws Api_Exception On failure other than 404.
	 */
	protected function delete( string $path ): bool {
		try {
			$this->request( 'DELETE', $path );
		} catch ( Api_Exception $e ) {
			if ( 404 === $e->get_status() ) {
				return true;
			}
			throw $e;
		}
		return true;
	}

	/**
	 * Size of a readable file.
	 *
	 * @param string $path Path.
	 * @return int
	 * @throws Api_Exception When unreadable or empty.
	 */
	protected function readable_file_size( string $path ): int {
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			throw new Api_Exception( __( 'The video file could not be read.', 'video-block-for-cloudflare' ), 400 );
		}
		$size = filesize( $path );
		if ( false === $size || $size <= 0 ) {
			throw new Api_Exception( __( 'The video file is empty.', 'video-block-for-cloudflare' ), 400 );
		}
		return (int) $size;
	}

	/**
	 * Mime type for a file path.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private function mime_for( string $path ): string {
		$check = wp_check_filetype( basename( $path ) );
		return ! empty( $check['type'] ) ? $check['type'] : 'application/octet-stream';
	}

	/**
	 * Append query args (booleans become 'true'/'false').
	 *
	 * @param string $url   URL.
	 * @param array  $query Query.
	 * @return string
	 */
	private function append_query( string $url, array $query ): string {
		if ( empty( $query ) ) {
			return $url;
		}
		foreach ( $query as $key => $value ) {
			if ( is_bool( $value ) ) {
				$query[ $key ] = $value ? 'true' : 'false';
			}
		}
		$sep = false === strpos( $url, '?' ) ? '?' : '&';
		return $url . $sep . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Strip CR/LF from header names and values.
	 *
	 * @param array $headers Headers.
	 * @return array
	 */
	private function clean_headers( array $headers ): array {
		$out = array();
		foreach ( $headers as $name => $value ) {
			$name = preg_replace( '/[^A-Za-z0-9-]/', '', (string) $name );
			if ( '' === $name || ! is_scalar( $value ) ) {
				continue;
			}
			$out[ $name ] = $this->clean_header_value( (string) $value );
		}
		return $out;
	}

	/**
	 * Strip control characters from a header value.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private function clean_header_value( string $value ): string {
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $value ) );
	}

	/**
	 * Case-insensitive header presence check.
	 *
	 * @param array  $headers Headers.
	 * @param string $name    Name.
	 * @return bool
	 */
	private function has_header( array $headers, string $name ): bool {
		foreach ( array_keys( $headers ) as $key ) {
			if ( 0 === strcasecmp( (string) $key, $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Read a response header (case-insensitive; first value if repeated).
	 *
	 * @param array  $response Response from perform().
	 * @param string $name     Header name.
	 * @return string
	 */
	protected function header( array $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response['response'], strtolower( $name ) );
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}
		if ( '' === $value || null === $value || false === $value ) {
			// Fallback for mocked responses with non-normalized header arrays.
			$headers = isset( $response['response']['headers'] ) ? $response['response']['headers'] : array();
			if ( is_array( $headers ) ) {
				foreach ( $headers as $key => $val ) {
					if ( 0 === strcasecmp( (string) $key, $name ) ) {
						$value = is_array( $val ) ? reset( $val ) : $val;
						break;
					}
				}
			}
		}
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Parse a Retry-After header (seconds or HTTP date).
	 *
	 * @param string $value Header.
	 * @return int
	 */
	private function parse_retry_after( string $value ): int {
		if ( '' === $value ) {
			return 0;
		}
		if ( is_numeric( $value ) ) {
			return max( 0, (int) $value );
		}
		$time = strtotime( $value );
		return false === $time ? 0 : max( 0, $time - time() );
	}

	/**
	 * Request timeout (filter `vbfc_api_timeout`).
	 *
	 * @return int
	 */
	private function timeout(): int {
		return max( 5, (int) apply_filters( 'vbfc_api_timeout', 30 ) );
	}

	/**
	 * User-Agent string.
	 *
	 * @return string
	 */
	private function user_agent(): string {
		return 'WordPress/' . get_bloginfo( 'version' ) . '; video-block-for-cloudflare/' . ( defined( 'VBFC_VERSION' ) ? VBFC_VERSION : '1.0.0' );
	}
}
