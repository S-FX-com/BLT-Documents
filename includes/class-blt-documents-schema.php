<?php
/**
 * Custom database schema (folders / files / versions).
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and upgrades the three custom tables that back the plugin.
 *
 * Version history needs real relational structure, so this uses dedicated
 * wpdb tables (dbDelta) rather than CPT meta.
 */
class BLT_Documents_Schema {

	/**
	 * Schema version. Bump when the CREATE TABLE definitions change.
	 */
	const DB_VERSION = '1.1.0';

	/**
	 * Option storing the installed schema version.
	 */
	const DB_VERSION_OPTION = 'blt_documents_db_version';

	/**
	 * Fully-qualified folders table name.
	 *
	 * @return string
	 */
	public static function folders_table() {
		global $wpdb;
		return $wpdb->prefix . 'blt_documents_folders';
	}

	/**
	 * Fully-qualified files table name.
	 *
	 * @return string
	 */
	public static function files_table() {
		global $wpdb;
		return $wpdb->prefix . 'blt_documents_files';
	}

	/**
	 * Fully-qualified versions table name.
	 *
	 * @return string
	 */
	public static function versions_table() {
		global $wpdb;
		return $wpdb->prefix . 'blt_documents_versions';
	}

	/**
	 * Create or upgrade all tables. Idempotent (dbDelta diffs the schema).
	 *
	 * The stored version only advances once the new columns exist and the data
	 * steps ran, so an ALTER or a repair that fails is retried instead of being
	 * recorded as done.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		// One upgrade at a time: two backfills in parallel could pick the same
		// slug. '0' means another request holds the lock and will finish the job;
		// null means the server has no advisory locks, so just carry on. The
		// timeout is zero because this also runs on 'init': a visitor must not
		// wait for somebody else's upgrade.
		$lock = $wpdb->prefix . 'blt_documents_upgrade';

		if ( '0' === self::advisory_lock( 'SELECT GET_LOCK(%s, 0)', $lock ) ) {
			return;
		}

		$previous = (string) get_option( self::DB_VERSION_OPTION, '' );

		self::create_tables();

		if ( self::has_column( self::files_table(), 'slug' ) && self::has_column( self::folders_table(), 'access' ) ) {
			$repaired = true;

			if ( '' !== $previous && version_compare( $previous, '1.1.0', '<' ) ) {
				$repaired = self::repair_references();
			}

			self::backfill_slugs();

			if ( $repaired ) {
				update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
			}
		}

		self::advisory_lock( 'SELECT RELEASE_LOCK(%s)', $lock );
	}

	/**
	 * Run dbDelta for the three tables.
	 *
	 * @return void
	 */
	private static function create_tables() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$folders         = self::folders_table();
		$files           = self::files_table();
		$versions        = self::versions_table();

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta(
			"CREATE TABLE {$folders} (
				id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
				parent_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				name VARCHAR(191) NOT NULL,
				slug VARCHAR(191) NOT NULL,
				sort_order INT NOT NULL DEFAULT 0,
				access VARCHAR(20) NOT NULL DEFAULT 'inherit',
				access_roles VARCHAR(500) NOT NULL DEFAULT '',
				created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
				KEY parent_idx (parent_id),
				UNIQUE KEY parent_slug (parent_id, slug)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$files} (
				id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
				folder_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				title VARCHAR(255) NOT NULL,
				slug VARCHAR(191) NOT NULL DEFAULT '',
				description TEXT NULL,
				file_type VARCHAR(64) NOT NULL DEFAULT '',
				current_version_id BIGINT UNSIGNED DEFAULT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'published',
				sort_order INT NOT NULL DEFAULT 0,
				access VARCHAR(20) NOT NULL DEFAULT 'inherit',
				access_roles VARCHAR(500) NOT NULL DEFAULT '',
				history_access VARCHAR(20) NOT NULL DEFAULT 'default',
				created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NULL,
				KEY slug_idx (slug),
				KEY folder_idx (folder_id),
				KEY status_idx (status),
				KEY file_type_idx (file_type)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$versions} (
				id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
				file_id BIGINT UNSIGNED NOT NULL,
				version_number INT UNSIGNED NOT NULL DEFAULT 1,
				r2_key VARCHAR(512) NOT NULL,
				original_filename VARCHAR(255) NOT NULL DEFAULT '',
				mime_type VARCHAR(128) NOT NULL DEFAULT '',
				file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
				sha256 CHAR(64) NOT NULL DEFAULT '',
				uploaded_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				notes TEXT,
				created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
				KEY file_idx (file_id),
				UNIQUE KEY file_version (file_id, version_number)
			) {$charset_collate};"
		);
	}

	/**
	 * Give every file without a slug a unique one derived from its title.
	 *
	 * Idempotent: rows that already have a slug are never touched, so existing
	 * share links keep working, and a run with nothing to do writes nothing.
	 *
	 * The work is linear in the number of rows. The slugs in use are read once
	 * and the next free suffix is remembered per title, so 5,000 documents all
	 * called "Meeting Minutes" cost two queries each rather than one probe for
	 * every suffix already handed out.
	 *
	 * @return void
	 */
	private static function backfill_slugs() {
		global $wpdb;
		$files = self::files_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		$rows = $wpdb->get_results( "SELECT id, title FROM {$files} WHERE slug = '' ORDER BY id ASC" );

		if ( empty( $rows ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		$taken = array_fill_keys( array_map( 'strtolower', (array) $wpdb->get_col( "SELECT slug FROM {$files} WHERE slug <> ''" ) ), true );
		$next  = array();

		foreach ( $rows as $row ) {
			$base = sanitize_title( $row->title );
			$base = BLT_Documents_Files::fit_slug( '' !== $base ? $base : 'document' );

			do {
				$slug = self::next_free_slug( $base, $taken, $next );

				// The set is only a snapshot: a document created by another
				// request since it was read must not end up sharing a link.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
				$clash = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$files} WHERE slug = %s LIMIT 1", $slug ) );
			} while ( $clash );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$files,
				array( 'slug' => $slug ),
				array(
					'id'   => (int) $row->id,
					'slug' => '',
				)
			);
		}
	}

	/**
	 * Pick the first unused slug for a base and reserve it.
	 *
	 * Same sequence as BLT_Documents_Files::unique_slug() (base, base-2,
	 * base-3, ...), with the same shortening of long bases, but answered from
	 * memory.
	 *
	 * @param string             $base  Sanitized, fitted slug.
	 * @param array<string,bool> $taken Slugs in use, lower-cased (added to).
	 * @param array<string,int>  $next  Next suffix to try per base (updated).
	 * @return string
	 */
	private static function next_free_slug( $base, array &$taken, array &$next ) {
		$n    = isset( $next[ $base ] ) ? $next[ $base ] : 1;
		$slug = 1 === $n ? $base : BLT_Documents_Files::fit_slug( $base, '-' . $n );

		while ( isset( $taken[ strtolower( $slug ) ] ) ) {
			++$n;
			$slug = BLT_Documents_Files::fit_slug( $base, '-' . $n );
		}

		$next[ $base ]                = $n + 1;
		$taken[ strtolower( $slug ) ] = true;

		return $slug;
	}

	/**
	 * Move rows that point at a deleted folder to the top level.
	 *
	 * Runs once, when upgrading from a schema without permission locks. From
	 * 1.1.0 on, a reference to a missing folder locks the document (see
	 * BLT_Documents_Access). Before that every published document was public, so
	 * without this an old dangling reference would hide a document that is
	 * public today.
	 *
	 * The statement is a plain subquery on purpose: the multi-table
	 * "UPDATE ... LEFT JOIN ... SET" form is MySQL-only, and the SQLite
	 * integration accepts it and changes nothing.
	 *
	 * @return bool False when the statement failed, so the upgrade is retried.
	 */
	private static function repair_references() {
		global $wpdb;
		$files   = self::files_table();
		$folders = self::folders_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names only.
		$moved   = $wpdb->query( "UPDATE {$files} SET folder_id = 0 WHERE folder_id > 0 AND folder_id NOT IN (SELECT id FROM {$folders})" );
		$orphans = $wpdb->get_results( "SELECT c.id, c.slug FROM {$folders} c LEFT JOIN {$folders} p ON p.id = c.parent_id WHERE c.parent_id > 0 AND p.id IS NULL" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( (array) $orphans as $orphan ) {
			// Passing the slug re-uniques it among the top-level folders.
			BLT_Documents_Folders::update(
				$orphan->id,
				array(
					'parent_id' => 0,
					'slug'      => $orphan->slug,
				)
			);
		}

		return false !== $moved;
	}

	/**
	 * Whether a table has a column.
	 *
	 * @param string $table  Table name.
	 * @param string $column Column name.
	 * @return bool
	 */
	private static function has_column( $table, $column ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		return null !== $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
	}

	/**
	 * Take or release a MySQL advisory lock.
	 *
	 * @param string $sql  Statement with one %s placeholder.
	 * @param string $name Lock name.
	 * @return string|null '1', '0', or null when unsupported.
	 */
	private static function advisory_lock( $sql, $name ) {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Constant statements from install().
		$result = $wpdb->get_var( $wpdb->prepare( $sql, substr( $name, -64 ) ) );
		$wpdb->suppress_errors( $suppress );

		return $result;
	}

	/**
	 * Re-run install() when the stored schema version is stale.
	 *
	 * Hooked on 'init' so file-copy plugin updates (which never fire the
	 * activation hook) still pick up schema changes.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Drop all tables and the version option (used by uninstall, opt-in).
	 *
	 * @return void
	 */
	public static function drop() {
		global $wpdb;

		$versions = self::versions_table();
		$files    = self::files_table();
		$folders  = self::folders_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$versions}" );
		$wpdb->query( "DROP TABLE IF EXISTS {$files}" );
		$wpdb->query( "DROP TABLE IF EXISTS {$folders}" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		delete_option( self::DB_VERSION_OPTION );
	}
}
