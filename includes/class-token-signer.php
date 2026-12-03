<?php
/**
 * Self-signed Cloudflare Stream playback tokens (RS256 JWT).
 *
 * Replaces the VideoPress playback JWT round-trip to WordPress.com: tokens are
 * signed locally with a Stream signing key so no API call happens per view.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Signs Stream playback tokens.
 */
final class Token_Signer {

	/**
	 * Cloudflare rejects tokens that expire more than 24 hours ahead.
	 */
	const MAX_TTL = 86400;

	/**
	 * Signing key id.
	 *
	 * @var string
	 */
	private $key_id = '';

	/**
	 * PEM (raw or base64-encoded).
	 *
	 * @var string
	 */
	private $pem = '';

	/**
	 * Parsed private key (lazy).
	 *
	 * @var resource|\OpenSSLAsymmetricKey|false|null
	 */
	private $private_key = null;

	/**
	 * Constructor.
	 *
	 * @param array|null $key ['id' => string, 'pem' => string]; defaults to the stored key.
	 */
	public function __construct( ?array $key = null ) {
		if ( null === $key ) {
			$key = Options::get_signing_key();
		}
		$this->key_id = isset( $key['id'] ) && is_string( $key['id'] ) ? trim( $key['id'] ) : '';
		$this->pem    = isset( $key['pem'] ) && is_string( $key['pem'] ) ? trim( $key['pem'] ) : '';
	}

	/**
	 * Whether a usable key is present and OpenSSL is available.
	 *
	 * @return bool
	 */
	public function can_sign(): bool {
		if ( '' === $this->key_id || '' === $this->pem ) {
			return false;
		}
		if ( ! function_exists( 'openssl_sign' ) || ! function_exists( 'openssl_pkey_get_private' ) ) {
			return false;
		}
		return false !== $this->private_key();
	}

	/**
	 * Read the `exp` claim of a token we signed (no signature check).
	 *
	 * @param string $token JWT.
	 * @return int Unix expiry, or 0 if unreadable.
	 */
	public static function expires_of( string $token ): int {
		$parts = explode( '.', $token );
		if ( 3 !== count( $parts ) ) {
			return 0;
		}
		$payload = base64_decode( strtr( $parts[1], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- JWT payload.
		$claims  = is_string( $payload ) ? json_decode( $payload, true ) : null;
		return is_array( $claims ) && isset( $claims['exp'] ) ? (int) $claims['exp'] : 0;
	}

	/**
	 * Sign a playback token for a video.
	 *
	 * @param string $uid  Stream UID.
	 * @param array  $args {
	 *     Optional.
	 *
	 *     @type int   $ttl          Lifetime in seconds (default: `token_ttl` setting; max 24 h).
	 *     @type bool  $downloadable Allow MP4 downloads with this token.
	 *     @type array $access_rules Cloudflare accessRules (≤ 5).
	 *     @type int   $nbf_skew     Seconds to back-date `nbf` for clock skew (default 60).
	 * }
	 * @return string Token, or '' when the key is unusable or the UID invalid.
	 */
	public function sign( string $uid, array $args = array() ): string {
		$uid = Utils::sanitize_uid( $uid );
		if ( '' === $uid || ! $this->can_sign() ) {
			return '';
		}

		$ttl = isset( $args['ttl'] ) ? (int) $args['ttl'] : Options::get_token_ttl();
		$ttl = max( 60, min( self::MAX_TTL, $ttl ) );

		$skew = isset( $args['nbf_skew'] ) ? max( 0, (int) $args['nbf_skew'] ) : 60;
		$now  = time();

		$claims = array(
			'sub' => $uid,
			'kid' => $this->key_id,
			'exp' => $now + $ttl,
			'nbf' => $now - $skew,
		);

		if ( ! empty( $args['downloadable'] ) ) {
			$claims['downloadable'] = true;
		}

		if ( ! empty( $args['access_rules'] ) && is_array( $args['access_rules'] ) ) {
			$claims['accessRules'] = array_slice( array_values( $args['access_rules'] ), 0, 5 );
		}

		/**
		 * Filters the playback token claims before signing.
		 *
		 * @param array  $claims JWT claims.
		 * @param string $uid    Stream UID.
		 */
		$claims = apply_filters( 'vbfc_token_claims', $claims, $uid );
		if ( ! is_array( $claims ) ) {
			return '';
		}
		// The subject and key id are not negotiable.
		$claims['sub'] = $uid;
		$claims['kid'] = $this->key_id;

		$header = array(
			'alg' => 'RS256',
			'kid' => $this->key_id,
		);

		$header_json = wp_json_encode( $header, JSON_UNESCAPED_SLASHES );
		$claims_json = wp_json_encode( $claims, JSON_UNESCAPED_SLASHES );
		if ( false === $header_json || false === $claims_json ) {
			return '';
		}

		$signing_input = self::base64url( $header_json ) . '.' . self::base64url( $claims_json );

		$signature = '';
		$ok        = openssl_sign( $signing_input, $signature, $this->private_key(), OPENSSL_ALGO_SHA256 );
		if ( ! $ok || '' === $signature ) {
			return '';
		}

		return $signing_input . '.' . self::base64url( $signature );
	}

	/**
	 * Key id in use.
	 *
	 * @return string
	 */
	public function key_id(): string {
		return $this->key_id;
	}

	/**
	 * Base64url encoding without padding (RFC 7515).
	 *
	 * @param string $data Binary data.
	 * @return string
	 */
	public static function base64url( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decode the stored PEM. Cloudflare returns `pem` as base64 of the PEM
	 * text; accept either form.
	 *
	 * @param string $pem Raw or base64-encoded PEM.
	 * @return string
	 */
	public static function decode_pem( string $pem ): string {
		$pem = trim( $pem );
		if ( 0 === strpos( $pem, '-----BEGIN' ) ) {
			return $pem;
		}
		$decoded = base64_decode( preg_replace( '/\s+/', '', $pem ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $decoded ) {
			return '';
		}
		$decoded = trim( $decoded );
		return 0 === strpos( $decoded, '-----BEGIN' ) ? $decoded : '';
	}

	/**
	 * Parsed private key, or false.
	 *
	 * @return resource|\OpenSSLAsymmetricKey|false
	 */
	private function private_key() {
		if ( null !== $this->private_key ) {
			return $this->private_key;
		}
		$this->private_key = false;

		if ( ! function_exists( 'openssl_pkey_get_private' ) ) {
			return false;
		}

		$pem = self::decode_pem( $this->pem );
		if ( '' === $pem ) {
			return false;
		}

		$key = openssl_pkey_get_private( $pem );
		if ( false !== $key ) {
			$this->private_key = $key;
		}

		return $this->private_key;
	}
}
