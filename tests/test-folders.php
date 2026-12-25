<?php
/**
 * Tests for BLT_Documents_Folders.
 *
 * @package Blt_Documents
 */

/**
 * @covers BLT_Documents_Folders
 */
class Test_BLT_Documents_Folders extends BLT_Documents_Test_Case {

	private function ids( array $flat ) {
		return array_map(
			function ( $item ) {
				return $item['folder']->id . ':' . $item['depth'];
			},
			$flat
		);
	}

	public function test_tree_order_and_depth() {
		$this->folder( 1 );
		$this->folder( 2 );
		$this->folder( 3, 1 );
		$this->folder( 4, 3 );

		$this->assertSame( array( '1:0', '3:1', '4:2', '2:0' ), $this->ids( BLT_Documents_Folders::flat_tree() ) );
		$this->assertSame( array( 1, 3, 4 ), BLT_Documents_Folders::descendant_ids( 1 ) );
		$this->assertSame( 'folder-1/folder-3/folder-4', BLT_Documents_Folders::path( 4 ) );
		$this->assertSame( array( 1, 3 ), array_column( BLT_Documents_Folders::ancestors( 4 ), 'id' ) );
		$this->assertTrue( BLT_Documents_Folders::has_children( 3 ) );
		$this->assertFalse( BLT_Documents_Folders::has_children( 4 ) );
	}

	/**
	 * Orphans and loops still show up, exactly once, and nothing hangs.
	 */
	public function test_broken_hierarchy() {
		$this->folder( 1, 99 );
		$this->folder( 2, 3 );
		$this->folder( 3, 2 );
		$this->folder( 4, 4 );

		$this->assertSame( array( '1:0', '2:0', '3:1', '4:0' ), $this->ids( BLT_Documents_Folders::flat_tree() ) );
		$this->assertSame( array( 2, 3 ), BLT_Documents_Folders::descendant_ids( 2 ) );
		$this->assertSame( array( 3 ), array_column( BLT_Documents_Folders::ancestors( 2 ), 'id' ) );
		$this->assertSame( array(), BLT_Documents_Folders::ancestors( 4 ) );
	}

	public function test_resolve() {
		$this->folder( 1, 0, array( 'slug' => 'gov' ) );
		$this->folder( 2, 1, array( 'slug' => 'minutes' ) );
		$this->folder( 3, 0, array( 'slug' => 'minutes' ) );
		$this->folder( 4, 1, array( 'slug' => '2024' ) );

		$this->assertSame( 2, BLT_Documents_Folders::resolve( 2 )->id );
		$this->assertSame( 2, BLT_Documents_Folders::resolve( '/gov/minutes/' )->id );
		$this->assertSame( 3, BLT_Documents_Folders::resolve( 'minutes' )->id );
		$this->assertSame( 4, BLT_Documents_Folders::resolve( '2024' )->id );

		foreach ( array( '', '/', 'nope', 'minutes/gov', 'nope/minutes' ) as $ref ) {
			$this->assertNull( BLT_Documents_Folders::resolve( $ref ) );
		}
	}

	public function test_rename_keeps_the_slug() {
		$this->folder( 1, 0, array( 'slug' => 'gov' ) );
		$this->assertTrue( BLT_Documents_Folders::update( 1, array( 'name' => 'Governance' ) ) );

		$folder = BLT_Documents_Folders::map()[1];
		$this->assertSame( 'Governance', $folder->name );
		$this->assertSame( 'gov', $folder->slug );

		BLT_Documents_Folders::update( 1, array( 'slug' => 'New Slug' ) );
		$this->assertSame( 'new-slug', BLT_Documents_Folders::map()[1]->slug );
	}

	public function test_invalid_moves_are_refused() {
		$this->folder( 1, 0, array( 'slug' => 'a' ) );
		$this->folder( 2, 1, array( 'slug' => 'b' ) );
		$this->folder( 3, 2, array( 'slug' => 'a' ) );

		$this->assertFalse( BLT_Documents_Folders::update( 1, array( 'parent_id' => 1 ) ) );
		$this->assertFalse( BLT_Documents_Folders::update( 1, array( 'parent_id' => 3 ) ) );
		$this->assertFalse( BLT_Documents_Folders::update( 2, array( 'parent_id' => 99 ) ) );
		$this->assertFalse( BLT_Documents_Folders::update( 3, array( 'parent_id' => 0 ) ), 'Slug taken there' );
		$this->assertTrue( BLT_Documents_Folders::update( 3, array( 'parent_id' => 0, 'slug' => 'a' ) ) );
		$this->assertSame( 'a-2', BLT_Documents_Folders::map()[3]->slug );
		$this->assertFalse( BLT_Documents_Folders::update( 1, array( 'access' => 'bogus' ) ) );
	}

	public function test_delete_refuses_a_parent() {
		$this->folder( 1 );
		$this->folder( 2, 1 );

		$this->assertFalse( BLT_Documents_Folders::delete( 1 ) );
		$this->assertTrue( BLT_Documents_Folders::delete( 2 ) );
		$this->assertTrue( BLT_Documents_Folders::delete( 1 ) );
		$this->assertSame( array(), BLT_Documents_Folders::map() );
	}
}
