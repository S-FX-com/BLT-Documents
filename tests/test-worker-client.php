<?php
/**
 * Tests for BLT_Documents_Worker_Client.
 *
 * @package Blt_Documents
 */

/**
 * @covers BLT_Documents_Worker_Client
 */
class Test_BLT_Documents_Worker_Client extends BLT_Documents_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		BLT_Documents_Settings::save( array( 'site_id' => 'site1' ) );
	}

	public function test_object_key_shapes() {
		$sha = hash( 'sha256', 'x' );

		$this->assertSame( 'site1/bylaws/12-rules/v3.pdf', BLT_Documents_Worker_Client::object_key( 'bylaws', '12-rules', 3, 'PDF' ) );
		$this->assertSame( 'site1/bylaws/12-rules/v3-' . substr( $sha, 0, 12 ) . '.pdf', BLT_Documents_Worker_Client::object_key( 'bylaws', '12-rules', 3, 'pdf', $sha ) );
		$this->assertSame( 'site1/bylaws/12-rules/v3.pdf', BLT_Documents_Worker_Client::object_key( 'bylaws', '12-rules', 3, 'pdf', 'not-a-hash' ) );
	}

	/**
	 * Non-Latin slugs yield keys the Worker's isSafeKey() accepts.
	 */
	public function test_object_key_is_ascii() {
		$key = BLT_Documents_Worker_Client::object_key( 'Устав', '12-Устав', 1, 'pdf' );
		$this->assertSame( 'site1/folder/12/v1.pdf', $key );
	}

	public function test_transfer_timeout() {
		$this->assertSame( 30, BLT_Documents_Worker_Client::transfer_timeout( 0 ) );
		$this->assertSame( 64, BLT_Documents_Worker_Client::transfer_timeout( 1024 * 1024, 60 ) );
		$this->assertSame( 1800, BLT_Documents_Worker_Client::transfer_timeout( PHP_INT_MAX ) );
	}
}
