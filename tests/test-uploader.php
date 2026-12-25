<?php
/**
 * Tests for the upload type decision and filename fitting.
 *
 * @package Blt_Documents
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/class-blt-documents-uploader.php';
require_once __DIR__ . '/../includes/class-blt-documents-versions.php';
require_once __DIR__ . '/../includes/class-blt-documents-migrator.php';

class Test_BLT_Documents_Uploader extends TestCase {

	private $allowed = array(
		'pdf' => 'application/pdf',
		'doc' => 'application/msword',
		'txt' => 'text/plain',
	);

	private function resolve( $name, $found = '', $head = '%PDF-1.7' ) {
		return BLT_Documents_Uploader::resolve_type( $name, array(), $found, $head, $this->allowed );
	}

	public function test_upper_case_extension_is_accepted() {
		$result = $this->resolve( 'MINUTES.PDF' );

		$this->assertSame( 'pdf', $result['ext'] );
		$this->assertSame( 'application/pdf', $result['mime'] );
	}

	public function test_web_page_named_as_a_document_is_refused() {
		$this->assertInstanceOf( WP_Error::class, $this->resolve( 'bylaws.doc', 'text/html', '<html>' ) );
		$this->assertInstanceOf( WP_Error::class, $this->resolve( 'bylaws.pdf', '', '<html>' ) );
	}

	public function test_misread_legacy_office_file_is_still_accepted() {
		$result = $this->resolve( 'old.doc', 'application/cdfv2', "\xD0\xCF" );

		$this->assertSame( 'doc', $result['ext'] );
	}

	public function test_unknown_extension_is_refused() {
		$this->assertInstanceOf( WP_Error::class, $this->resolve( 'run.exe' ) );
	}

	public function test_long_non_latin_filename_keeps_its_extension_and_stays_utf8() {
		$name = '1' . str_repeat( 'Протокол ', 40 ) . '.pdf';
		$fit  = BLT_Documents_Versions::fit_filename( $name );

		$this->assertSame( 255, mb_strlen( $fit, 'UTF-8' ) );
		$this->assertSame( '.pdf', substr( $fit, -4 ) );
		$this->assertTrue( mb_check_encoding( $fit, 'UTF-8' ) );
		$this->assertSame( 'short.pdf', BLT_Documents_Versions::fit_filename( 'short.pdf' ) );
	}

	public function test_wpfd_source_identity() {
		$entry = array(
			'category' => 3,
			'path'     => '/a/b.pdf',
			'title'    => 'B',
		);

		$this->assertSame( BLT_Documents_Migrator::source_key( $entry ), BLT_Documents_Migrator::source_key( $entry ) );
		$this->assertNotSame( BLT_Documents_Migrator::source_key( $entry ), BLT_Documents_Migrator::source_key( array( 'category' => 4 ) + $entry ) );
		$this->assertSame( 'id:9', BLT_Documents_Migrator::source_key( array( 'id' => 9 ) + $entry ) );
	}
}
