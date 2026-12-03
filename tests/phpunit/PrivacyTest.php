<?php
/**
 * Privacy (spec §3.5).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Privacy;

/**
 * @covers \VideoBlockForCloudflare\Privacy
 */
class PrivacyTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Privacy' );
		update_option( 'blog_public', 1 );
	}

	public function test_constants() {
		$this->assertSame( 0, Privacy::PUBLIC );
		$this->assertSame( 1, Privacy::PRIVATE );
		$this->assertSame( 2, Privacy::SITE_DEFAULT );
	}

	public function test_sanitize() {
		$this->assertSame( 0, Privacy::sanitize( 0 ) );
		$this->assertSame( 1, Privacy::sanitize( 1 ) );
		$this->assertSame( 2, Privacy::sanitize( 2 ) );
		$this->assertSame( 0, Privacy::sanitize( '0' ) );
		$this->assertSame( 1, Privacy::sanitize( '1' ) );
		foreach ( array( 3, -1, null, array(), '', 1.5, 'bogus' ) as $bad ) {
			$this->assertSame( Privacy::SITE_DEFAULT, Privacy::sanitize( $bad ), 'Unexpected sanitize result for ' . wp_json_encode( $bad ) );
		}
	}

	public function test_is_private_explicit() {
		$this->assertFalse( Privacy::is_private( Privacy::PUBLIC ) );
		$this->assertTrue( Privacy::is_private( Privacy::PRIVATE ) );
	}

	public function test_site_default_follows_private_for_site() {
		$this->configure( array( 'private_for_site' => false ) );
		$this->assertFalse( Privacy::is_private( Privacy::SITE_DEFAULT ) );

		$this->configure( array( 'private_for_site' => true ) );
		$this->assertTrue( Privacy::is_private( Privacy::SITE_DEFAULT ) );

		// Explicit public overrides the site default.
		$this->assertFalse( Privacy::is_private( Privacy::PUBLIC ) );
	}

	public function test_site_default_private_when_blog_is_private() {
		$this->configure( array( 'private_for_site' => false ) );
		update_option( 'blog_public', -1 );
		$this->assertTrue( Privacy::is_private( Privacy::SITE_DEFAULT ) );
	}

	public function test_labels() {
		$labels = array(
			Privacy::label( Privacy::PUBLIC ),
			Privacy::label( Privacy::PRIVATE ),
			Privacy::label( Privacy::SITE_DEFAULT ),
		);
		foreach ( $labels as $label ) {
			$this->assertIsString( $label );
			$this->assertNotSame( '', $label );
		}
		$this->assertCount( 3, array_unique( $labels ) );
	}
}
