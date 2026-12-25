<?php
/**
 * Tests for BLT_Documents_Files.
 *
 * @package Blt_Documents
 */

/**
 * @covers BLT_Documents_Files
 */
class Test_BLT_Documents_Files extends BLT_Documents_Test_Case {

	private function row( $id ) {
		return BLT_Documents_Files::get( $id );
	}

	public function test_create_assigns_unique_slugs() {
		$this->file( 1, array( 'slug' => 'bylaws', 'status' => 'trashed' ) );

		$id = BLT_Documents_Files::create( array( 'title' => 'Bylaws' ) );
		$this->assertSame( 'bylaws-2', $this->row( $id )->slug );
		$this->assertSame( 'inherit', $this->row( $id )->access );

		$id = BLT_Documents_Files::create( array( 'title' => '!!!' ) );
		$this->assertSame( 'document', $this->row( $id )->slug );
	}

	public function test_create_refuses_bad_folder_or_access() {
		$this->assertSame( 0, BLT_Documents_Files::create( array( 'title' => 'x', 'folder_id' => 5 ) ) );
		$this->assertSame( 0, BLT_Documents_Files::create( array( 'title' => 'x', 'access' => 'bogus' ) ) );
	}

	public function test_update_keeps_the_slug_unless_asked() {
		$this->file( 1, array( 'slug' => 'bylaws' ) );
		$this->file( 2, array( 'slug' => 'minutes' ) );

		BLT_Documents_Files::update( 1, array( 'title' => 'Renamed' ) );
		$this->assertSame( 'bylaws', $this->row( 1 )->slug );

		BLT_Documents_Files::update( 1, array( 'slug' => 'bylaws' ) );
		$this->assertSame( 'bylaws', $this->row( 1 )->slug );

		BLT_Documents_Files::update( 1, array( 'slug' => 'minutes' ) );
		$this->assertSame( 'minutes-2', $this->row( 1 )->slug );

		BLT_Documents_Files::update( 1, array( 'slug' => '' ) );
		$this->assertSame( 'renamed', $this->row( 1 )->slug );

		$this->assertFalse( BLT_Documents_Files::update( 1, array( 'title' => 'x', 'access' => 'bogus' ) ) );
		$this->assertFalse( BLT_Documents_Files::update( 1, array( 'folder_id' => 5 ) ) );
		$this->assertSame( 'Renamed', $this->row( 1 )->title );
	}

	public function test_get_by_slug_ignores_trashed() {
		$this->file( 1, array( 'slug' => 'bylaws', 'status' => 'trashed' ) );
		$this->assertNull( BLT_Documents_Files::get_by_slug( 'bylaws' ) );
		$this->assertNull( BLT_Documents_Files::get_by_slug( '' ) );
	}

	/**
	 * Slugs fit the column without splitting an encoded character.
	 */
	public function test_fit_slug() {
		$this->assertSame( 'short-2', BLT_Documents_Files::fit_slug( 'short', '-2' ) );
		$this->assertSame( 191, strlen( BLT_Documents_Files::fit_slug( str_repeat( 'a', 300 ), '-12' ) ) );

		$slug = BLT_Documents_Files::fit_slug( str_repeat( '%d1%83', 40 ), '-2' );
		$this->assertLessThanOrEqual( 191, strlen( $slug ) );
		$this->assertMatchesRegularExpression( '/^(%d1%83)+-2$/', $slug );
	}

	public function test_restore() {
		$this->folder( 1 );
		$this->file( 1, array( 'folder_id' => 1, 'status' => 'trashed' ) );
		$this->file( 2, array( 'folder_id' => 9, 'status' => 'trashed' ) );
		$this->file( 3 );

		$this->assertTrue( BLT_Documents_Files::restore( 1 ) );
		$this->assertSame( 'draft', $this->row( 1 )->status );
		$this->assertSame( 'inherit', $this->row( 1 )->access );

		// The folder, and any lock it carried, is gone: do not reopen the file.
		BLT_Documents_Files::restore( 2 );
		$this->assertSame( 0, $this->row( 2 )->folder_id );
		$this->assertSame( 'roles', $this->row( 2 )->access );

		$this->assertFalse( BLT_Documents_Files::restore( 3 ) );
	}

	public function test_set_current_version_checks_ownership() {
		$this->file( 1 );
		$this->version( 10, 1, 1 );
		$this->version( 20, 2, 1 );

		$this->assertTrue( BLT_Documents_Files::set_current_version( 1, 10 ) );
		$this->assertFalse( BLT_Documents_Files::set_current_version( 1, 20 ) );
		$this->assertSame( 10, $this->row( 1 )->current_version_id );
	}
}
