<?php
/**
 * Tests for BLT_Documents_Access.
 *
 * @package Blt_Documents
 */

/**
 * @covers BLT_Documents_Access
 */
class Test_BLT_Documents_Access extends BLT_Documents_Test_Case {

	/**
	 * Every level against every kind of visitor.
	 *
	 * @dataProvider decisions
	 */
	public function test_decide( $level, $roles, $logged_in, $held, $manage, $expected ) {
		$this->assertSame(
			$expected,
			BLT_Documents_Access::decide(
				array(
					'level' => $level,
					'roles' => $roles,
				),
				array(
					'logged_in'  => $logged_in,
					'roles'      => $held,
					'can_manage' => $manage,
				)
			)
		);
	}

	public function decisions() {
		return array(
			'public, anonymous'             => array( 'public', array(), false, array(), false, true ),
			'logged_in, anonymous'          => array( 'logged_in', array(), false, array(), false, false ),
			'logged_in, no role'            => array( 'logged_in', array(), true, array(), false, true ),
			'roles, matching'               => array( 'roles', array( 'editor', 'board' ), true, array( 'board' ), false, true ),
			'roles, other role'             => array( 'roles', array( 'board' ), true, array( 'editor' ), false, false ),
			'roles, matching but anonymous' => array( 'roles', array( 'board' ), false, array( 'board' ), false, false ),
			'roles, empty list'             => array( 'roles', array(), true, array( 'editor' ), false, false ),
			'roles, empty list, manager'    => array( 'roles', array(), true, array(), true, true ),
			'unresolved inherit'            => array( 'inherit', array(), true, array( 'editor' ), false, false ),
			'unknown level'                 => array( 'members', array( 'editor' ), true, array( 'editor' ), false, false ),
		);
	}

	public function test_decide_with_nothing_denies() {
		$this->assertFalse( BLT_Documents_Access::decide( array(), array() ) );
	}

	/**
	 * Own level, nearest ancestor, then public.
	 */
	public function test_inheritance_order() {
		$folders = array(
			1 => $this->folder( 1, 0, array( 'access' => 'roles', 'access_roles' => 'editor' ) ),
			2 => $this->folder( 2, 1 ),
			3 => $this->folder( 3, 2, array( 'access' => 'public' ) ),
			4 => $this->folder( 4 ),
		);

		$own = BLT_Documents_Access::effective( $this->file( 1, array( 'folder_id' => 1, 'access' => 'logged_in' ) ), $folders );
		$this->assertSame( array( 'level' => 'logged_in', 'roles' => array(), 'source' => 'file', 'source_id' => 1 ), $own );

		$inherited = BLT_Documents_Access::effective( $this->file( 2, array( 'folder_id' => 2 ) ), $folders );
		$this->assertSame( array( 'level' => 'roles', 'roles' => array( 'editor' ), 'source' => 'folder', 'source_id' => 1 ), $inherited );

		$this->assertSame( 'public', BLT_Documents_Access::effective_for_folder( 3, $folders )['level'] );
		$this->assertSame( 'default', BLT_Documents_Access::effective_for_folder( 4, $folders )['source'] );
		$this->assertSame( 'public', BLT_Documents_Access::effective_for_folder( 0, $folders )['level'] );
	}

	/**
	 * A missing folder, a missing parent and loops all lock to managers only.
	 */
	public function test_broken_chains_fail_closed() {
		$folders = array(
			2 => $this->folder( 2, 99 ),
			3 => $this->folder( 3, 3 ),
			4 => $this->folder( 4, 5 ),
			5 => $this->folder( 5, 4 ),
			6 => $this->folder( 6, 99, array( 'access' => 'logged_in' ) ),
		);

		foreach ( array( 98, 2, 3, 4, 5 ) as $id ) {
			$effective = BLT_Documents_Access::effective_for_folder( $id, $folders );
			$this->assertSame( 'roles', $effective['level'] );
			$this->assertSame( array(), $effective['roles'] );
		}

		// Its own level answers before the broken part of the chain is reached.
		$this->assertSame( 'logged_in', BLT_Documents_Access::effective_for_folder( 6, $folders )['level'] );
	}

	/**
	 * An unknown stored level is a lock, and ignores the roles next to it.
	 */
	public function test_unknown_stored_level_fails_closed() {
		$effective = BLT_Documents_Access::effective( $this->file( 1, array( 'access' => 'members', 'access_roles' => 'editor' ) ), array() );
		$this->assertSame( 'roles', $effective['level'] );
		$this->assertSame( array(), $effective['roles'] );
	}

	public function test_sanitize_level() {
		$this->assertSame( 'roles', BLT_Documents_Access::sanitize_level( 'roles' ) );
		$this->assertSame( 'inherit', BLT_Documents_Access::sanitize_level( 'bogus' ) );
		$this->assertSame( 'inherit', BLT_Documents_Access::sanitize_level( array( 'roles' ) ) );
		$this->assertSame( 'public', BLT_Documents_Access::sanitize_level( 'inherit', false ) );
		$this->assertArrayNotHasKey( 'inherit', BLT_Documents_Access::levels( false ) );
	}

	public function test_sanitize_roles() {
		$this->assertSame( 'editor,blt_board_member', BLT_Documents_Access::sanitize_roles( array( 'editor', 'nope', 'blt_board_member', 'editor' ) ) );
		$this->assertSame( 'editor', BLT_Documents_Access::sanitize_roles( ' editor , nope,' ) );
		$this->assertSame( '', BLT_Documents_Access::sanitize_roles( null ) );
		$this->assertSame( array( 'a', 'b' ), BLT_Documents_Access::roles_array( 'a, b,,a' ) );
	}

	public function test_describe() {
		$this->assertSame( 'Roles: Board Member', BLT_Documents_Access::describe( array( 'level' => 'roles', 'roles' => array( 'blt_board_member' ) ) ) );
		$this->assertSame( 'Document managers only', BLT_Documents_Access::describe( array( 'level' => 'roles', 'roles' => array() ) ) );
		$this->assertSame( 'Public', BLT_Documents_Access::describe( array( 'level' => 'public' ) ) );
	}

	/**
	 * History needs view access first, then the mode or the capability.
	 */
	public function test_history() {
		$open   = $this->file( 1, array( 'history_access' => 'viewers' ) );
		$closed = $this->file( 2 );
		$locked = $this->file( 3, array( 'history_access' => 'viewers', 'access' => 'logged_in' ) );

		$this->assertTrue( BLT_Documents_Access::user_can_view_history( $open ) );
		$this->assertFalse( BLT_Documents_Access::user_can_view_history( $closed ) );
		$this->assertFalse( BLT_Documents_Access::user_can_view_history( $locked ) );

		$GLOBALS['blt_test_options']['blt_documents_settings'] = array( 'history_access_default' => 'viewers' );
		$this->assertTrue( BLT_Documents_Access::user_can_view_history( $closed ) );

		$GLOBALS['blt_test_options'] = array();
		$GLOBALS['blt_test_user']    = blt_test_user( array( 'blt_board_member' ), array( 'blt_view_document_history' ) );
		$this->assertTrue( BLT_Documents_Access::user_can_view_history( $closed ) );
		$this->assertFalse( BLT_Documents_Access::user_can_view_history( $closed, 0 ) );
	}

	public function test_filter_viewable() {
		$this->folder( 1, 0, array( 'access' => 'logged_in' ) );
		$rows = array(
			$this->file( 1, array( 'folder_id' => 1 ) ),
			$this->file( 2 ),
			$this->file( 3, array( 'status' => 'draft' ) ),
			$this->file( 4, array( 'status' => 'trashed' ) ),
		);

		$this->assertSame( array( 2 ), array_column( BLT_Documents_Access::filter_viewable( $rows ), 'id' ) );

		$GLOBALS['blt_test_user'] = blt_test_user( array( 'administrator' ), array( 'blt_manage_documents' ) );
		$this->assertSame( array( 1, 2, 3 ), array_column( BLT_Documents_Access::filter_viewable( $rows ), 'id' ) );
	}
}
