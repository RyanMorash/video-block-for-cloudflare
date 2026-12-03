<?php
/**
 * Plugin options storage.
 *
 * Non-secret settings live in a single autoloaded option array
 * (`vbfc_settings`). Secrets (API token, signing key, webhook secret) live in
 * separate, non-autoloaded options and are never part of `Options::all()`.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later): site-wide
 * settings model (private-for-site, preload, download, auto captions).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Static accessor for plugin settings and secrets.
 */
final class Options {

	/**
	 * Main settings option name.
	 */
	const OPTION = 'vbfc_settings';

	/**
	 * Secret option: Cloudflare API token.
	 */
	const API_TOKEN_OPTION = 'vbfc_api_token';

	/**
	 * Secret option: Stream signing key ( ['id' => string, 'pem' => string] ).
	 */
	const SIGNING_KEY_OPTION = 'vbfc_signing_key';

	/**
	 * Secret option: webhook HMAC secret.
	 */
	const WEBHOOK_SECRET_OPTION = 'vbfc_webhook_secret';

	/**
	 * Current settings schema version.
	 */
	const DB_VERSION = 1;

	/**
	 * Minimum / maximum playback token lifetime (seconds).
	 */
	const TOKEN_TTL_MIN = 300;
	const TOKEN_TTL_MAX = 86400;

	/**
	 * Default values for every known settings key.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return array(
			'account_id'         => '',
			'customer_code'      => '',
			'private_for_site'   => false,
			'auto_captions'      => false,
			'captions_language'  => '',
			'preload_disabled'   => false,
			'download_disabled'  => false,
			'restrict_origins'   => false,
			'allowed_origins'    => array(),
			'delete_remote'      => true,
			'auto_upload'        => false,
			'token_ttl'          => 3600,
			'webhook_registered' => false,
			'connection'         => self::default_connection(),
			'db_version'         => self::DB_VERSION,
		);
	}

	/**
	 * Default shape of the `connection` setting.
	 *
	 * @return array
	 */
	public static function default_connection(): array {
		return array(
			'ok'            => false,
			'checked_at'    => 0,
			'error'         => '',
			'empty_account' => false,
		);
	}

	/**
	 * All settings merged with defaults (never contains secrets).
	 *
	 * @return array
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$defaults = self::defaults();
		$all      = array_merge( $defaults, array_intersect_key( $stored, $defaults ) );

		$all['connection'] = array_merge(
			self::default_connection(),
			is_array( $all['connection'] ) ? $all['connection'] : array()
		);

		if ( ! is_array( $all['allowed_origins'] ) ) {
			$all['allowed_origins'] = array();
		}

		return $all;
	}

	/**
	 * Read a single setting.
	 *
	 * The default argument is only used for keys that are not known settings.
	 *
	 * @param string $key           Settings key.
	 * @param mixed  $default_value Fallback for unknown keys.
	 * @return mixed
	 */
	public static function get( string $key, $default_value = null ) {
		$all = self::all();

		if ( 'account_id' === $key ) {
			return self::get_account_id();
		}

		return array_key_exists( $key, $all ) ? $all[ $key ] : $default_value;
	}

	/**
	 * Update one or more settings. Unknown keys are ignored; known keys are
	 * sanitized. Returns the new merged settings.
	 *
	 * Fires `vbfc_settings_updated` ( array $new, array $old ) when anything changed.
	 *
	 * @param array $values Key → value pairs.
	 * @return array
	 */
	public static function update( array $values ): array {
		$old      = self::all();
		$defaults = self::defaults();
		$new      = $old;

		foreach ( $values as $key => $value ) {
			if ( ! is_string( $key ) || ! array_key_exists( $key, $defaults ) ) {
				continue;
			}
			$new[ $key ] = self::sanitize_value( $key, $value, $old );
		}

		if ( $new === $old ) {
			return $old;
		}

		update_option( self::OPTION, $new, true );

		$all = self::all();

		/**
		 * Fires after plugin settings changed.
		 *
		 * @param array $all New settings.
		 * @param array $old Previous settings.
		 */
		do_action( 'vbfc_settings_updated', $all, $old );

		return $all;
	}

	/**
	 * Sanitize the value of a known key.
	 *
	 * @param string $key   Settings key.
	 * @param mixed  $value Raw value.
	 * @param array  $old   Current settings (fallback for invalid input).
	 * @return mixed
	 */
	public static function sanitize_value( string $key, $value, array $old = array() ) {
		$defaults = self::defaults();
		$fallback = array_key_exists( $key, $old ) ? $old[ $key ] : ( $defaults[ $key ] ?? null );

		switch ( $key ) {
			case 'account_id':
				return self::sanitize_account_id( $value );

			case 'customer_code':
				return self::sanitize_customer_code( $value );

			case 'private_for_site':
			case 'auto_captions':
			case 'preload_disabled':
			case 'download_disabled':
			case 'restrict_origins':
			case 'delete_remote':
			case 'auto_upload':
			case 'webhook_registered':
				return Utils::bool_attr( $value );

			case 'captions_language':
				return self::sanitize_language( $value );

			case 'allowed_origins':
				return self::sanitize_origins( $value );

			case 'token_ttl':
				if ( ! is_numeric( $value ) ) {
					return (int) $fallback;
				}
				return max( self::TOKEN_TTL_MIN, min( self::TOKEN_TTL_MAX, (int) $value ) );

			case 'connection':
				if ( ! is_array( $value ) ) {
					return self::default_connection();
				}
				return array(
					'ok'            => ! empty( $value['ok'] ),
					'checked_at'    => isset( $value['checked_at'] ) ? absint( $value['checked_at'] ) : 0,
					'error'         => isset( $value['error'] ) ? sanitize_text_field( (string) $value['error'] ) : '',
					'empty_account' => ! empty( $value['empty_account'] ),
				);

			case 'db_version':
				return absint( $value );
		}

		return $fallback;
	}

	/**
	 * Sanitize a Cloudflare account ID (32 hex chars in practice).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_account_id( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return substr( (string) preg_replace( '/[^a-z0-9]/', '', strtolower( trim( (string) $value ) ) ), 0, 64 );
	}

	/**
	 * Sanitize a customer subdomain code. Accepts a bare code, `customer-<code>`,
	 * a full host or any Stream URL on the customer host.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_customer_code( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = strtolower( trim( (string) $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( preg_match( '/customer-([a-z0-9]+)(?:\.cloudflarestream\.com)?/', $value, $m ) ) {
			return $m[1];
		}
		return substr( (string) preg_replace( '/[^a-z0-9]/', '', $value ), 0, 64 );
	}

	/**
	 * Sanitize a BCP-47-ish language tag ('' allowed = derive from locale).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_language( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = str_replace( '_', '-', trim( (string) $value ) );
		if ( ! preg_match( '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{1,8})*$/', $value ) ) {
			return '';
		}
		return strtolower( substr( $value, 0, 35 ) );
	}

	/**
	 * Sanitize a list of allowed origins (hostnames). Accepts an array or a
	 * comma / whitespace separated string. Schemes, paths and queries are
	 * stripped; `*.` wildcard prefixes and ports are kept.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	public static function sanitize_origins( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$out = array();
		foreach ( $value as $origin ) {
			$host = self::sanitize_origin( $origin );
			if ( '' !== $host && ! in_array( $host, $out, true ) ) {
				$out[] = $host;
			}
		}

		return array_slice( $out, 0, 50 );
	}

	/**
	 * Sanitize a single origin hostname.
	 *
	 * @param mixed $origin Raw value.
	 * @return string '' when invalid.
	 */
	public static function sanitize_origin( $origin ): string {
		if ( ! is_scalar( $origin ) ) {
			return '';
		}
		$origin = strtolower( trim( (string) $origin ) );
		if ( '' === $origin ) {
			return '';
		}

		// Strip scheme, credentials, path, query and fragment.
		$origin = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $origin );
		$origin = (string) preg_replace( '#[/?\#].*$#', '', $origin );
		$origin = (string) preg_replace( '#^.*@#', '', $origin );

		if ( ! preg_match( '/^(\*\.)?([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*(:\d{1,5})?$/', $origin ) ) {
			return '';
		}

		return $origin;
	}

	/**
	 * Whether the account ID comes from the `VBFC_ACCOUNT_ID` constant.
	 *
	 * @return bool
	 */
	public static function account_id_from_constant(): bool {
		return defined( 'VBFC_ACCOUNT_ID' ) && is_string( VBFC_ACCOUNT_ID ) && '' !== VBFC_ACCOUNT_ID;
	}

	/**
	 * Whether the API token comes from the `VBFC_API_TOKEN` constant.
	 *
	 * @return bool
	 */
	public static function api_token_from_constant(): bool {
		return defined( 'VBFC_API_TOKEN' ) && is_string( VBFC_API_TOKEN ) && '' !== VBFC_API_TOKEN;
	}

	/**
	 * Cloudflare account ID. The `VBFC_ACCOUNT_ID` constant wins.
	 *
	 * @return string
	 */
	public static function get_account_id(): string {
		if ( self::account_id_from_constant() ) {
			return self::sanitize_account_id( VBFC_ACCOUNT_ID );
		}
		$all = self::all();
		return is_string( $all['account_id'] ) ? $all['account_id'] : '';
	}

	/**
	 * Cloudflare API token. The `VBFC_API_TOKEN` constant wins.
	 *
	 * @return string
	 */
	public static function get_api_token(): string {
		if ( self::api_token_from_constant() ) {
			return trim( (string) VBFC_API_TOKEN );
		}
		$token = get_option( self::API_TOKEN_OPTION, '' );
		return is_string( $token ) ? trim( $token ) : '';
	}

	/**
	 * Store the API token (non-autoloaded). Empty string deletes it.
	 *
	 * @param string $t Token.
	 * @return void
	 */
	public static function set_api_token( string $t ): void {
		$t   = trim( preg_replace( '/[\x00-\x1F\x7F\s]+/', '', $t ) );
		$old = self::get_api_token();
		if ( '' === $t ) {
			delete_option( self::API_TOKEN_OPTION );
		} else {
			update_option( self::API_TOKEN_OPTION, $t, false );
		}

		if ( $old !== $t ) {
			/**
			 * Fires when the stored API token changed.
			 */
			do_action( 'vbfc_api_token_updated' );
		}
	}

	/**
	 * Stream signing key ( `id` and base64 `pem` as returned by Cloudflare ).
	 *
	 * @return array{id:string,pem:string}
	 */
	public static function get_signing_key(): array {
		$key = get_option( self::SIGNING_KEY_OPTION, array() );
		if ( ! is_array( $key ) ) {
			$key = array();
		}
		return array(
			'id'  => isset( $key['id'] ) && is_string( $key['id'] ) ? $key['id'] : '',
			'pem' => isset( $key['pem'] ) && is_string( $key['pem'] ) ? $key['pem'] : '',
		);
	}

	/**
	 * Store the signing key (non-autoloaded). Empty id deletes it.
	 *
	 * @param string $id  Key id.
	 * @param string $pem PEM (base64-encoded as returned by Cloudflare, or raw PEM).
	 * @return void
	 */
	public static function set_signing_key( string $id, string $pem ): void {
		$id = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $id );
		if ( '' === $id || '' === trim( $pem ) ) {
			delete_option( self::SIGNING_KEY_OPTION );
			return;
		}
		update_option(
			self::SIGNING_KEY_OPTION,
			array(
				'id'      => $id,
				'pem'     => trim( $pem ),
				'created' => time(),
			),
			false
		);
	}

	/**
	 * Webhook HMAC secret.
	 *
	 * @return string
	 */
	public static function get_webhook_secret(): string {
		$secret = get_option( self::WEBHOOK_SECRET_OPTION, '' );
		return is_string( $secret ) ? $secret : '';
	}

	/**
	 * Store the webhook secret (non-autoloaded). Empty string deletes it.
	 *
	 * @param string $s Secret.
	 * @return void
	 */
	public static function set_webhook_secret( string $s ): void {
		$s = trim( $s );
		if ( '' === $s ) {
			delete_option( self::WEBHOOK_SECRET_OPTION );
			return;
		}
		update_option( self::WEBHOOK_SECRET_OPTION, $s, false );
	}

	/**
	 * Customer subdomain code, without the `customer-` prefix.
	 *
	 * @return string
	 */
	public static function get_customer_code(): string {
		$all = self::all();
		return is_string( $all['customer_code'] ) ? $all['customer_code'] : '';
	}

	/**
	 * Effective captions language: setting, or derived from the site locale.
	 *
	 * @return string
	 */
	public static function get_captions_language(): string {
		$lang = (string) self::get( 'captions_language', '' );
		if ( '' !== $lang ) {
			return $lang;
		}
		$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
		$parts  = explode( '_', $locale );
		$lang   = strtolower( $parts[0] );
		return '' !== $lang ? $lang : 'en';
	}

	/**
	 * Playback token lifetime in seconds (clamped).
	 *
	 * @return int
	 */
	public static function get_token_ttl(): int {
		$ttl = (int) self::get( 'token_ttl', 3600 );
		return max( self::TOKEN_TTL_MIN, min( self::TOKEN_TTL_MAX, $ttl ) );
	}

	/**
	 * Names of every option this plugin stores (used by uninstall).
	 *
	 * @return string[]
	 */
	public static function option_names(): array {
		return array(
			self::OPTION,
			self::API_TOKEN_OPTION,
			self::SIGNING_KEY_OPTION,
			self::WEBHOOK_SECRET_OPTION,
			'vbfc_playlist_index',
		);
	}
}
