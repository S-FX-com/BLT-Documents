<?php
/**
 * Tests for BLT_Documents_Links.
 *
 * @package Blt_Documents
 */

/**
 * @covers BLT_Documents_Links
 */
class Test_BLT_Documents_Links extends BLT_Documents_Test_Case {

	public function test_url_pretty() {
		$GLOBALS['blt_test_options']['permalink_structure'] = '/%postname%/';
		$file = $this->file( 1, array( 'slug' => 'bylaws' ) );

		$this->assertSame( 'https://example.test/doc/bylaws/', BLT_Documents_Links::url( $file ) );
		$this->assertSame( 'https://example.test/doc/bylaws/v/3/', BLT_Documents_Links::url( $file, 3 ) );

		BLT_Documents_Settings::save( array( 'link_base' => 'files' ) );
		$this->assertSame( 'https://example.test/files/bylaws/', BLT_Documents_Links::url( $file ) );

		$GLOBALS['blt_test_options']['permalink_structure'] = '/index.php/%postname%/';
		$this->assertSame( 'https://example.test/index.php/files/bylaws/', BLT_Documents_Links::url( $file ) );
	}

	public function test_url_plain() {
		$file = $this->file( 1, array( 'slug' => 'bylaws' ) );

		$this->assertSame( 'https://example.test/?blt_doc=bylaws', BLT_Documents_Links::url( $file ) );
		$this->assertSame( 'https://example.test/?blt_doc=bylaws&blt_v=3', BLT_Documents_Links::url( $file, 3 ) );
	}

	public function test_base_ignores_an_invalid_stored_value() {
		$GLOBALS['blt_test_options']['blt_documents_settings'] = array( 'link_base' => 'wp-admin' );
		$this->assertSame( 'doc', BLT_Documents_Links::base() );
	}

	public function test_parse_version() {
		$this->assertSame( 0, BLT_Documents_Links::parse_version( null ) );
		$this->assertSame( 12, BLT_Documents_Links::parse_version( '12' ) );

		foreach ( array( '0', '', '-1', '1x', '1.5', array( '1' ) ) as $value ) {
			$this->assertFalse( BLT_Documents_Links::parse_version( $value ) );
		}
	}
}

/**
 * Addresses one segment below a page that lives at the link base.
 */
class Test_BLT_Documents_Links_Page_Views extends \PHPUnit\Framework\TestCase {

	public function test_a_pages_own_addresses_are_recognised() {
		$this->assertSame( array( 'page' => '2' ), BLT_Documents_Links::page_view_vars( '2' ) );
		$this->assertSame( array( 'feed' => 'atom' ), BLT_Documents_Links::page_view_vars( 'atom' ) );
		$this->assertSame( array( 'embed' => 'true' ), BLT_Documents_Links::page_view_vars( 'embed' ) );
		$this->assertSame( array( 'cpage' => '3' ), BLT_Documents_Links::page_view_vars( 'comment-page-3' ) );
		$this->assertSame( array( 'tb' => '1' ), BLT_Documents_Links::page_view_vars( 'trackback' ) );
		$this->assertSame( array(), BLT_Documents_Links::page_view_vars( 'bylaws' ) );
	}
}
