<?php
/**
 * Tests for the pure helpers of BLT_Documents_Render.
 *
 * @package Blt_Documents
 */

/**
 * @covers BLT_Documents_Render
 */
class Test_BLT_Documents_Render extends BLT_Documents_Test_Case {

	public function test_list_defaults() {
		$this->assertSame(
			array(
				'folder'     => '',
				'view'       => 'table',
				'type'       => '',
				'subfolders' => false,
				'orderby'    => 'updated_at',
				'order'      => 'DESC',
				'limit'      => 50,
				'versions'   => 'auto',
				'locked'     => 'hide',
				'search'     => false,
			),
			BLT_Documents_Render::normalize_atts( '' )
		);
	}

	public function test_list_values_are_whitelisted() {
		$atts = BLT_Documents_Render::normalize_atts(
			array(
				'view'     => 'grid',
				'orderby'  => 'id; DROP',
				'order'    => 'sideways',
				'versions' => 'always',
				'locked'   => 'yes',
				'limit'    => '-3',
			)
		);

		$this->assertSame( 'table', $atts['view'] );
		$this->assertSame( 'updated_at', $atts['orderby'] );
		$this->assertSame( 'DESC', $atts['order'] );
		$this->assertSame( 'auto', $atts['versions'] );
		$this->assertSame( 'hide', $atts['locked'] );
		$this->assertSame( 50, $atts['limit'] );
	}

	public function test_list_accepts_valid_values() {
		$atts = BLT_Documents_Render::normalize_atts(
			array(
				'folder'     => ' governance/bylaws ',
				'view'       => 'CARDS',
				'subfolders' => 'Yes',
				'order'      => 'asc',
				'locked'     => 'show',
				'search'     => '1',
				'limit'      => '9999',
			)
		);

		$this->assertSame( 'governance/bylaws', $atts['folder'] );
		$this->assertSame( 'cards', $atts['view'] );
		$this->assertTrue( $atts['subfolders'] );
		$this->assertSame( 'ASC', $atts['order'] );
		$this->assertSame( 'show', $atts['locked'] );
		$this->assertTrue( $atts['search'] );
		$this->assertSame( 500, $atts['limit'] );
	}

	public function test_tree_is_not_cut_short_unless_asked() {
		$this->assertSame( 500, BLT_Documents_Render::normalize_atts( array( 'view' => 'tree' ) )['limit'] );
		$this->assertSame(
			5,
			BLT_Documents_Render::normalize_atts(
				array(
					'view'  => 'tree',
					'limit' => '5',
				)
			)['limit']
		);
	}

	public function test_single_atts() {
		$atts = BLT_Documents_Render::normalize_atts(
			array(
				'id'    => '12abc',
				'slug'  => 'By Laws',
				'view'  => 'table',
				'label' => '<b>Read</b>',
			),
			'blt_document'
		);

		$this->assertSame( 12, $atts['id'] );
		$this->assertSame( 'by-laws', $atts['slug'] );
		$this->assertSame( 'button', $atts['view'] );
		$this->assertSame( 'Read', $atts['label'] );
		$this->assertSame( 'auto', $atts['versions'] );
	}

	public function test_extension() {
		$this->assertSame( 'PDF', BLT_Documents_Render::extension( 'a.b.pdf' ) );
		$this->assertSame( '', BLT_Documents_Render::extension( 'README' ) );
		$this->assertSame( '', BLT_Documents_Render::extension( 'x.<script>' ) );
	}

	public function test_prune_tree_drops_empty_branches() {
		$this->folder( 1 );
		$this->folder( 2, 1 );
		$this->folder( 3, 2 );
		$this->folder( 4 );
		$this->folder( 5, 1 );

		$tree = BLT_Documents_Render::prune_tree( BLT_Documents_Folders::tree(), array( 3 => array( 'a', 'b' ) ) );

		$this->assertCount( 1, $tree );
		$this->assertSame( 2, $tree[0]['count'] );
		$this->assertCount( 1, $tree[0]['children'] );
		$this->assertSame( array( 'a', 'b' ), $tree[0]['children'][0]['children'][0]['items'] );
		$this->assertSame( array(), BLT_Documents_Render::prune_tree( BLT_Documents_Folders::tree(), array() ) );
	}

	public function test_find_node() {
		$this->folder( 1 );
		$this->folder( 2, 1 );

		$node = BLT_Documents_Render::find_node( BLT_Documents_Folders::tree(), 2 );

		$this->assertSame( 2, (int) $node['folder']->id );
		$this->assertNull( BLT_Documents_Render::find_node( BLT_Documents_Folders::tree(), 9 ) );
	}
}
