<?php
/**
 * Admin form handling: every POST from the BLT Documents screens.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Processes admin form submissions (POST, redirect, GET) and shows the notice
 * that reports what happened.
 *
 * Every submission passes through input(), which checks the capability and the
 * nonce before any field is read. The handlers only see its sanitized result.
 */
class BLT_Documents_Admin_Actions {

	const FLASH_PREFIX = 'blt_documents_flash_';

	/**
	 * Hook the handlers.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'handle_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_query_args' ) );
	}

	/**
	 * Let WordPress drop the notice from the address bar, so reloading or
	 * bookmarking a screen does not repeat it.
	 *
	 * @param array<int,string> $args Query args.
	 * @return array<int,string>
	 */
	public static function removable_query_args( $args ) {
		$args[] = 'blt_notice';

		return $args;
	}

	/* ---------------------------------------------------------------------
	 * Dispatch
	 * ------------------------------------------------------------------- */

	/**
	 * Handle the settings form submission.
	 *
	 * @return void
	 */
	public static function handle_settings() {
		if ( ! isset( $_POST['blt_settings_submit'] ) ) {
			return;
		}

		self::require_cap();
		check_admin_referer( 'blt_save_settings', 'blt_settings_nonce' );

		$raw = isset( $_POST['blt_settings'] ) && is_array( $_POST['blt_settings'] )
			? wp_unslash( $_POST['blt_settings'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized per field in Settings::save().
			: array();
		$raw = array_filter( $raw, 'is_scalar' );

		// The Site ID is shown read-only: changing it would orphan stored files.
		unset( $raw['site_id'] );

		$old_base   = BLT_Documents_Links::base();
		$old_mode   = BLT_Documents_Settings::storage_mode();
		$old_place  = BLT_Documents_Settings::storage_place();
		$was_set_up = BLT_Documents_Settings::is_configured();

		$saved = BLT_Documents_Settings::save( $raw );
		BLT_Documents_Settings::ensure_site_id();

		$notice = 'settings_saved';
		$detail = '';

		// save() keeps the stored word when it refuses the new one, so any
		// difference from what was typed means it was refused.
		if ( isset( $raw['link_base'] ) && BLT_Documents_Links::sanitize_base( $raw['link_base'] ) !== BLT_Documents_Links::base() ) {
			$detail = BLT_Documents_Links::base_collision( $raw['link_base'] );
			$notice = '' !== $detail ? 'settings_saved_base_taken' : 'settings_saved_base_rejected';
		} elseif ( BLT_Documents_Links::base() !== $old_base ) {
			$notice = 'settings_saved_base_changed';
		}

		// What happened to storage is said as well, never instead.
		$extra = self::storage_notices( $raw, $saved, $old_mode, $old_place, $was_set_up );

		self::redirect( $notice, array( 'page' => BLT_Documents_Admin::SETTINGS_SLUG ), $detail, array(), $extra );
	}

	/**
	 * Check what a save did to the storage connection.
	 *
	 * @param array<string,string> $raw        Submitted values.
	 * @param array<string,mixed>  $saved      Stored settings.
	 * @param string               $old_mode   Mode before the save.
	 * @param string               $old_place  Bucket or Worker before the save.
	 * @param bool                 $was_set_up Whether the connection was complete.
	 * @return array<int,array{0:string,1:string}> Notice code and detail pairs.
	 */
	private static function storage_notices( array $raw, array $saved, $old_mode, $old_place, $was_set_up ) {
		$notices = array();
		$refused = self::refused_storage_fields( $raw, $saved );

		if ( $refused ) {
			$notices[] = array( 'settings_saved_storage_rejected', implode( ', ', $refused ) );
		}

		$wanted = isset( $raw['storage'] ) && in_array( $raw['storage'], array( 'r2', 'worker' ), true ) ? $raw['storage'] : $old_mode;
		$mode   = BLT_Documents_Settings::storage_mode();

		if ( $wanted !== $mode ) {
			// save() would not leave a working connection for an unfinished one.
			$labels    = self::storage_labels();
			$missing   = BLT_Documents_Settings::missing( BLT_Documents_Settings::all(), $wanted );
			$notices[] = array( 'settings_storage_incomplete', implode( ', ', array_intersect_key( $labels, array_flip( $missing ) ) ) );
		} elseif ( $was_set_up && $mode !== $old_mode ) {
			// Complete is not the same as right. Try it before relying on it.
			$health = BLT_Documents_Storage::health();

			if ( empty( $health['ok'] ) ) {
				BLT_Documents_Settings::set_storage_mode( $old_mode );
				$notices[] = array( 'settings_storage_failed', (string) $health['message'] );

				return $notices;
			}
		}

		$moved = BLT_Documents_Settings::storage_place() !== $old_place || ! $was_set_up;

		if ( $moved && BLT_Documents_Settings::is_configured() ) {
			$key   = BLT_Documents_Versions::latest_key();
			$found = '' === $key ? true : BLT_Documents_Storage::has_object( $key );

			if ( true !== $found ) {
				$notices[] = array( false === $found ? 'settings_storage_files_missing' : 'settings_storage_check_files', '' );
			}
		}

		return $notices;
	}

	/**
	 * What the connection fields are called on the settings screen.
	 *
	 * @return array<string,string>
	 */
	private static function storage_labels() {
		return array(
			'r2_account_id'        => __( 'Account ID', 'blt-documents' ),
			'r2_bucket'            => __( 'Bucket name', 'blt-documents' ),
			'r2_access_key_id'     => __( 'Access Key ID', 'blt-documents' ),
			'r2_secret_access_key' => __( 'Secret Access Key', 'blt-documents' ),
			'worker_url'           => __( 'Worker URL', 'blt-documents' ),
			'worker_secret'        => __( 'Worker Secret', 'blt-documents' ),
		);
	}

	/**
	 * The R2 fields whose typed value was not kept.
	 *
	 * @param array<string,string> $raw   Submitted values.
	 * @param array<string,mixed>  $saved Stored values.
	 * @return array<int,string> Field labels.
	 */
	private static function refused_storage_fields( array $raw, array $saved ) {
		$labels  = self::storage_labels();
		$refused = array();

		if ( isset( $raw['r2_account_id'] ) && '' !== trim( $raw['r2_account_id'] )
			&& '' === BLT_Documents_Settings::parse_account_id( $raw['r2_account_id'] )['account'] ) {
			$refused[] = $labels['r2_account_id'];
		}

		foreach ( array( 'r2_bucket', 'r2_access_key_id' ) as $key ) {
			if ( isset( $raw[ $key ] ) && trim( $raw[ $key ] ) !== (string) $saved[ $key ] ) {
				$refused[] = $labels[ $key ];
			}
		}

		return $refused;
	}

	/**
	 * Dispatch a folder or document submission.
	 *
	 * @return void
	 */
	public static function handle() {
		self::catch_oversized_post();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence check only; input() verifies the nonce before reading anything.
		if ( ! isset( $_POST['blt_documents_action'] ) ) {
			return;
		}

		$in       = self::input();
		$handlers = array(
			'add_folder'    => 'add_folder',
			'edit_folder'   => 'edit_folder',
			'delete_folder' => 'delete_folder',
			'add_file'      => 'add_file',
			'edit_file'     => 'edit_file',
			'replace_file'  => 'replace_file',
			'make_current'  => 'make_current',
			'trash_file'    => 'trash_file',
			'restore_file'  => 'restore_file',
		);

		if ( ! isset( $handlers[ $in['action'] ] ) ) {
			self::redirect( 'unknown_action' );
		}

		call_user_func( array( __CLASS__, $handlers[ $in['action'] ] ), $in );
	}

	/**
	 * Verify the request, then read and sanitize every field a form may send.
	 *
	 * Fields that were not submitted are null, so handlers can tell "left out"
	 * from "emptied".
	 *
	 * @return array<string,mixed>
	 */
	private static function input() {
		self::require_cap();
		check_admin_referer( BLT_Documents_Admin::NONCE_ACTION, BLT_Documents_Admin::NONCE_FIELD );

		$in = array(
			'action'         => isset( $_POST['blt_documents_action'] ) ? sanitize_key( wp_unslash( $_POST['blt_documents_action'] ) ) : '',
			'file_id'        => isset( $_POST['file_id'] ) ? absint( wp_unslash( $_POST['file_id'] ) ) : 0,
			'version_id'     => isset( $_POST['version_id'] ) ? absint( wp_unslash( $_POST['version_id'] ) ) : 0,
			'folder_id'      => isset( $_POST['folder_id'] ) ? absint( wp_unslash( $_POST['folder_id'] ) ) : 0,
			'parent_id'      => isset( $_POST['parent_id'] ) ? absint( wp_unslash( $_POST['parent_id'] ) ) : 0,
			'folder_name'    => isset( $_POST['folder_name'] ) ? sanitize_text_field( wp_unslash( $_POST['folder_name'] ) ) : '',
			'title'          => isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '',
			// Not sanitize_text_field(): it would strip percent-encoded slugs.
			'slug'           => isset( $_POST['slug'] ) ? sanitize_title( wp_unslash( $_POST['slug'] ) ) : null,
			'description'    => isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : null,
			'file_type'      => isset( $_POST['file_type'] ) ? sanitize_text_field( wp_unslash( $_POST['file_type'] ) ) : null,
			'status'         => isset( $_POST['status'] ) && 'published' === $_POST['status'] ? 'published' : 'draft',
			'access'         => isset( $_POST['access'] ) ? sanitize_key( wp_unslash( $_POST['access'] ) ) : null,
			'access_roles'   => isset( $_POST['access_roles'] ) && is_array( $_POST['access_roles'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['access_roles'] ) )
				: array(),
			'history_access' => isset( $_POST['history_access'] ) ? sanitize_key( wp_unslash( $_POST['history_access'] ) ) : null,
			'notes'          => isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '',
			'document'       => null,
		);

		if ( isset( $_FILES['document'] ) && is_array( $_FILES['document'] ) ) {
			$in['document'] = $_FILES['document']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw upload entry; BLT_Documents_Uploader::validate() checks it.
		}

		return $in;
	}

	/**
	 * Stop anyone who may not manage documents.
	 *
	 * @return void
	 */
	private static function require_cap() {
		if ( ! current_user_can( BLT_Documents_Admin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'blt-documents' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Report an upload larger than PHP's post_max_size.
	 *
	 * PHP then discards the whole request body, nonce and action included, so
	 * without this the form would just reappear with no explanation. Nothing is
	 * changed here; it only redirects back with a message.
	 *
	 * @return void
	 */
	private static function catch_oversized_post() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( $_SERVER['REQUEST_METHOD'] ) : '';
		$length = isset( $_SERVER['CONTENT_LENGTH'] ) ? absint( $_SERVER['CONTENT_LENGTH'] ) : 0;

		// phpcs:disable WordPress.Security.NonceVerification -- The body, nonce included, was discarded by PHP; only the screen to return to is read.
		if ( 'post' !== $method || ! empty( $_POST ) || ! $length || ! isset( $_GET['page'] ) || BLT_Documents_Admin::MENU_SLUG !== $_GET['page'] ) {
			return;
		}

		self::require_cap();

		$back = array();

		foreach ( array( 'action', 'file', 'folder' ) as $arg ) {
			if ( isset( $_GET[ $arg ] ) ) {
				$back[ $arg ] = sanitize_key( wp_unslash( $_GET[ $arg ] ) );
			}
		}
		// phpcs:enable

		self::redirect( 'upload_too_large', $back );
	}

	/* ---------------------------------------------------------------------
	 * Folders
	 * ------------------------------------------------------------------- */

	/**
	 * Create a folder.
	 *
	 * @param array<string,mixed> $in Sanitized input.
	 * @return void
	 */
	private static function add_folder( array $in ) {
		$back = array(
			'action' => 'add-folder',
			'folder' => $in['parent_id'],
		);

		self::check_folder_fields( $in, $back );

		$id = BLT_Documents_Folders::create( $in['folder_name'], $in['parent_id'] );

		if ( ! $id ) {
			self::redirect( 'folder_error', $back, '', $in );
		}

		$locked = null === $in['access'] || BLT_Documents_Folders::update(
			$id,
			array(
				'access'       => $in['access'],
				'access_roles' => $in['access_roles'],
			)
		);

		// Never leave a folder behind that is more open than what was asked for.
		if ( ! $locked ) {
			BLT_Documents_Folders::delete( $id );
			self::redirect( 'folder_error', $back, '', $in );
		}

		self::redirect( 'folder_added', array( 'folder' => $id ) );
	}

	/**
	 * Rename, move or re-lock a folder.
	 *
	 * @param array<string,mixed> $in Sanitized input.
	 * @return void
	 */
	private static function edit_folder( array $in ) {
		$folder = self::require_folder( $in['folder_id'] );
		$id     = (int) $folder->id;
		$back   = array(
			'action' => 'edit-folder',
			'folder' => $id,
		);

		self::check_folder_fields( $in, $back );

		if ( in_array( $in['parent_id'], BLT_Documents_Folders::descendant_ids( $id ), true ) ) {
			self::redirect( 'folder_inside_itself', $back, '', $in );
		}

		$fields = array( 'name' => $in['folder_name'] );
		$notice = 'folder_saved';

		if ( (int) $folder->parent_id !== $in['parent_id'] ) {
			$fields['parent_id'] = $in['parent_id'];
			$notice              = 'folder_moved';
			$sibling             = BLT_Documents_Folders::get_by_slug( $folder->slug, $in['parent_id'] );

			// The core refuses a move onto a taken slug unless it may adjust it.
			if ( $sibling && (int) $sibling->id !== $id ) {
				$fields['slug'] = $folder->slug;
			}
		}

		if ( null !== $in['access'] ) {
			$fields['access']       = $in['access'];
			$fields['access_roles'] = $in['access_roles'];
		}

		if ( ! BLT_Documents_Folders::update( $id, $fields ) ) {
			self::redirect( 'folder_error', $back, '', $in );
		}

		self::redirect( $notice, array( 'folder' => $id ) );
	}

	/**
	 * Delete an empty folder.
	 *
	 * @param array<string,mixed> $in Sanitized input.
	 * @return void
	 */
	private static function delete_folder( array $in ) {
		$folder = self::require_folder( $in['folder_id'] );
		$back   = array(
			'action' => 'edit-folder',
			'folder' => (int) $folder->id,
		);

		if ( BLT_Documents_Files::get_by_folder( $folder->id ) ) {
			self::redirect( 'folder_not_empty', $back );
		}

		if ( BLT_Documents_Folders::has_children( $folder->id ) ) {
			self::redirect( 'folder_has_subfolders', $back );
		}

		if ( ! BLT_Documents_Folders::delete( $folder->id ) ) {
			self::redirect( 'folder_delete_error', $back );
		}

		self::redirect( 'folder_deleted', $folder->parent_id ? array( 'folder' => (int) $folder->parent_id ) : array(), $folder->name );
	}

	/**
	 * Checks shared by creating and editing a folder. Redirects on failure.
	 *
	 * @param array<string,mixed> $in   Sanitized input.
	 * @param array<string,mixed> $back Screen to return to.
	 * @return void
	 */
	private static function check_folder_fields( array $in, array $back ) {
		if ( '' === trim( $in['folder_name'] ) ) {
			self::redirect( 'folder_name_required', $back, '', $in );
		}

		if ( $in['parent_id'] && ! BLT_Documents_Folders::get( $in['parent_id'] ) ) {
			unset( $back['folder'] );
			self::redirect( 'folder_parent_missing', $back, '', $in );
		}

		if ( null !== $in['access'] && ! BLT_Documents_Access::is_level( $in['access'] ) ) {
			self::redirect( 'access_invalid', $back, '', $in );
		}

		self::check_roles( $in, $back );
	}

	/**
	 * Refuse "specific roles" with no role ticked: it would quietly lock the
	 * folder or document to the people who manage documents. Redirects on
	 * failure.
	 *
	 * @param array<string,mixed> $in   Sanitized input.
	 * @param array<string,mixed> $back Screen to return to.
	 * @return void
	 */
	private static function check_roles( array $in, array $back ) {
		if ( BLT_Documents_Access::ROLES === $in['access'] && '' === BLT_Documents_Access::sanitize_roles( $in['access_roles'] ) ) {
			self::redirect( 'access_roles_required', $back, '', $in );
		}
	}

	/* ---------------------------------------------------------------------
	 * Documents
	 * ------------------------------------------------------------------- */

	/**
	 * Create a document and store its first version.
	 *
	 * @param array<string,mixed> $in Sanitized input.
	 * @return void
	 */
	private static function add_file( array $in ) {
		$back = array(
			'action' => 'add-file',
			'folder' => $in['folder_id'],
		);

		self::check_file_fields( $in, $back );

		$upload = self::uploaded_document( $in['document'] );

		if ( is_wp_error( $upload ) ) {
			self::redirect( 'upload_error', $back, $upload->get_error_message(), $in );
		}

		$file_id = BLT_Documents_Files::create( self::file_fields( $in ) );

		if ( ! $file_id ) {
			self::redirect( 'file_error', $back, '', $in );
		}

		$result = BLT_Documents_Uploader::store_version( $file_id, $upload, $in['notes'] );

		if ( is_wp_error( $result ) ) {
			// Do not leave a document without a file behind.
			BLT_Documents_Files::delete( $file_id );
			self::redirect( 'upload_error', $back, $result->get_error_message(), $in );
		}

		self::redirect( 'published' === $in['status'] ? 'file_added' : 'file_added_draft', array( 'folder' => $in['folder_id'] ), $in['title'] );
	}

	/**
	 * Save a document's details.
	 *
	 * @param array<string,mixed> $in Sanitized input.
	 * @return void
	 */
	private static function edit_file( array $in ) {
		$file = self::require_file( $in['file_id'] );
		$back = self::edit_screen( $file );

		self::check_file_fields( $in, $back );

		$fields = self::file_fields( $in );

		// An unchanged slug is left alone; an emptied one is rebuilt from the title.
		if ( null !== $in['slug'] && $in['slug'] !== $file->slug ) {
			$fields['slug'] = $in['slug'];
		}

		if ( ! BLT_Documents_Files::update( $file->id, $fields ) ) {
			self::redirect( 'file_error', $back, '', $in );
		}

		$saved  = BLT_Documents_Files::get( $file->id );
		$notice = 'file_saved';

		if ( $saved && $saved->slug !== $file->slug ) {
			$notice = '' !== $in['slug'] && $saved->slug !== $in['slug'] ? 'file_saved_slug_taken' : 'file_saved_slug';
		}

		self::redirect( $notice, $back, $saved ? rawurldecode( $saved->slug ) : '' );
	}

	/**
	 * Store a new version of a document.
	 *
	 * @param array<string,mixed> $in Sanitized input.
	 * @return void
	 */
	private static function replace_file( array $in ) {
		$file   = self::require_file( $in['file_id'] );
		$back   = self::edit_screen( $file );
		$upload = self::uploaded_document( $in['document'] );
		$result = is_wp_error( $upload ) ? $upload : BLT_Documents_Uploader::store_version( $file->id, $upload, $in['notes'] );

		if ( is_wp_error( $result ) ) {
			self::redirect( 'upload_error', $back, $result->get_error_message(), $in );
		}

		$version = BLT_Documents_Versions::get( $result );

		self::redirect( 'file_replaced', $back, $version ? (string) absint( $version->version_number ) : '' );
	}

	/**
	 * Make an earlier (or later) version the current one.
	 *
	 * @param array<string,mixed> $in Sanitized input.
	 * @return void
	 */
	private static function make_current( array $in ) {
		$file    = self::require_file( $in['file_id'] );
		$version = BLT_Documents_Versions::get( $in['version_id'] );
		$back    = array(
			'action' => 'history',
			'file'   => (int) $file->id,
		);

		// Making an old version current hands its contents to whoever does it.
		if ( ! BLT_Documents_Admin::can_see_history( $file ) ) {
			self::redirect( 'history_denied', array( 'folder' => (int) $file->folder_id ) );
		}

		if ( ! $version || (int) $version->file_id !== (int) $file->id ) {
			self::redirect( 'version_missing', $back );
		}

		if ( ! BLT_Documents_Files::set_current_version( $file->id, $version->id ) ) {
			self::redirect( 'version_error', $back );
		}

		self::redirect( 'version_current', $back, (string) absint( $version->version_number ) );
	}

	/**
	 * Move a document to the trash.
	 *
	 * @param array<string,mixed> $in Sanitized input.
	 * @return void
	 */
	private static function trash_file( array $in ) {
		$file = self::require_file( $in['file_id'] );
		$back = array( 'folder' => (int) $file->folder_id );

		self::redirect( BLT_Documents_Files::trash( $file->id ) ? 'file_trashed' : 'file_error', $back, $file->title );
	}

	/**
	 * Restore a document from the trash, as a draft.
	 *
	 * @param array<string,mixed> $in Sanitized input.
	 * @return void
	 */
	private static function restore_file( array $in ) {
		$file = BLT_Documents_Files::get( $in['file_id'] );
		$back = array( 'view' => 'trash' );

		if ( ! $file ) {
			self::redirect( 'file_missing', $back );
		}

		$moved = $file->folder_id && ! BLT_Documents_Folders::get( $file->folder_id );

		if ( ! BLT_Documents_Files::restore( $file->id ) ) {
			self::redirect( 'file_restore_error', $back, $file->title );
		}

		self::redirect( $moved ? 'file_restored_moved' : 'file_restored', self::edit_screen( $file ) );
	}

	/**
	 * Checks shared by adding and editing a document. Redirects on failure.
	 *
	 * @param array<string,mixed> $in   Sanitized input.
	 * @param array<string,mixed> $back Screen to return to.
	 * @return void
	 */
	private static function check_file_fields( array $in, array $back ) {
		if ( '' === trim( $in['title'] ) ) {
			self::redirect( 'file_title_required', $back, '', $in );
		}

		if ( $in['folder_id'] && ! BLT_Documents_Folders::get( $in['folder_id'] ) ) {
			self::redirect( 'file_folder_missing', $back, '', $in );
		}

		if ( null !== $in['access'] && ! BLT_Documents_Access::is_level( $in['access'] ) ) {
			self::redirect( 'access_invalid', $back, '', $in );
		}

		self::check_roles( $in, $back );
	}

	/**
	 * The document fields to save, leaving out any that were not submitted.
	 *
	 * @param array<string,mixed> $in Sanitized input.
	 * @return array<string,mixed>
	 */
	private static function file_fields( array $in ) {
		$fields = array(
			'title'          => $in['title'],
			'folder_id'      => $in['folder_id'],
			'status'         => $in['status'],
			'description'    => $in['description'],
			'file_type'      => $in['file_type'],
			'access'         => $in['access'],
			'access_roles'   => null === $in['access'] ? null : $in['access_roles'],
			'history_access' => $in['history_access'],
		);

		return array_filter(
			$fields,
			function ( $value ) {
				return null !== $value;
			}
		);
	}

	/**
	 * Check that a file was chosen and arrived, with a message that says what
	 * to do when it did not. The uploader validates everything else.
	 *
	 * @param array<string,mixed>|null $document Raw $_FILES entry.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function uploaded_document( $document ) {
		$error = isset( $document['error'] ) && is_scalar( $document['error'] ) ? (int) $document['error'] : UPLOAD_ERR_NO_FILE;

		if ( UPLOAD_ERR_NO_FILE === $error ) {
			return new WP_Error( 'blt_documents_no_file', __( 'Please choose a file to upload.', 'blt-documents' ) );
		}

		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return new WP_Error( 'blt_documents_too_large', self::too_large_message() );
		}

		return $document;
	}

	/**
	 * Message for a file this server will not accept.
	 *
	 * @return string
	 */
	private static function too_large_message() {
		return sprintf(
			/* translators: %s: size, e.g. "50 MB". */
			__( 'That file is too large. The limit on this site is %s.', 'blt-documents' ),
			size_format( BLT_Documents_Admin::upload_limit() )
		);
	}

	/* ---------------------------------------------------------------------
	 * Lookups
	 * ------------------------------------------------------------------- */

	/**
	 * Load a folder, or redirect with a message when it does not exist.
	 *
	 * @param int $id Folder id.
	 * @return object
	 */
	private static function require_folder( $id ) {
		$folder = BLT_Documents_Folders::get( $id );

		if ( ! $folder ) {
			self::redirect( 'folder_missing' );
		}

		return $folder;
	}

	/**
	 * Load a document that is not in the trash, or redirect with a message.
	 *
	 * @param int $id File id.
	 * @return object
	 */
	private static function require_file( $id ) {
		$file = BLT_Documents_Files::get( $id );

		if ( ! $file ) {
			self::redirect( 'file_missing' );
		}

		if ( 'trashed' === $file->status ) {
			self::redirect( 'file_in_trash', array( 'view' => 'trash' ) );
		}

		return $file;
	}

	/**
	 * Query args of a document's edit screen.
	 *
	 * @param object $file File row.
	 * @return array<string,mixed>
	 */
	private static function edit_screen( $file ) {
		return array(
			'action' => 'edit-file',
			'file'   => (int) $file->id,
		);
	}

	/* ---------------------------------------------------------------------
	 * Notices
	 * ------------------------------------------------------------------- */

	/**
	 * Redirect with a notice. Always exits.
	 *
	 * The detail and the refused form values travel in a short-lived transient
	 * rather than the URL, where anyone could put words into a notice.
	 *
	 * @param string              $notice Notice code.
	 * @param array<string,mixed> $args   Query args of the screen to show.
	 * @param string              $detail Text for the notice's placeholder.
	 * @param array<string,mixed> $form   Submitted values, to refill the form.
	 * @param array<int,array{0:string,1:string}> $extra Further notices: code and detail.
	 * @return void
	 */
	private static function redirect( $notice, array $args = array(), $detail = '', array $form = array(), array $extra = array() ) {
		unset( $form['document'] );

		if ( '' !== $detail || $form || $extra ) {
			set_transient(
				self::FLASH_PREFIX . get_current_user_id(),
				array(
					'notice' => $notice,
					'detail' => $detail,
					'form'   => $form,
					'extra'  => $extra,
				),
				5 * MINUTE_IN_SECONDS
			);
		}

		wp_safe_redirect( BLT_Documents_Admin::url( array_merge( $args, array( 'blt_notice' => $notice ) ) ) );
		exit;
	}

	/**
	 * What the last redirect left for this request. Read once, then deleted.
	 *
	 * @return array{notice:string,detail:string,form:array<string,mixed>}
	 */
	private static function flash() {
		static $flash = null;

		if ( null === $flash ) {
			$key   = self::FLASH_PREFIX . get_current_user_id();
			$flash = get_transient( $key );

			if ( is_array( $flash ) && self::current_notice() === $flash['notice'] ) {
				delete_transient( $key );
			} else {
				$flash = array(
					'notice' => '',
					'detail' => '',
					'form'   => array(),
					'extra'  => array(),
				);
			}
		}

		return $flash;
	}

	/**
	 * Values of a form that was refused, so nothing has to be typed again.
	 *
	 * @param string $action Form the values must come from.
	 * @return array<string,mixed> Empty when there are none.
	 */
	public static function refused_form( $action ) {
		$flash = self::flash();

		return isset( $flash['form']['action'] ) && $action === $flash['form']['action'] ? $flash['form'] : array();
	}

	/**
	 * Notice code in the current URL.
	 *
	 * @return string
	 */
	private static function current_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice routing.
		return isset( $_GET['blt_notice'] ) ? sanitize_key( wp_unslash( $_GET['blt_notice'] ) ) : '';
	}

	/**
	 * Notice codes: type and message. %s is replaced by the redirect's detail.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function notices() {
		return array(
			'settings_saved'                  => array( 'success', __( 'Settings saved.', 'blt-documents' ) ),
			'settings_saved_base_changed'     => array( 'warning', __( 'Settings saved. Your share links now start differently, so links you shared before no longer work.', 'blt-documents' ) ),
			'settings_saved_base_rejected'    => array( 'warning', __( 'Your other settings were saved, but that share-link word cannot be used, so the previous one was kept. Use a short word such as “doc” or “files”.', 'blt-documents' ) ),
			/* translators: %s: names of the fields. */
			'settings_saved_storage_rejected' => array( 'error', __( 'Saved, except for these, which do not look right and were left as they were: %s', 'blt-documents' ) ),
			/* translators: %s: names of the fields. */
			'settings_storage_incomplete'     => array( 'error', __( 'The connection was not switched, because these are still missing: %s. Documents are served the way they were.', 'blt-documents' ) ),
			/* translators: %s: what went wrong. */
			'settings_storage_failed'         => array( 'error', __( 'The connection was not switched, because the new one did not work. Documents are served the way they were. %s', 'blt-documents' ) ),
			'settings_storage_files_missing'  => array( 'warning', __( 'The file uploaded last cannot be found with this connection. Documents uploaded before will not open until their files are in this bucket.', 'blt-documents' ) ),
			'settings_storage_check_files'    => array( 'warning', __( 'You changed where files are kept. Open a document you uploaded earlier to check it: it only opens if its file is there.', 'blt-documents' ) ),
			/* translators: %s: why the share-link word was refused. */
			'settings_saved_base_taken'       => array( 'warning', __( 'Your other settings were saved, but the previous share-link word was kept. %s', 'blt-documents' ) ),

			'folder_added'                    => array( 'success', __( 'Folder created.', 'blt-documents' ) ),
			'folder_saved'                    => array( 'success', __( 'Folder saved.', 'blt-documents' ) ),
			'folder_moved'                    => array( 'success', __( 'Folder moved. If a page on your site already shows this folder or its subfolders, copy the new shortcode from below and paste it there.', 'blt-documents' ) ),
			/* translators: %s: folder name. */
			'folder_deleted'                  => array( 'success', __( 'The folder “%s” was deleted.', 'blt-documents' ) ),
			'folder_name_required'            => array( 'error', __( 'Please give the folder a name.', 'blt-documents' ) ),
			'folder_parent_missing'           => array( 'error', __( 'The folder you wanted to put this in no longer exists. Please choose another.', 'blt-documents' ) ),
			'folder_inside_itself'            => array( 'error', __( 'A folder cannot be moved into itself or one of its own subfolders. Nothing was changed.', 'blt-documents' ) ),
			'folder_not_empty'                => array( 'error', __( 'This folder still contains documents, so it was not deleted. Move them to another folder or to the trash first.', 'blt-documents' ) ),
			'folder_has_subfolders'           => array( 'error', __( 'This folder still contains other folders, so it was not deleted. Delete or move those first.', 'blt-documents' ) ),
			'folder_delete_error'             => array( 'error', __( 'The folder could not be deleted. Please try again.', 'blt-documents' ) ),
			'folder_error'                    => array( 'error', __( 'The folder could not be saved, and nothing was changed. Please try again.', 'blt-documents' ) ),
			'folder_missing'                  => array( 'error', __( 'That folder no longer exists.', 'blt-documents' ) ),

			/* translators: %s: document title. */
			'file_added'                      => array( 'success', __( '“%s” was added and is published.', 'blt-documents' ) ),
			/* translators: %s: document title. */
			'file_added_draft'                => array( 'success', __( '“%s” was added as a draft. Visitors cannot open it until you publish it.', 'blt-documents' ) ),
			'file_saved'                      => array( 'success', __( 'Changes saved.', 'blt-documents' ) ),
			/* translators: %s: new link name. */
			'file_saved_slug'                 => array( 'warning', __( 'Changes saved. The share link now ends in “%s”; the old link no longer works.', 'blt-documents' ) ),
			/* translators: %s: new link name. */
			'file_saved_slug_taken'           => array( 'warning', __( 'Changes saved. Another document already uses the link name you typed, so the share link now ends in “%s”. The old link no longer works.', 'blt-documents' ) ),
			/* translators: %s: version number. */
			'file_replaced'                   => array( 'success', __( 'Version %s was uploaded and is now the current version. The share link already serves it.', 'blt-documents' ) ),
			/* translators: %s: document title. */
			'file_trashed'                    => array( 'success', __( '“%s” was moved to the trash. Its share link has stopped working, and all its versions are kept.', 'blt-documents' ) ),
			'file_restored'                   => array( 'success', __( 'Restored as a draft. When it is ready for visitors, set Status to Published and save.', 'blt-documents' ) ),
			'file_restored_moved'             => array( 'warning', __( 'Restored as a draft. Its folder no longer exists, so it is not in any folder now. Choose a folder and check who can open it before you publish.', 'blt-documents' ) ),
			/* translators: %s: document title. */
			'file_restore_error'              => array( 'error', __( '“%s” could not be restored. It may have been restored already.', 'blt-documents' ) ),
			'file_title_required'             => array( 'error', __( 'Please give the document a title.', 'blt-documents' ) ),
			'file_folder_missing'             => array( 'error', __( 'That folder no longer exists. Please choose another.', 'blt-documents' ) ),
			'file_missing'                    => array( 'error', __( 'That document no longer exists.', 'blt-documents' ) ),
			'file_in_trash'                   => array( 'error', __( 'That document is in the trash. Restore it first.', 'blt-documents' ) ),
			'file_error'                      => array( 'error', __( 'The document could not be saved, and nothing was changed. Please try again.', 'blt-documents' ) ),
			'access_invalid'                  => array( 'error', __( 'Please choose who can open this. Nothing was changed.', 'blt-documents' ) ),
			'access_roles_required'           => array( 'error', __( 'Nothing was saved: you chose “Specific roles” but did not tick a role, which would lock this to document managers only. Tick at least one role, or choose another option.', 'blt-documents' ) ),

			/* translators: %s: version number. */
			'version_current'                 => array( 'success', __( 'Version %s is now the current version. No version was deleted.', 'blt-documents' ) ),
			'version_missing'                 => array( 'error', __( 'That version does not belong to this document. Nothing was changed.', 'blt-documents' ) ),
			'history_denied'                  => array( 'error', __( 'You do not have permission to see or switch between versions of this document. Nothing was changed.', 'blt-documents' ) ),
			'version_error'                   => array( 'error', __( 'The current version could not be changed. Please try again.', 'blt-documents' ) ),

			/* translators: %s: reason. */
			'upload_error'                    => array( 'error', __( 'The file was not uploaded. %s', 'blt-documents' ) ),
			'upload_too_large'                => array( 'error', self::too_large_message() ),
			'unknown_action'                  => array( 'error', __( 'That action is not available. Nothing was changed.', 'blt-documents' ) ),
		);
	}

	/**
	 * Show the notice a redirect asked for.
	 *
	 * @return void
	 */
	public static function render_notice() {
		$code = self::current_notice();

		if ( '' === $code || ! BLT_Documents_Admin::instance()->is_own_screen() ) {
			return;
		}

		$notices = self::notices();

		if ( ! isset( $notices[ $code ] ) ) {
			return;
		}

		$flash = self::flash();

		foreach ( array_merge( array( array( $code, $flash['detail'] ) ), isset( $flash['extra'] ) ? $flash['extra'] : array() ) as $notice ) {
			if ( ! isset( $notices[ $notice[0] ] ) ) {
				continue;
			}

			list( $type, $message ) = $notices[ $notice[0] ];

			// Without its detail (a reloaded or hand-made URL) the text would be incomplete.
			if ( false !== strpos( $message, '%s' ) ) {
				if ( '' === (string) $notice[1] ) {
					continue;
				}

				$message = sprintf( $message, $notice[1] );
			}

			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( $type ),
				esc_html( $message )
			);
		}
	}
}
