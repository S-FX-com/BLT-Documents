<?php
/**
 * Versions data-access layer.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD for the {prefix}blt_documents_versions table.
 *
 * Every version is an immutable record pointing at its own R2 object. Rows are
 * never updated or deleted through the normal admin flow — only appended.
 */
class BLT_Documents_Versions {

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		return BLT_Documents_Schema::versions_table();
	}

	/**
	 * The next version number for a file (1-based, auto-incrementing per file).
	 *
	 * @param int $file_id File id.
	 * @return int
	 */
	public static function next_version_number( $file_id ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		$max = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(version_number) FROM {$table} WHERE file_id = %d", absint( $file_id ) ) );

		return (int) $max + 1;
	}

	/**
	 * Insert a new version record.
	 *
	 * @param array<string,mixed> $data file_id, version_number, r2_key,
	 *                                   original_filename, mime_type, file_size,
	 *                                   sha256, uploaded_by, notes.
	 * @return int New version id (0 on failure).
	 */
	public static function create( array $data ) {
		global $wpdb;

		$row = array(
			'file_id'           => absint( $data['file_id'] ),
			'version_number'    => absint( $data['version_number'] ),
			'r2_key'            => substr( (string) $data['r2_key'], 0, 512 ),
			'original_filename' => self::fit_filename( sanitize_file_name( (string) $data['original_filename'] ) ),
			'mime_type'         => substr( (string) $data['mime_type'], 0, 128 ),
			'file_size'         => isset( $data['file_size'] ) ? absint( $data['file_size'] ) : 0,
			'sha256'            => preg_replace( '/[^a-f0-9]/', '', strtolower( (string) $data['sha256'] ) ),
			'uploaded_by'       => isset( $data['uploaded_by'] ) ? absint( $data['uploaded_by'] ) : get_current_user_id(),
			'notes'             => isset( $data['notes'] ) ? sanitize_textarea_field( (string) $data['notes'] ) : '',
			'created_at'        => current_time( 'mysql' ),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->insert( self::table(), $row ) ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Insert a new version record under the next free number for its file.
	 *
	 * An upload reads its version number before the transfer and uses it after,
	 * so a second upload of the same document that finishes in between takes
	 * that number first and UNIQUE (file_id, version_number) refuses the insert.
	 * Only that case is tried again, with the number that follows; any other
	 * failure is reported at once, to the caller and to the database error log.
	 *
	 * @param array<string,mixed> $data     As for create(); version_number is the
	 *                                      number to try first.
	 * @param int                 $attempts How many numbers to try.
	 * @return int New version id (0 on failure).
	 */
	public static function create_numbered( array $data, $attempts = 5 ) {
		global $wpdb;

		$file_id = absint( $data['file_id'] );

		for ( $try = 1; $try <= $attempts; $try++ ) {
			// A taken number is an expected outcome here, not an error to log.
			$suppressed = $wpdb->suppress_errors( true );
			$id         = self::create( $data );
			$error      = (string) $wpdb->last_error;
			$wpdb->suppress_errors( $suppressed );

			if ( $id ) {
				return $id;
			}

			if ( ! self::get_by_number( $file_id, $data['version_number'] ) ) {
				// Not a taken number. Put back what the database said (the lookup
				// above cleared it) and log it, since it was silenced when it happened.
				if ( '' !== $error ) {
					$wpdb->last_error = $error;
					$wpdb->print_error( $error );
				}

				return 0;
			}

			$data['version_number'] = self::next_version_number( $file_id );
		}

		return 0;
	}

	/**
	 * Shorten a filename to what the original_filename column holds. Pure.
	 *
	 * The column is counted in characters, not bytes, and a name cut in the
	 * middle of a multibyte character is refused by the database. The extension
	 * is kept: a download without one opens in nothing.
	 *
	 * @param string $name Filename.
	 * @param int    $max  Length in characters.
	 * @return string
	 */
	public static function fit_filename( $name, $max = 255 ) {
		$name = (string) $name;
		$max  = max( 1, (int) $max );

		if ( mb_strlen( $name, 'UTF-8' ) <= $max ) {
			return $name;
		}

		$ext  = pathinfo( $name, PATHINFO_EXTENSION );
		$tail = '' !== $ext ? '.' . $ext : '';
		$room = $max - mb_strlen( $tail, 'UTF-8' );

		// Nothing that long is an extension worth keeping at the cost of the name.
		if ( '' === $tail || mb_strlen( $tail, 'UTF-8' ) > 32 || $room < 1 ) {
			return mb_substr( $name, 0, $max, 'UTF-8' );
		}

		// The tail is cut off in bytes on a "." boundary, so the stem stays valid UTF-8.
		$stem = substr( $name, 0, -strlen( $tail ) );

		return mb_substr( $stem, 0, $room, 'UTF-8' ) . $tail;
	}

	/**
	 * Get a version row by id.
	 *
	 * @param int $id Version id.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $id ) ) );
	}

	/**
	 * Get a file's version by its number.
	 *
	 * @param int $file_id        File id.
	 * @param int $version_number Version number.
	 * @return object|null
	 */
	public static function get_by_number( $file_id, $version_number ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE file_id = %d AND version_number = %d", absint( $file_id ), absint( $version_number ) ) );
	}

	/**
	 * All versions for a file, newest first.
	 *
	 * @param int $file_id File id.
	 * @return array<int,object>
	 */
	public static function list_for_file( $file_id ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE file_id = %d ORDER BY version_number DESC", absint( $file_id ) ) );

		return $rows ? $rows : array();
	}

	/**
	 * All versions of several files in one query, newest first per file.
	 *
	 * @param array<int,int> $file_ids File ids.
	 * @return array<int,array<int,object>> File id => its versions. Every id asked
	 *                                      for is present; a file without versions
	 *                                      maps to an empty array.
	 */
	public static function list_for_files( array $file_ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $file_ids ) ) ) );

		if ( ! $ids ) {
			return array();
		}

		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name and %d placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE file_id IN ({$placeholders}) ORDER BY file_id ASC, version_number DESC", $ids ) );

		$by_file = array_fill_keys( $ids, array() );

		foreach ( $rows ? $rows : array() as $row ) {
			$by_file[ (int) $row->file_id ][] = $row;
		}

		return $by_file;
	}

	/**
	 * The storage key of the file uploaded last.
	 *
	 * @return string '' when nothing has been uploaded.
	 */
	public static function latest_key() {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (string) $wpdb->get_var( "SELECT r2_key FROM {$table} ORDER BY id DESC LIMIT 1" );
	}

	/**
	 * Delete every version row for a file (opt-in uninstall purge only).
	 *
	 * @param int $file_id File id.
	 * @return void
	 */
	public static function delete_for_file( $file_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( self::table(), array( 'file_id' => absint( $file_id ) ) );
	}
}
