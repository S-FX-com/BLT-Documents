<?php
/**
 * Folders data-access layer.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD for the {prefix}blt_documents_folders table.
 */
class BLT_Documents_Folders {

	/**
	 * Request cache for map(), per table (the table changes with the blog on
	 * multisite).
	 *
	 * @var array<string,array<int,object>>
	 */
	private static $map = array();

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		return BLT_Documents_Schema::folders_table();
	}

	/**
	 * Create a folder.
	 *
	 * @param string $name       Display name.
	 * @param int    $parent_id  Parent folder id (0 = top level).
	 * @param int    $sort_order Sort order.
	 * @return int New folder id (0 on failure, including an unknown parent).
	 */
	public static function create( $name, $parent_id = 0, $sort_order = 0 ) {
		global $wpdb;

		$name      = sanitize_text_field( $name );
		$parent_id = absint( $parent_id );

		if ( '' === trim( $name ) || ( $parent_id && ! self::get( $parent_id ) ) ) {
			return 0;
		}

		$data = array(
			'parent_id'  => $parent_id,
			'name'       => mb_substr( $name, 0, 191 ),
			'slug'       => self::unique_slug( $name, $parent_id ),
			'sort_order' => (int) $sort_order,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$id = $wpdb->insert( self::table(), $data ) ? (int) $wpdb->insert_id : 0;
		self::flush();

		return $id;
	}

	/**
	 * Update a folder.
	 *
	 * Renaming never changes the slug, because shortcodes refer to it; the slug
	 * changes only when 'slug' is passed (made unique among its siblings).
	 *
	 * @param int                 $id     Folder id.
	 * @param array<string,mixed> $fields Fields to change (name, slug, parent_id,
	 *                                    sort_order, access, access_roles).
	 * @return bool False, saving nothing, when a value is invalid: an unknown
	 *              access level, a parent that does not exist or lies inside this
	 *              folder, or a move to a parent where the slug is taken.
	 */
	public static function update( $id, array $fields ) {
		global $wpdb;

		$id   = absint( $id );
		$data = array();

		if ( isset( $fields['name'] ) ) {
			$name = sanitize_text_field( $fields['name'] );

			if ( '' === trim( $name ) ) {
				return false;
			}

			$data['name'] = mb_substr( $name, 0, 191 );
		}

		if ( isset( $fields['parent_id'] ) ) {
			$parent = absint( $fields['parent_id'] );

			if ( $parent && ( ! self::get( $parent ) || in_array( $parent, self::descendant_ids( $id ), true ) ) ) {
				return false;
			}

			$data['parent_id'] = $parent;
		}

		if ( isset( $fields['slug'] ) || isset( $data['parent_id'] ) ) {
			$folder = self::get( $id );

			if ( ! $folder ) {
				return false;
			}

			$parent = isset( $data['parent_id'] ) ? $data['parent_id'] : (int) $folder->parent_id;

			if ( isset( $fields['slug'] ) ) {
				$slug         = sanitize_title( $fields['slug'] );
				$data['slug'] = self::unique_slug( '' !== $slug ? $slug : $folder->name, $parent, $id );
			} elseif ( self::slug_taken( $folder->slug, $parent, $id ) ) {
				return false;
			}
		}

		if ( isset( $fields['access'] ) ) {
			if ( ! BLT_Documents_Access::is_level( $fields['access'] ) ) {
				return false;
			}

			$data['access'] = $fields['access'];
		}

		if ( isset( $fields['access_roles'] ) ) {
			$data['access_roles'] = BLT_Documents_Access::sanitize_roles( $fields['access_roles'] );
		}

		if ( isset( $fields['sort_order'] ) ) {
			$data['sort_order'] = (int) $fields['sort_order'];
		}

		if ( empty( $data ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$updated = $wpdb->update( self::table(), $data, array( 'id' => $id ) );
		self::flush();

		return false !== $updated;
	}

	/**
	 * Get a folder row by id.
	 *
	 * @param int $id Folder id.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $id ) ) );
	}

	/**
	 * Get a folder by slug (optionally within a parent).
	 *
	 * @param string $slug      Folder slug.
	 * @param int    $parent_id Parent id.
	 * @return object|null
	 */
	public static function get_by_slug( $slug, $parent_id = 0 ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE slug = %s AND parent_id = %d LIMIT 1", sanitize_title( $slug ), absint( $parent_id ) ) );
	}

	/**
	 * All folders, ordered for display.
	 *
	 * @return array<int,object>
	 */
	public static function all() {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY sort_order ASC, name ASC" );

		return $rows ? $rows : array();
	}

	/**
	 * All folders keyed by id, in display order. Cached for the request.
	 *
	 * @return array<int,object>
	 */
	public static function map() {
		$table = self::table();

		if ( ! isset( self::$map[ $table ] ) ) {
			self::$map[ $table ] = array();

			foreach ( self::all() as $folder ) {
				self::$map[ $table ][ (int) $folder->id ] = $folder;
			}
		}

		return self::$map[ $table ];
	}

	/**
	 * Drop the map() cache.
	 *
	 * @return void
	 */
	public static function flush() {
		self::$map = array();
	}

	/**
	 * Folders as a nested tree.
	 *
	 * Every folder appears exactly once: one whose parent is missing, or that is
	 * part of a loop, is listed at the top level so it can be seen and repaired.
	 *
	 * @return array<int,array{folder:object,children:array}>
	 */
	public static function tree() {
		$map      = self::map();
		$children = self::children_map();
		$seen     = array();
		$tree     = array();

		foreach ( $map as $id => $folder ) {
			if ( ! isset( $map[ (int) $folder->parent_id ] ) ) {
				$tree[] = self::branch( $id, $children, $seen );
			}
		}

		// Only members of a loop, and folders below one, are still unseen.
		foreach ( $map as $id => $folder ) {
			if ( ! isset( $seen[ $id ] ) ) {
				$tree[] = self::branch( $id, $children, $seen );
			}
		}

		return $tree;
	}

	/**
	 * The tree as a flat list in display order, for selects and tables.
	 *
	 * @return array<int,array{folder:object,depth:int}>
	 */
	public static function flat_tree() {
		return self::flatten( self::tree(), 0 );
	}

	/**
	 * A folder and everything below it.
	 *
	 * @param int $id Folder id.
	 * @return array<int,int> Folder ids, starting with $id.
	 */
	public static function descendant_ids( $id ) {
		$children = self::children_map();
		$found    = array( absint( $id ) => true );
		$queue    = array( absint( $id ) );

		while ( $queue ) {
			$parent = array_shift( $queue );

			foreach ( isset( $children[ $parent ] ) ? $children[ $parent ] : array() as $child ) {
				if ( ! isset( $found[ $child ] ) ) {
					$found[ $child ] = true;
					$queue[]         = $child;
				}
			}
		}

		return array_keys( $found );
	}

	/**
	 * A folder's ancestors, topmost first, without the folder itself.
	 *
	 * @param int $id Folder id.
	 * @return array<int,object>
	 */
	public static function ancestors( $id ) {
		$map  = self::map();
		$id   = absint( $id );
		$seen = array( $id => true );
		$out  = array();

		while ( isset( $map[ $id ] ) ) {
			$id = (int) $map[ $id ]->parent_id;

			if ( isset( $seen[ $id ] ) || ! isset( $map[ $id ] ) ) {
				break;
			}

			$seen[ $id ] = true;
			array_unshift( $out, $map[ $id ] );
		}

		return $out;
	}

	/**
	 * Slug path of a folder, e.g. "governance/bylaws".
	 *
	 * @param int $id Folder id.
	 * @return string '' when the folder does not exist.
	 */
	public static function path( $id ) {
		$map = self::map();
		$id  = absint( $id );

		if ( ! isset( $map[ $id ] ) ) {
			return '';
		}

		return implode( '/', wp_list_pluck( array_merge( self::ancestors( $id ), array( $map[ $id ] ) ), 'slug' ) );
	}

	/**
	 * Find the folder a shortcode refers to.
	 *
	 * @param int|string $ref Folder id, slug path ("parent/child"), or bare slug.
	 *                        A number that is no folder's id is tried as a slug.
	 *                        A bare slug prefers a top-level folder.
	 * @return object|null
	 */
	public static function resolve( $ref ) {
		$map = self::map();
		$ref = trim( (string) $ref, " \t\n\r/" );

		if ( ctype_digit( $ref ) && isset( $map[ (int) $ref ] ) ) {
			return $map[ (int) $ref ];
		}

		$segments = array_filter( array_map( 'sanitize_title', explode( '/', $ref ) ), 'strlen' );

		if ( ! $segments ) {
			return null;
		}

		$path  = implode( '/', $segments );
		$match = null;

		foreach ( $map as $id => $folder ) {
			if ( 1 === count( $segments ) ) {
				if ( $folder->slug !== $path ) {
					continue;
				}

				if ( 0 === (int) $folder->parent_id ) {
					return $folder;
				}

				$match = null === $match ? $folder : $match;
			} elseif ( self::path( $id ) === $path ) {
				return $folder;
			}
		}

		return $match;
	}

	/**
	 * Whether a folder has subfolders.
	 *
	 * @param int $id Folder id.
	 * @return bool
	 */
	public static function has_children( $id ) {
		$children = self::children_map();

		return ! empty( $children[ absint( $id ) ] );
	}

	/**
	 * Delete a folder.
	 *
	 * Refuses while it has subfolders, which would be cut off from the tree and
	 * from the lock they inherit. Does not touch its files — callers must
	 * reassign them or block deletion of non-empty folders.
	 *
	 * @param int $id Folder id.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;

		if ( self::has_children( $id ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = $wpdb->delete( self::table(), array( 'id' => absint( $id ) ) );
		self::flush();

		return false !== $deleted;
	}

	/**
	 * Child folder ids by parent id, in display order.
	 *
	 * @return array<int,array<int,int>>
	 */
	private static function children_map() {
		$children = array();

		foreach ( self::map() as $id => $folder ) {
			$children[ (int) $folder->parent_id ][] = $id;
		}

		return $children;
	}

	/**
	 * Build one branch of the tree.
	 *
	 * @param int                       $id       Folder id.
	 * @param array<int,array<int,int>> $children Result of children_map().
	 * @param array<int,bool>           $seen     Folders already placed (updated).
	 * @return array{folder:object,children:array}
	 */
	private static function branch( $id, array $children, array &$seen ) {
		$map         = self::map();
		$seen[ $id ] = true;
		$nodes       = array();

		foreach ( isset( $children[ $id ] ) ? $children[ $id ] : array() as $child ) {
			if ( ! isset( $seen[ $child ] ) ) {
				$nodes[] = self::branch( $child, $children, $seen );
			}
		}

		return array(
			'folder'   => $map[ $id ],
			'children' => $nodes,
		);
	}

	/**
	 * Flatten tree nodes depth-first.
	 *
	 * @param array<int,array{folder:object,children:array}> $nodes Tree nodes.
	 * @param int                                            $depth Their depth.
	 * @return array<int,array{folder:object,depth:int}>
	 */
	private static function flatten( array $nodes, $depth ) {
		$out = array();

		foreach ( $nodes as $node ) {
			$out[] = array(
				'folder' => $node['folder'],
				'depth'  => $depth,
			);
			$out   = array_merge( $out, self::flatten( $node['children'], $depth + 1 ) );
		}

		return $out;
	}

	/**
	 * Build a slug unique within the parent folder.
	 *
	 * @param string $name       Source name.
	 * @param int    $parent_id  Parent id.
	 * @param int    $exclude_id Folder id to exclude (for updates).
	 * @return string
	 */
	private static function unique_slug( $name, $parent_id, $exclude_id = 0 ) {
		$base = sanitize_title( $name );
		$base = BLT_Documents_Files::fit_slug( '' !== $base ? $base : 'folder' );
		$slug = $base;

		$n = 2;

		while ( self::slug_taken( $slug, $parent_id, $exclude_id ) ) {
			$slug = BLT_Documents_Files::fit_slug( $base, '-' . $n );
			++$n;
		}

		return $slug;
	}

	/**
	 * Whether another folder with the same parent uses a slug.
	 *
	 * @param string $slug       Slug.
	 * @param int    $parent_id  Parent id.
	 * @param int    $exclude_id Folder id to ignore.
	 * @return bool
	 */
	private static function slug_taken( $slug, $parent_id, $exclude_id ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s AND parent_id = %d AND id <> %d LIMIT 1", $slug, absint( $parent_id ), absint( $exclude_id ) ) );
	}
}
