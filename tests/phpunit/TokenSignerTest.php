<?php
/**
 * Token_Signer (spec §3.7).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Token_Signer;

/**
 * @covers \VideoBlockForCloudflare\Token_Signer
 */
class TokenSignerTest extends VBFC_TestCase {

	const UID = 'ea95132c15732412d22c1476fa83f27a';
	const KID = '0123456789abcdef0123456789abcdef';

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Token_Signer' );
		if ( ! function_exists( 'openssl_sign' ) ) {
			$this->markTestSkipped( 'openssl is not available' );
		}
	}

	/**
	 * Signer with a freshly generated key; pem passed base64-encoded like Cloudflare returns it.
	 *
	 * @param bool $base64 Whether to base64-encode the PEM.
	 * @return Token_Signer
	 */
	private function signer( $base64 = true ) {
		$keys = self::rsa_keypair();
		return new Token_Signer(
			array(
				'id'  => self::KID,
				'pem' => $base64 ? base64_encode( $keys['private'] ) : $keys['private'], // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			)
		);
	}

	public function test_base64url() {
		$this->assertSame( 'Pz8_', Token_Signer::base64url( '???' ) );
		$this->assertSame( 'Pj4-', Token_Signer::base64url( '>>>' ) );
		$this->assertSame( 'YQ', Token_Signer::base64url( 'a' ), 'No padding' );
	}

	public function test_can_sign() {
		$this->assertTrue( $this->signer()->can_sign() );
		$this->assertFalse(
			( new Token_Signer(
				array(
					'id'  => '',
					'pem' => '',
				)
			) )->can_sign()
		);
	}

	public function test_default_key_comes_from_options() {
		delete_option( 'vbfc_signing_key' );
		$this->assertFalse( ( new Token_Signer() )->can_sign() );

		$this->install_signing_key();
		$signer = new Token_Signer();
		$this->assertTrue( $signer->can_sign() );
		$jwt = $this->decode_jwt( $signer->sign( self::UID ) );
		$this->assertSame( CF_Mock::SIGNING_KEY_ID, $jwt['header']['kid'] );
		$this->assertSame( 1, openssl_verify( $jwt['input'], $jwt['signature'], self::fixture_public_key(), OPENSSL_ALGO_SHA256 ) );
	}

	public function test_sign_produces_verifiable_rs256_jwt() {
		$before = time();
		$token  = $this->signer()->sign( self::UID, array( 'ttl' => 600 ) );
		$jwt    = $this->decode_jwt( $token );

		$this->assertSame( 'RS256', $jwt['header']['alg'] );
		$this->assertSame( self::KID, $jwt['header']['kid'] );

		$keys = self::rsa_keypair();
		$this->assertSame( 1, openssl_verify( $jwt['input'], $jwt['signature'], $keys['public'], OPENSSL_ALGO_SHA256 ), 'Signature must verify with the public key' );

		$claims = $jwt['claims'];
		$this->assertSame( self::UID, $claims['sub'] );
		$this->assertSame( self::KID, $claims['kid'] );
		$this->assertGreaterThanOrEqual( $before + 600, $claims['exp'] );
		$this->assertLessThanOrEqual( time() + 600 + 1, $claims['exp'] );
		$this->assertLessThanOrEqual( time(), $claims['nbf'] );
		$this->assertGreaterThanOrEqual( $before - 61, $claims['nbf'], 'Default nbf skew is 60 seconds' );
		$this->assertArrayNotHasKey( 'downloadable', $claims );
		$this->assertArrayNotHasKey( 'accessRules', $claims );
	}

	public function test_sign_accepts_raw_pem() {
		$jwt  = $this->decode_jwt( $this->signer( false )->sign( self::UID ) );
		$keys = self::rsa_keypair();
		$this->assertSame( 1, openssl_verify( $jwt['input'], $jwt['signature'], $keys['public'], OPENSSL_ALGO_SHA256 ) );
	}

	public function test_default_ttl_uses_token_ttl_setting() {
		$this->configure( array( 'token_ttl' => 1800 ) );
		$claims = $this->decode_jwt( $this->signer()->sign( self::UID ) )['claims'];
		$this->assertEqualsWithDelta( time() + 1800, $claims['exp'], 2 );
	}

	public function test_optional_claims() {
		$rules  = array(
			array(
				'type'    => 'ip.geoip.country',
				'action'  => 'allow',
				'country' => array( 'US' ),
			),
			array(
				'type'   => 'any',
				'action' => 'block',
			),
		);
		$claims = $this->decode_jwt(
			$this->signer()->sign(
				self::UID,
				array(
					'downloadable' => true,
					'access_rules' => $rules,
					'nbf_skew'     => 10,
				)
			)
		)['claims'];
		$this->assertTrue( $claims['downloadable'] );
		$this->assertSame( $rules, $claims['accessRules'] );
		$this->assertGreaterThanOrEqual( time() - 11, $claims['nbf'] );
	}

	public function test_claims_filter() {
		$seen = null;
		add_filter(
			'vbfc_token_claims',
			static function ( $claims, $uid ) use ( &$seen ) {
				$seen             = $uid;
				$claims['custom'] = 'x';
				return $claims;
			},
			10,
			2
		);
		$claims = $this->decode_jwt( $this->signer()->sign( self::UID ) )['claims'];
		$this->assertSame( self::UID, $seen );
		$this->assertSame( 'x', $claims['custom'] );
	}

	public function test_tampered_token_fails_verification() {
		$token         = $this->signer()->sign( self::UID );
		$parts         = explode( '.', $token );
		$claims        = json_decode( self::b64url_decode( $parts[1] ), true );
		$claims['sub'] = str_repeat( 'a', 32 );
		$parts[1]      = Token_Signer::base64url( wp_json_encode( $claims ) );
		$keys          = self::rsa_keypair();
		$this->assertSame( 0, openssl_verify( $parts[0] . '.' . $parts[1], self::b64url_decode( $parts[2] ), $keys['public'], OPENSSL_ALGO_SHA256 ) );
	}
}
