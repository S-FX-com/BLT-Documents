<?php
/**
 * Files data-access layer.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD for the {prefix}blt_documents_files table.
 */
class BLT_Documents_Files {

	const STATUSES = array( 'published', 'draft', 'trashed' );

	/**
	 * Width of the indexed slug columns (files and folders).
	 */
	const SLUG_MAX_LENGTH = 191;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		return BLT_Documents_Schema::files_table();
	}

	/**
	 * Create a file record (no version yet).
	 *
	 * Refuses a folder that does not exist and an unknown access level, rather
	 * than storing something looser than the caller asked for.
	 *
	 * @param array<string,mixed> $data title, slug (default: from the title),
	 *                                  description, folder_id, file_type, status,
	 *                                  sort_order, access, access_roles,
	 *                                  history_access.
	 * @return int New file id (0 on failure).
	 */
	public static function create( array $data ) {
		global $wpdb;

		$title = isset( $data['title'] ) ? sanitize_text_field( $data['title'] ) : '';

		if ( '' === trim( $title ) ) {
			return 0;
		}

		$status = isset( $data['status'] ) && in_array( $data['status'], self::STATUSES, true )
			? $data['status']
			: 'published';

		$folder_id = isset( $data['folder_id'] ) ? absint( $data['folder_id'] ) : 0;
		$access    = isset( $data['access'] ) && '' !== $data['access'] ? $data['access'] : BLT_Documents_Access::INHERIT;

		if ( ! self::folder_exists( $folder_id ) || ! BLT_Documents_Access::is_level( $access ) ) {
			return 0;
		}

		$slug = isset( $data['slug'] ) ? sanitize_title( $data['slug'] ) : '';

		$row = array(
			'folder_id'      => $folder_id,
			'title'          => mb_substr( $title, 0, 255 ),
			'slug'           => self::unique_slug( '' !== $slug ? $slug : $title ),
			'description'    => isset( $data['description'] ) ? sanitize_textarea_field( $data['description'] ) : '',
			'file_type'      => isset( $data['file_type'] ) ? mb_substr( sanitize_text_field( $data['file_type'] ), 0, 64 ) : '',
			'status'         => $status,
			'sort_order'     => isset( $data['sort_order'] ) ? (int) $data['sort_order'] : 0,
			'access'         => $access,
			'access_roles'   => isset( $data['access_roles'] ) ? BLT_Documents_Access::sanitize_roles( $data['access_roles'] ) : '',
			'history_access' => BLT_Documents_Access::sanitize_history( isset( $data['history_access'] ) ? $data['history_access'] : '' ),
			'created_at'     => current_time( 'mysql' ),
			'updated_at'     => current_time( 'mysql' ),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $wpdb->insert( self::table(), $row ) ) {
			return 0;
		}

		$id = (int) $wpdb->insert_id;
		self::settle_slug( $id, $row['slug'] );

		return $id;
	}

	/**
	 * Update mutable file fields.
	 *
	 * Changing the title leaves the slug alone, so share links survive a rename.
	 * A slug that is passed is made unique; an empty one is rebuilt from the
	 * title.
	 *
	 * @param int                 $id     File id.
	 * @param array<string,mixed> $fields Fields to change (same keys as create()).
	 * @return bool False when nothing valid was passed, or the folder or access
	 *              level is invalid (nothing is saved in that case).
	 */
	public static function update( $id, array $fields ) {
		global $wpdb;

		$data = array();

		if ( isset( $fields['title'] ) ) {
			$title = sanitize_text_field( $fields['title'] );

			if ( '' === trim( $title ) ) {
				return false;
			}

			$data['title'] = mb_substr( $title, 0, 255 );
		}

		if ( isset( $fields['slug'] ) ) {
			$slug = sanitize_title( $fields['slug'] );

			if ( '' === $slug && isset( $data['title'] ) ) {
				$slug = $data['title'];
			} elseif ( '' === $slug ) {
				$file = self::get( $id );
				$slug = $file ? $file->title : '';
			}

			$data['slug'] = self::unique_slug( $slug, $id );
		}

		if ( isset( $fields['description'] ) ) {
			$data['description'] = sanitize_textarea_field( $fields['description'] );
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

		if ( isset( $fields['history_access'] ) ) {
			$data['history_access'] = BLT_Documents_Access::sanitize_history( $fields['history_access'] );
		}

		if ( isset( $fields['file_type'] ) ) {
			$data['file_type'] = mb_substr( sanitize_text_field( $fields['file_type'] ), 0, 64 );
		}

		if ( isset( $fields['folder_id'] ) ) {
			$data['folder_id'] = absint( $fields['folder_id'] );

			if ( ! self::folder_exists( $data['folder_id'] ) ) {
				return false;
			}
		}

		if ( isset( $fields['status'] ) && in_array( $fields['status'], self::STATUSES, true ) ) {
			$data['status'] = $fields['status'];
		}

		if ( isset( $fields['sort_order'] ) ) {
			$data['sort_order'] = (int) $fields['sort_order'];
		}

		if ( empty( $data ) ) {
			return false;
		}

		$data['updated_at'] = current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false !== $wpdb->update( self::table(), $data, array( 'id' => absint( $id ) ) );
	}

	/**
	 * Point a file at a new current version and bump updated_at.
	 *
	 * Refuses a version that belongs to another file.
	 *
	 * @param int $file_id    File id.
	 * @param int $version_id Version id.
	 * @return bool
	 */
	public static function set_current_version( $file_id, $version_id ) {
		global $wpdb;

		$version = BLT_Documents_Versions::get( $version_id );

		if ( ! $version || absint( $file_id ) !== (int) $version->file_id ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false !== $wpdb->update(
			self::table(),
			array(
				'current_version_id' => absint( $version_id ),
				'updated_at'         => current_time( 'mysql' ),
			),
			array( 'id' => absint( $file_id ) )
		);
	}

	/**
	 * Get a file row by id.
	 *
	 * @param int $id File id.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $id ) ) );
	}

	/**
	 * Get a non-trashed file by its slug.
	 *
	 * @param string $slug File slug.
	 * @return object|null
	 */
	public static function get_by_slug( $slug ) {
		global $wpdb;
		$table = self::table();
		$slug  = sanitize_title( $slug );

		if ( '' === $slug ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE slug = %s AND status <> 'trashed' ORDER BY id ASC LIMIT 1", $slug ) );
	}

	/**
	 * Build a slug that no other file uses, trashed ones included (so restoring
	 * a file never clashes with a link handed out since).
	 *
	 * @param string $base       Source slug or title.
	 * @param int    $exclude_id File id to ignore (the file being updated).
	 * @return string
	 */
	public static function unique_slug( $base, $exclude_id = 0 ) {
		global $wpdb;
		$table = self::table();
		$base  = sanitize_title( $base );
		$base  = self::fit_slug( '' !== $base ? $base : 'document' );
		$slug  = $base;

		for ( $n = 2; ; $n++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
			$taken = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s AND id <> %d LIMIT 1", $slug, absint( $exclude_id ) ) );

			if ( ! $taken ) {
				return $slug;
			}

			$slug = self::fit_slug( $base, '-' . $n );
		}
	}

	/**
	 * Append a suffix to a slug, shortening the slug to fit the column.
	 *
	 * Non-Latin slugs are percent-encoded UTF-8; whole characters are dropped so
	 * no partial sequence is left behind.
	 *
	 * @param string $slug   Sanitized slug.
	 * @param string $suffix ASCII suffix.
	 * @return string
	 */
	public static function fit_slug( $slug, $suffix = '' ) {
		$max = self::SLUG_MAX_LENGTH - strlen( $suffix );

		if ( strlen( $slug ) > $max ) {
			$fitted = '';

			foreach ( (array) preg_split( '//u', rawurldecode( $slug ), -1, PREG_SPLIT_NO_EMPTY ) as $char ) {
				$next = $fitted . strtolower( rawurlencode( $char ) );

				if ( isset( $next[ $max ] ) ) {
					break;
				}

				$fitted = $next;
			}

			$slug = rtrim( $fitted, '-' );
			$slug = '' !== $slug ? $slug : 'document';
		}

		return $slug . $suffix;
	}

	/**
	 * Files in a folder for the admin list (excludes trashed).
	 *
	 * @param int $folder_id Folder id.
	 * @return array<int,object>
	 */
	public static function get_by_folder( $folder_id ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE folder_id = %d AND status <> 'trashed' ORDER BY sort_order ASC, title ASC", absint( $folder_id ) ) );

		return $rows ? $rows : array();
	}

	/**
	 * Trashed files, most recently changed first.
	 *
	 * @return array<int,object>
	 */
	public static function get_trashed() {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE status = 'trashed' ORDER BY updated_at DESC, id DESC" );

		return $rows ? $rows : array();
	}

	/**
	 * Number of non-trashed files directly in each folder.
	 *
	 * @return array<int,int> Folder id => count (folders without files are absent).
	 */
	public static function counts_by_folder() {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		$rows = $wpdb->get_results( "SELECT folder_id, COUNT(*) AS total FROM {$table} WHERE status <> 'trashed' GROUP BY folder_id" );

		return array_map( 'intval', wp_list_pluck( (array) $rows, 'total', 'folder_id' ) );
	}

	/**
	 * Published files (with current-version metadata) for front-end display.
	 *
	 * NOT filtered by permission: pass the rows through
	 * BLT_Documents_Access::filter_viewable() before showing them.
	 *
	 * @param array<string,mixed> $args folder_id (0 = any), folder_ids (int[], may
	 *                                  include 0 for files outside any folder; wins
	 *                                  over folder_id), ids (int[]), file_type,
	 *                                  orderby, order, limit. An empty list means
	 *                                  "no filter", as in WP_Query.
	 * @return array<int,object>
	 */
	public static function for_display( array $args = array() ) {
		global $wpdb;

		$files    = self::table();
		$versions = BLT_Documents_Schema::versions_table();

		$args = wp_parse_args(
			$args,
			array(
				'folder_id'  => 0,
				'folder_ids' => array(),
				'ids'        => array(),
				'file_type'  => '',
				'orderby'    => 'updated_at',
				'order'      => 'DESC',
				'limit'      => 50,
			)
		);

		$where  = "f.status = 'published' AND f.current_version_id IS NOT NULL";
		$params = array();

		$filters = array(
			'f.folder_id' => (array) $args['folder_ids'],
			'f.id'        => (array) $args['ids'],
		);

		if ( empty( $filters['f.folder_id'] ) && absint( $args['folder_id'] ) > 0 ) {
			$filters['f.folder_id'] = array( $args['folder_id'] );
		}

		foreach ( $filters as $column => $ids ) {
			if ( $ids ) {
				$ids    = array_values( array_unique( array_map( 'absint', $ids ) ) );
				$where .= " AND {$column} IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
				$params = array_merge( $params, $ids );
			}
		}

		if ( '' !== (string) $args['file_type'] ) {
			$where   .= ' AND f.file_type = %s';
			$params[] = sanitize_text_field( $args['file_type'] );
		}

		$allowed_orderby = array(
			'updated_at' => 'f.updated_at',
			'title'      => 'f.title',
			'sort_order' => 'f.sort_order',
			'file_type'  => 'f.file_type',
		);

		$orderby = isset( $allowed_orderby[ $args['orderby'] ] ) ? $allowed_orderby[ $args['orderby'] ] : 'f.updated_at';
		$order   = 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';
		$limit   = max( 1, min( 500, absint( $args['limit'] ) ) );

		$sql = "SELECT f.id, f.folder_id, f.title, f.slug, f.description, f.file_type, f.status,
				f.access, f.access_roles, f.history_access, f.current_version_id, f.updated_at,
				v.version_number, v.original_filename, v.mime_type, v.file_size
			FROM {$files} f
			INNER JOIN {$versions} v ON v.id = f.current_version_id AND v.file_id = f.id
			WHERE {$where}
			ORDER BY {$orderby} {$order}, f.title ASC, f.id ASC
			LIMIT %d";

		$params[] = $limit;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );

		return $rows ? $rows : array();
	}

	/**
	 * Soft-delete: move a file to the trashed status (versions/R2 untouched).
	 *
	 * @param int $id File id.
	 * @return bool
	 */
	public static function trash( $id ) {
		return self::update( $id, array( 'status' => 'trashed' ) );
	}

	/**
	 * Restore a trashed file as a draft.
	 *
	 * If its folder is gone, so is any lock it inherited from it. The file then
	 * comes back at the top level, visible to document managers only until
	 * someone chooses an access level.
	 *
	 * @param int $id File id.
	 * @return bool
	 */
	public static function restore( $id ) {
		$file = self::get( $id );

		if ( ! $file || 'trashed' !== $file->status ) {
			return false;
		}

		$fields = array( 'status' => 'draft' );

		if ( ! self::folder_exists( (int) $file->folder_id ) ) {
			$fields['folder_id'] = 0;

			if ( BLT_Documents_Access::INHERIT === $file->access ) {
				$fields['access']       = BLT_Documents_Access::ROLES;
				$fields['access_roles'] = '';
			}
		}

		return self::update( $id, $fields );
	}

	/**
	 * Hard-delete a file row (used only by opt-in uninstall purge).
	 *
	 * @param int $id File id.
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false !== $wpdb->delete( self::table(), array( 'id' => absint( $id ) ) );
	}

	/**
	 * Stable, folder-unique slug for R2 keys (id-prefixed so title edits are safe).
	 *
	 * @param object $file File row.
	 * @return string
	 */
	public static function file_slug( $file ) {
		$title = isset( $file->title ) ? sanitize_title( $file->title ) : '';
		return absint( $file->id ) . ( '' !== $title ? '-' . $title : '' );
	}

	/**
	 * Whether a folder id is usable (0 = no folder).
	 *
	 * @param int $folder_id Folder id.
	 * @return bool
	 */
	private static function folder_exists( $folder_id ) {
		return 0 === $folder_id || null !== BLT_Documents_Folders::get( $folder_id );
	}

	/**
	 * Resolve a slug that two simultaneous create() calls both picked: the later
	 * row takes a new one, so a share link never changes documents.
	 *
	 * @param int    $id   New file id.
	 * @param string $slug Slug it was created with.
	 * @return void
	 */
	private static function settle_slug( $id, $slug ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s AND id < %d LIMIT 1", $slug, $id ) ) ) {
			self::update( $id, array( 'slug' => $slug ) );
		}
	}
}
