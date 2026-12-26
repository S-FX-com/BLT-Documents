<?php
/**
 * Tests for BLT_Documents_Delivery.
 *
 * @package Blt_Documents
 */

/**
 * @covers BLT_Documents_Delivery
 */
class Test_BLT_Documents_Delivery extends BLT_Documents_Test_Case {

	/**
	 * File 1 has versions 10 (v1) and 11 (v2, current); file 2 has 20 (v1).
	 */
	private function seed( array $fields = array() ) {
		$this->version( 10, 1, 1 );
		$this->version( 11, 1, 2 );
		$this->version( 20, 2, 1 );
		return $this->file( 1, $fields + array( 'current_version_id' => 11 ) );
	}

	private function status( $result ) {
		$this->assertInstanceOf( WP_Error::class, $result );
		return BLT_Documents_Delivery::error_status( $result );
	}

	private function log_in( array $caps = array() ) {
		$GLOBALS['blt_test_user'] = blt_test_user( array( 'editor' ), $caps );
	}

	public function test_public_visitor_gets_the_current_version_only() {
		$file = $this->seed();

		$this->assertSame( 11, BLT_Documents_Delivery::resolve( $file )->id );
		$this->assertSame( 11, BLT_Documents_Delivery::resolve( $file, 2 )->id );
		$this->assertSame( 11, BLT_Documents_Delivery::resolve( $file, 0, 11 )->id );

		// Same answer for a version that exists, one that does not, and one of another file.
		$this->assertSame( 401, $this->status( BLT_Documents_Delivery::resolve( $file, 1 ) ) );
		$this->assertSame( 401, $this->status( BLT_Documents_Delivery::resolve( $file, 99 ) ) );
		$this->assertSame( 401, $this->status( BLT_Documents_Delivery::resolve( $file, 0, 10 ) ) );
		$this->assertSame( 401, $this->status( BLT_Documents_Delivery::resolve( $file, 0, 20 ) ) );
		$this->assertSame( 401, $this->status( BLT_Documents_Delivery::resolve( $file, 0, 99 ) ) );

		$this->log_in();
		$this->assertSame( 403, $this->status( BLT_Documents_Delivery::resolve( $file, 1 ) ) );
	}

	public function test_history_access() {
		$file = $this->seed();
		$this->log_in( array( 'blt_view_document_history' ) );

		$this->assertSame( 10, BLT_Documents_Delivery::resolve( $file, 1 )->id );
		$this->assertSame( 10, BLT_Documents_Delivery::resolve( $file, 0, 10 )->id );
		$this->assertSame( 404, $this->status( BLT_Documents_Delivery::resolve( $file, 99 ) ) );
		$this->assertSame( 404, $this->status( BLT_Documents_Delivery::resolve( $file, 0, 20 ) ) );
	}

	public function test_locked_file() {
		$file = $this->seed( array( 'access' => 'roles', 'access_roles' => 'blt_board_member', 'history_access' => 'viewers' ) );

		foreach ( array( array( 0, 0 ), array( 1, 0 ), array( 2, 0 ), array( 0, 10 ), array( 0, 11 ) ) as $args ) {
			$GLOBALS['blt_test_user'] = null;
			$this->assertSame( 401, $this->status( BLT_Documents_Delivery::resolve( $file, $args[0], $args[1] ) ) );
			$this->log_in( array( 'blt_view_document_history' ) );
			$this->assertSame( 403, $this->status( BLT_Documents_Delivery::resolve( $file, $args[0], $args[1] ) ) );
		}
	}

	public function test_draft_and_trashed() {
		$draft   = $this->seed( array( 'status' => 'draft', 'history_access' => 'viewers' ) );
		$trashed = $this->file( 3, array( 'status' => 'trashed', 'current_version_id' => 11 ) );

		$this->assertSame( 404, $this->status( BLT_Documents_Delivery::resolve( $draft ) ) );
		$this->assertSame( 404, $this->status( BLT_Documents_Delivery::resolve( $draft, 0, 10 ) ) );
		$this->log_in( array( 'blt_view_document_history' ) );
		$this->assertSame( 404, $this->status( BLT_Documents_Delivery::resolve( $draft ) ) );
		$this->log_in( array( 'blt_manage_documents' ) );
		$this->assertSame( 11, BLT_Documents_Delivery::resolve( $draft )->id );
		$this->assertSame( 404, $this->status( BLT_Documents_Delivery::resolve( $trashed ) ) );
		$this->assertSame( 404, $this->status( BLT_Documents_Delivery::resolve( null ) ) );
	}

	public function test_file_whose_folder_was_deleted_is_locked() {
		$file = $this->seed( array( 'folder_id' => 42 ) );
		$this->assertSame( 401, $this->status( BLT_Documents_Delivery::resolve( $file ) ) );
	}

	public function test_current_version_of_another_file_is_not_served() {
		$file = $this->seed( array( 'current_version_id' => 20 ) );
		$this->assertSame( 404, $this->status( BLT_Documents_Delivery::resolve( $file ) ) );
		$this->assertSame( 401, $this->status( BLT_Documents_Delivery::resolve( $file, 0, 20 ) ) );
	}

	public function test_content_disposition() {
		$this->assertSame( "attachment; filename=\"a.pdf\"; filename*=UTF-8''a.pdf", BLT_Documents_Delivery::content_disposition( 'a.pdf' ) );
		$this->assertStringStartsWith( 'inline; ', BLT_Documents_Delivery::content_disposition( 'a.pdf', true ) );
		$this->assertStringNotContainsString( "\r", BLT_Documents_Delivery::content_disposition( "a\"\r\nX: y.pdf" ) );
		$this->assertStringContainsString( 'filename="document.pdf"', BLT_Documents_Delivery::content_disposition( '.pdf' ) );
	}
}
