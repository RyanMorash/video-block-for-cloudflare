<?php
/**
 * Exception thrown by the Cloudflare API client.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Cloudflare API error.
 */
class Api_Exception extends \Exception {

	/**
	 * HTTP status of the failed response (0 = transport error).
	 *
	 * @var int
	 */
	private $status;

	/**
	 * Cloudflare `errors` array ( [ ['code' => int, 'message' => string], … ] ).
	 *
	 * @var array
	 */
	private $errors;

	/**
	 * Seconds to wait before retrying (429 responses).
	 *
	 * @var int
	 */
	private $retry_after;

	/**
	 * Constructor.
	 *
	 * @param string $message     Message.
	 * @param int    $status      HTTP status (0 for transport errors).
	 * @param array  $errors      Cloudflare errors array.
	 * @param int    $retry_after Retry-After seconds.
	 */
	public function __construct( string $message, int $status = 0, array $errors = array(), int $retry_after = 0 ) {
		parent::__construct( $message, $status );
		$this->status      = $status;
		$this->errors      = $errors;
		$this->retry_after = max( 0, $retry_after );
	}

	/**
	 * HTTP status.
	 *
	 * @return int
	 */
	public function get_status(): int {
		return $this->status;
	}

	/**
	 * Cloudflare errors array.
	 *
	 * @return array
	 */
	public function get_errors(): array {
		return $this->errors;
	}

	/**
	 * Retry-After seconds (0 if not rate limited).
	 *
	 * @return int
	 */
	public function get_retry_after(): int {
		return $this->retry_after;
	}

	/**
	 * First Cloudflare error code, if any.
	 *
	 * @return int
	 */
	public function get_cloudflare_code(): int {
		foreach ( $this->errors as $error ) {
			if ( is_array( $error ) && isset( $error['code'] ) && is_numeric( $error['code'] ) ) {
				return (int) $error['code'];
			}
		}
		return 0;
	}

	/**
	 * HTTP status to report to REST clients.
	 *
	 * Auth / not found / too large / rate limited / bad request pass through;
	 * everything else (5xx, transport failures, unexpected codes) is a 502.
	 *
	 * @return int
	 */
	public function get_mapped_status(): int {
		if ( in_array( $this->status, array( 400, 401, 403, 404, 413, 429 ), true ) ) {
			return $this->status;
		}
		if ( 422 === $this->status ) {
			return 400;
		}
		return 502;
	}

	/**
	 * Convert to a WP_Error suitable for REST responses.
	 *
	 * @return \WP_Error
	 */
	public function to_wp_error(): \WP_Error {
		$data = array(
			'status'            => $this->get_mapped_status(),
			'cloudflare_status' => $this->status,
			'cloudflare_errors' => $this->errors,
		);
		if ( $this->retry_after > 0 ) {
			$data['retry_after'] = $this->retry_after;
		}

		$message = $this->getMessage();
		if ( '' === $message ) {
			$message = __( 'The Cloudflare Stream API request failed.', 'video-block-for-cloudflare' );
		}

		return new \WP_Error( 'vbfc_api_error', $message, $data );
	}
}
