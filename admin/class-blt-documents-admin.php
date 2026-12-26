<?php
/**
 * Admin controller: menu, assets, page routing and the connection test.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the wp-admin experience for BLT Documents.
 *
 * Form submissions are handled by BLT_Documents_Admin_Actions.
 */
class BLT_Documents_Admin {

	const CAP       = BLT_Documents_Roles::CAP_MANAGE;
	const MENU_SLUG = 'blt-documents';

	const SETTINGS_SLUG = 'blt-documents-settings';

	const NONCE_ACTION = 'blt_documents_admin';
	const NONCE_FIELD  = 'blt_documents_nonce';
	const AJAX_ACTION  = 'blt_documents_ajax';

	/**
	 * Singleton instance.
	 *
	 * @var BLT_Documents_Admin|null
	 */
	private static $instance = null;

	/**
	 * Collected admin page hook suffixes (for asset gating).
	 *
	 * @var array<int,string>
	 */
	private $page_hooks = array();

	/**
	 * Get the shared instance.
	 *
	 * @return BLT_Documents_Admin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_head', array( $this, 'print_menu_icon_style' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION . '_test', array( $this, 'ajax_test_connection' ) );
		add_filter( 'plugin_action_links_' . BLT_DOCUMENTS_BASENAME, array( $this, 'plugin_action_links' ) );

		BLT_Documents_Admin_Actions::init();
	}

	/**
	 * Register the admin menu + submenus.
	 *
	 * @return void
	 */
	public function register_menu() {
		$this->page_hooks[] = add_menu_page(
			__( 'BLT Documents', 'blt-documents' ),
			__( 'BLT Documents', 'blt-documents' ),
			self::CAP,
			self::MENU_SLUG,
			array( $this, 'render_documents_page' ),
			BLT_Family_Brand::menu_icon( BLT_DOCUMENTS_DIR ),
			81
		);

		$this->page_hooks[] = add_submenu_page(
			self::MENU_SLUG,
			__( 'Documents', 'blt-documents' ),
			__( 'Documents', 'blt-documents' ),
			self::CAP,
			self::MENU_SLUG,
			array( $this, 'render_documents_page' )
		);

		$this->page_hooks[] = add_submenu_page(
			self::MENU_SLUG,
			__( 'Settings', 'blt-documents' ),
			__( 'Settings', 'blt-documents' ),
			self::CAP,
			self::SETTINGS_SLUG,
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Brighten the BLT menu mark on hover / while the section is open.
	 *
	 * WordPress paints an SVG icon_url as a background image and never
	 * recolours it, so this restores the lit state a dashicon gets for free.
	 *
	 * @return void
	 */
	public function print_menu_icon_style() {
		BLT_Family_Brand::print_menu_icon_style( self::MENU_SLUG );
	}

	/**
	 * Add a Settings link to the Plugins row.
	 *
	 * @param array<int,string> $links Existing links.
	 * @return array<int,string>
	 */
	public function plugin_action_links( $links ) {
		$url  = self::url( array( 'page' => self::SETTINGS_SLUG ) );
		$link = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'blt-documents' ) . '</a>';
		array_unshift( $links, $link );

		return $links;
	}

	/**
	 * Enqueue admin assets on our pages only.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		if ( ! in_array( $hook, $this->page_hooks, true ) ) {
			return;
		}

		wp_enqueue_style(
			'blt-documents-design-system',
			BLT_DOCUMENTS_URL . 'assets/css/blt-design-system.css',
			array(),
			BLT_DOCUMENTS_VERSION
		);

		wp_enqueue_style(
			'blt-documents-admin',
			BLT_DOCUMENTS_URL . 'admin/assets/blt-admin.css',
			array( 'blt-documents-design-system' ),
			BLT_DOCUMENTS_VERSION
		);

		wp_enqueue_script(
			'blt-documents-admin',
			BLT_DOCUMENTS_URL . 'admin/assets/blt-admin.js',
			array(),
			BLT_DOCUMENTS_VERSION,
			true
		);

		wp_localize_script(
			'blt-documents-admin',
			'bltDocuments',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::AJAX_ACTION ),
				'i18n'    => array(
					'copied'    => __( 'Copied!', 'blt-documents' ),
					'copyErr'   => __( 'Your browser blocked copying. Select this text and copy it:', 'blt-documents' ),
					'testing'   => __( 'Testing…', 'blt-documents' ),
					'testErr'   => __( 'The test could not run. Reload this page and try again.', 'blt-documents' ),
					'unsaved'   => __( 'Your other changes on this page are not saved yet and will be lost. Upload anyway?', 'blt-documents' ),
					'uploading' => __( 'Uploading… please keep this page open.', 'blt-documents' ),
				),
			)
		);
	}

	/**
	 * URL of an admin screen of this plugin.
	 *
	 * @param array<string,mixed> $args Query args (page defaults to the documents screen).
	 * @return string Unescaped URL.
	 */
	public static function url( array $args = array() ) {
		$args = array_merge( array( 'page' => self::MENU_SLUG ), $args );

		return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Whether the current screen belongs to this plugin.
	 *
	 * @return bool
	 */
	public function is_own_screen() {
		$screen = get_current_screen();

		return $screen && in_array( $screen->id, $this->page_hooks, true );
	}

	/**
	 * Largest file that can be uploaded here: the plugin's own limit or the
	 * server's, whichever is lower.
	 *
	 * @return int Bytes.
	 */
	public static function upload_limit() {
		return (int) min( absint( BLT_Documents_Settings::get( 'max_upload_mb', 50 ) ) * MB_IN_BYTES, self::server_limit() );
	}

	/**
	 * Largest upload PHP accepts.
	 *
	 * Not wp_max_upload_size(): on a network that is also capped by the Media
	 * Library's per-file and quota settings, which documents never go through.
	 *
	 * @return int Bytes, PHP_INT_MAX when PHP sets no limit.
	 */
	public static function server_limit() {
		$limits = array_filter(
			array(
				wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) ),
				wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ),
			)
		);

		return $limits ? (int) min( $limits ) : PHP_INT_MAX;
	}

	/**
	 * Whether the current user may see a document's version history here.
	 *
	 * The admin history lists every stored version and can switch the current
	 * one, so it always needs the history capability, whatever the document's
	 * own "previous versions" setting offers to visitors.
	 *
	 * @param object $file File row.
	 * @return bool
	 */
	public static function can_see_history( $file ) {
		return current_user_can( BLT_Documents_Roles::CAP_HISTORY ) && BLT_Documents_Access::user_can_view_history( $file );
	}

	/**
	 * Page-render capability guard.
	 *
	 * @return void
	 */
	private function guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'blt-documents' ) );
		}
	}

	/**
	 * AJAX capability + nonce guard.
	 *
	 * @return void
	 */
	private function verify_ajax() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'blt-documents' ) ), 403 );
		}

		check_ajax_referer( self::AJAX_ACTION, 'nonce' );
	}

	/* ---------------------------------------------------------------------
	 * Page renderers
	 * ------------------------------------------------------------------- */

	/**
	 * Route the documents page to one of its screens.
	 *
	 * @return void
	 */
	public function render_documents_page() {
		$this->guard();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view routing.
		$action    = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$view      = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$file_id   = isset( $_GET['file'] ) ? absint( wp_unslash( $_GET['file'] ) ) : 0;
		$folder_id = isset( $_GET['folder'] ) ? absint( wp_unslash( $_GET['folder'] ) ) : null;
		// phpcs:enable

		require_once BLT_DOCUMENTS_DIR . 'admin/views/partials.php';

		if ( 'edit-file' === $action || 'history' === $action ) {
			$file = BLT_Documents_Files::get( $file_id );

			if ( ! $file ) {
				blt_documents_missing_screen( __( 'This document no longer exists', 'blt-documents' ) );
			} elseif ( 'trashed' === $file->status ) {
				blt_documents_missing_screen( __( 'This document is in the trash', 'blt-documents' ), __( 'Restore it to edit it or see its versions.', 'blt-documents' ), true );
			} elseif ( 'history' === $action ) {
				$this->render_history_view( $file );
			} else {
				$this->render_edit_file_view( $file );
			}

			return;
		}

		if ( $folder_id && ! BLT_Documents_Folders::get( $folder_id ) ) {
			blt_documents_missing_screen( __( 'This folder no longer exists', 'blt-documents' ) );
			return;
		}

		if ( 'add-folder' === $action ) {
			$this->render_folder_form( 0, (int) $folder_id );
			return;
		}

		if ( 'edit-folder' === $action && $folder_id ) {
			$this->render_folder_form( $folder_id, 0 );
			return;
		}

		if ( 'add-file' === $action ) {
			$this->render_add_file_view( (int) $folder_id );
			return;
		}

		$this->render_browser( $folder_id, 'trash' === $view );
	}

	/**
	 * Render the folder tree with the selected folder's documents, or the trash.
	 *
	 * @param int|null $folder_id Folder id, 0 for documents in no folder, null
	 *                            to open the first folder.
	 * @param bool     $trash     Whether to show the trash instead.
	 * @return void
	 */
	private function render_browser( $folder_id, $trash ) {
		$tree       = BLT_Documents_Folders::tree();
		$counts     = BLT_Documents_Files::counts_by_folder();
		$trashed    = BLT_Documents_Files::get_trashed();
		$configured = BLT_Documents_Settings::is_configured();
		$loose      = $this->loose_folder_ids( $counts );
		$files      = array();

		if ( null === $folder_id ) {
			$folder_id = $tree ? (int) $tree[0]['folder']->id : 0;
		}

		if ( ! $trash ) {
			foreach ( $folder_id ? array( $folder_id ) : $loose as $id ) {
				$files = array_merge( $files, BLT_Documents_Files::get_by_folder( $id ) );
			}
		}

		$folder      = $folder_id ? BLT_Documents_Folders::get( $folder_id ) : null;
		$loose_count = array_sum( array_intersect_key( $counts, array_flip( $loose ) ) );

		require BLT_DOCUMENTS_DIR . 'admin/views/documents.php';
	}

	/**
	 * Folder ids that count as "not in a folder": 0, plus any id a document
	 * still points at although that folder is gone, so none is unreachable.
	 *
	 * @param array<int,int> $counts Result of Files::counts_by_folder().
	 * @return array<int,int>
	 */
	private function loose_folder_ids( array $counts ) {
		return array_merge( array( 0 ), array_keys( array_diff_key( $counts, BLT_Documents_Folders::map(), array( 0 => true ) ) ) );
	}

	/**
	 * Render the form for a new or an existing folder.
	 *
	 * @param int $folder_id Folder to edit, or 0 for a new one.
	 * @param int $parent_id Folder to create the new one in.
	 * @return void
	 */
	private function render_folder_form( $folder_id, $parent_id ) {
		$folder = $folder_id ? BLT_Documents_Folders::get( $folder_id ) : null;
		$values = wp_parse_args(
			BLT_Documents_Admin_Actions::refused_form( $folder ? 'edit_folder' : 'add_folder' ),
			array(
				'folder_name'  => $folder ? $folder->name : '',
				'parent_id'    => $folder ? (int) $folder->parent_id : $parent_id,
				'access'       => $folder ? $folder->access : BLT_Documents_Access::INHERIT,
				'access_roles' => $folder ? $folder->access_roles : '',
			)
		);

		$exclude  = $folder ? BLT_Documents_Folders::descendant_ids( $folder_id ) : array();
		$back_url = self::url( array( 'folder' => $folder ? $folder_id : $parent_id ) );

		require BLT_DOCUMENTS_DIR . 'admin/views/folder-form.php';
	}

	/**
	 * Render the "Add a document" form.
	 *
	 * @param int $folder_id Folder to add it to (0 = no folder).
	 * @return void
	 */
	private function render_add_file_view( $folder_id ) {
		$configured = BLT_Documents_Settings::is_configured();
		$file_types = BLT_Documents_Settings::file_types();
		$back_url   = self::url( array( 'folder' => $folder_id ) );
		$values     = wp_parse_args(
			BLT_Documents_Admin_Actions::refused_form( 'add_file' ),
			array(
				'title'        => '',
				'description'  => '',
				'file_type'    => '',
				'folder_id'    => $folder_id,
				'status'       => 'published',
				'access'       => BLT_Documents_Access::INHERIT,
				'access_roles' => '',
				'notes'        => '',
			)
		);

		require BLT_DOCUMENTS_DIR . 'admin/views/add-file.php';
	}

	/**
	 * Render the version history of a document.
	 *
	 * @param object $file File row.
	 * @return void
	 */
	private function render_history_view( $file ) {
		if ( ! self::can_see_history( $file ) ) {
			blt_documents_missing_screen(
				__( 'You cannot see earlier versions of this document', 'blt-documents' ),
				__( 'Ask a site administrator to give you permission to see version history.', 'blt-documents' )
			);
			return;
		}

		$versions      = BLT_Documents_Versions::list_for_file( $file->id );
		$history_nonce = wp_create_nonce( 'wp_rest' );
		$back_url      = self::url( array( 'folder' => (int) $file->folder_id ) );

		require BLT_DOCUMENTS_DIR . 'admin/views/history.php';
	}

	/**
	 * Render the edit screen of a document (details, sharing, new version).
	 *
	 * @param object $file File row.
	 * @return void
	 */
	private function render_edit_file_view( $file ) {
		$values = wp_parse_args(
			array_filter(
				BLT_Documents_Admin_Actions::refused_form( 'edit_file' ),
				function ( $value ) {
					return null !== $value;
				}
			),
			(array) $file
		);

		$configured = BLT_Documents_Settings::is_configured();
		$file_types = BLT_Documents_Settings::file_types();
		$current    = $file->current_version_id ? BLT_Documents_Versions::get( $file->current_version_id ) : null;
		$back_url   = self::url( array( 'folder' => (int) $file->folder_id ) );

		require BLT_DOCUMENTS_DIR . 'admin/views/edit-file.php';
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public function render_settings_page() {
		$this->guard();

		$settings      = BLT_Documents_Settings::all();
		$has_secret    = '' !== (string) BLT_Documents_Settings::get( 'worker_secret' );
		$has_r2_secret = '' !== (string) BLT_Documents_Settings::get( 'r2_secret_access_key' );
		$storage       = BLT_Documents_Settings::storage_mode();
		$strong        = BLT_Documents_Crypto::is_strong();
		$configured    = BLT_Documents_Settings::is_configured();

		require_once BLT_DOCUMENTS_DIR . 'admin/views/partials.php';

		$base_conflict = self::base_conflict_message( BLT_Documents_Links::base() );

		// Manual update check. The automatic check runs once a day at midnight
		// site time (BLT_Family_Updates); this link bypasses that floor. The
		// checker instance is the global the main plugin file builds it into —
		// only used to read the last-check timestamp, and skipped if absent.
		$update_url = class_exists( 'BLT_Family_Updates' )
			? BLT_Family_Updates::check_now_url( 'blt-documents' )
			: '';
		$last_check = ( '' !== $update_url && isset( $GLOBALS['blt_documents_update_checker'] ) )
			? BLT_Family_Updates::last_check_time( $GLOBALS['blt_documents_update_checker'] )
			: 0;

		require BLT_DOCUMENTS_DIR . 'admin/views/settings.php';
	}

	/**
	 * What the share-link word collides with on this site, in words.
	 *
	 * Share links win over pages, so a page under the same word loses its
	 * subpages. The core check is used where it exists; otherwise this looks
	 * for a page of that name itself.
	 *
	 * @param string $base Share-link base.
	 * @return string '' when nothing collides.
	 */
	private static function base_conflict_message( $base ) {
		if ( method_exists( 'BLT_Documents_Links', 'base_conflict' ) ) {
			$conflict = BLT_Documents_Links::base_conflict( $base );

			if ( is_wp_error( $conflict ) ) {
				return $conflict->get_error_message();
			}

			if ( is_array( $conflict ) ) {
				$conflict = isset( $conflict['message'] ) ? $conflict['message'] : ! empty( $conflict );
			}

			if ( is_string( $conflict ) ) {
				return $conflict;
			}

			return $conflict
				? __( 'Something else on your site already uses this word in its address. It, or the pages underneath it, may not open until you change one of the two.', 'blt-documents' )
				: '';
		}

		$page = '' !== (string) get_option( 'permalink_structure' ) ? get_page_by_path( $base ) : null;

		if ( ! $page ) {
			return '';
		}

		return sprintf(
			/* translators: %s: page title. */
			__( 'Your page “%s” uses this word. Pages underneath it cannot be opened until you change one of the two.', 'blt-documents' ),
			get_the_title( $page )
		);
	}

	/* ---------------------------------------------------------------------
	 * AJAX
	 * ------------------------------------------------------------------- */

	/**
	 * Test the storage connection.
	 *
	 * @return void
	 */
	public function ajax_test_connection() {
		$this->verify_ajax();

		$result  = BLT_Documents_Storage::health();
		$ok      = is_array( $result ) && ! empty( $result['ok'] );
		$payload = array(
			'message' => is_array( $result ) && isset( $result['message'] ) && is_string( $result['message'] ) ? $result['message'] : '',
			'detail'  => '',
		);

		if ( '' === $payload['message'] ) {
			$payload['message'] = $ok ? __( 'Connection OK.', 'blt-documents' ) : __( 'The connection test failed.', 'blt-documents' );
		}

		// A Worker that issues per-site secrets also says which kind matched.
		if ( $ok && isset( $result['auth'] ) && is_string( $result['auth'] ) ) {
			$payload['detail'] = 'site' === $result['auth']
				? __( 'This site is using its own secret.', 'blt-documents' )
				: __( 'This site is using the Worker’s master secret. That is only right when the Worker serves this one site.', 'blt-documents' );
		}

		if ( $ok ) {
			wp_send_json_success( $payload );
		}

		if ( BLT_Documents_Settings::is_configured() ) {
			$payload['detail'] = 'worker' === BLT_Documents_Settings::storage_mode()
				? __( 'Check the Worker URL, and that the Worker Secret is the one issued for this site’s Site ID. Remember to save before testing.', 'blt-documents' )
				: __( 'The test uses the saved values, so save first if you changed something.', 'blt-documents' );
		}

		wp_send_json_error( $payload );
	}
}
