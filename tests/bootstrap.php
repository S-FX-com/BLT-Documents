<?php
/**
 * Lightweight, no-WordPress test bootstrap.
 *
 * Defines just enough of the WordPress surface (in-memory options + a handful
 * of escaping/sanitizing shims) to exercise the plugin's pure-logic classes.
 *
 * @package Blt_Documents
 */

error_reporting( E_ALL & ~E_DEPRECATED ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

define( 'BLT_DOCUMENTS_VERSION', 'tests' );
define( 'BLT_DOCUMENTS_DIR', dirname( __DIR__ ) . '/' );
define( 'BLT_DOCUMENTS_FILE', dirname( __DIR__ ) . '/blt-documents.php' );

$GLOBALS['blt_test_options'] = array();

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['blt_test_options'] ) ? $GLOBALS['blt_test_options'][ $name ] : $default;
	}
}
if ( ! function_exists( 'get_post_types' ) ) {
	function get_post_types( $args = array(), $output = 'names' ) {
		return isset( $GLOBALS['blt_test_post_types'] ) ? $GLOBALS['blt_test_post_types'] : array();
	}
}
if ( ! function_exists( 'get_taxonomies' ) ) {
	function get_taxonomies( $args = array(), $output = 'names' ) {
		return isset( $GLOBALS['blt_test_taxonomies'] ) ? $GLOBALS['blt_test_taxonomies'] : array();
	}
}
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return ! empty( $GLOBALS['blt_test_multisite'] );
	}
}
if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return 1;
	}
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $value ) {
		return rtrim( $value, '/\\' );
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value ) {
		$GLOBALS['blt_test_options'][ $name ] = $value;
		return true;
	}
}
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $name, $value ) {
		$GLOBALS['blt_test_options'][ $name ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $name ) {
		unset( $GLOBALS['blt_test_options'][ $name ] );
		return true;
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return $text;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value ) {
		return $value;
	}
}
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = array() ) {
		return array_merge( $defaults, (array) $args );
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data ) {
		return json_encode( $data );
	}
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $n ) {
		return abs( (int) $n );
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( (string) $str ) ) );
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $str ) {
		return trim( strip_tags( (string) $str ) );
	}
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $title ) {
		// Like WordPress: non-ASCII bytes become %xx, and existing %xx is kept.
		$title = preg_replace_callback(
			'/[^\x00-\x7f]/',
			function ( $m ) {
				return rawurlencode( $m[0] );
			},
			(string) $title
		);
		$title = preg_replace( '/%(?![a-f0-9]{2})/', '-', strtolower( $title ) );
		$title = preg_replace( '/[^a-z0-9_%]+/', '-', $title );
		return trim( $title, '-' );
	}
}
if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( $name ) {
		return preg_replace( '/[^A-Za-z0-9._-]/', '', (string) $name );
	}
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $str ) {
		return trim( wp_strip_all_tags( (string) $str ) );
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return filter_var( trim( (string) $url ), FILTER_SANITIZE_URL );
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'test-salt-' . $scheme;
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return 0;
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://example.test' . $path;
	}
}
if ( ! function_exists( 'remove_accents' ) ) {
	function remove_accents( $text ) {
		return strtr( $text, array( 'é' => 'e' ) );
	}
}
if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type ) {
		return '2026-01-01 00:00:00';
	}
}
if ( ! function_exists( 'wp_list_pluck' ) ) {
	function wp_list_pluck( $rows, $field, $index_key = null ) {
		return array_column( $rows, $field, $index_key );
	}
}
if ( ! function_exists( 'translate_user_role' ) ) {
	function translate_user_role( $name ) {
		return $name;
	}
}
if ( ! function_exists( 'wp_roles' ) ) {
	function wp_roles() {
		return new BLT_Test_Roles();
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

// The current user: set $GLOBALS['blt_test_user'] to blt_test_user( ... ), or null for logged out.
$GLOBALS['blt_test_user'] = null;

/**
 * Build a test user.
 *
 * @param array $roles Role slugs.
 * @param array $caps  Capabilities.
 * @return object
 */
function blt_test_user( array $roles, array $caps = array() ) {
	return (object) array(
		'ID'    => 7,
		'roles' => $roles,
		'caps'  => $caps,
	);
}
if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		return $GLOBALS['blt_test_user'] ? $GLOBALS['blt_test_user'] : (object) array( 'ID' => 0 );
	}
}
if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $id ) {
		return 7 === $id && $GLOBALS['blt_test_user'] ? $GLOBALS['blt_test_user'] : false;
	}
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return null !== $GLOBALS['blt_test_user'];
	}
}
if ( ! function_exists( 'user_can' ) ) {
	function user_can( $user, $cap ) {
		return in_array( $cap, $user->caps, true );
	}
}

/**
 * Stand-in for WP_Roles.
 */
class BLT_Test_Roles {
	public function get_names() {
		return array(
			'administrator'    => 'Administrator',
			'editor'           => 'Editor',
			'blt_board_member' => 'Board Member',
		);
	}
	public function is_role( $role ) {
		return array_key_exists( $role, $this->get_names() );
	}
}

/**
 * Stand-in for WP_Error.
 */
class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
	public function get_error_data() {
		return $this->data;
	}
}

/**
 * In-memory $wpdb: understands the single-table SELECTs the repositories use
 * (AND-ed comparisons), plus insert/update/delete.
 */
class BLT_Test_WPDB {
	public $prefix    = 'wp_';
	public $insert_id = 0;
	public $tables    = array();

	public function prepare( $sql, ...$args ) {
		return vsprintf( str_replace( '%s', "'%s'", $sql ), $args );
	}
	public function get_results( $sql ) {
		preg_match( '/FROM (\w+)(?: WHERE (.*?))?(?: ORDER BY .*| LIMIT .*)?$/s', $sql, $m );
		preg_match_all( "/(\w+) (=|<>|<) (?:'([^']*)'|(\d+))/", isset( $m[2] ) ? $m[2] : '', $conditions, PREG_SET_ORDER );

		$rows = array();
		foreach ( isset( $this->tables[ $m[1] ] ) ? $this->tables[ $m[1] ] : array() as $row ) {
			foreach ( $conditions as $c ) {
				$actual = (string) $row[ $c[1] ];
				$wanted = isset( $c[4] ) ? $c[4] : $c[3];
				$match  = '<' === $c[2] ? (int) $actual < (int) $wanted : ( '=' === $c[2] ) === ( $actual === $wanted );
				if ( ! $match ) {
					continue 2;
				}
			}
			$rows[] = (object) $row;
		}
		return $rows;
	}
	public function get_row( $sql ) {
		$rows = $this->get_results( $sql );
		return $rows ? $rows[0] : null;
	}
	public function get_var( $sql ) {
		$row = $this->get_row( $sql );
		return $row ? $row->id : null;
	}
	public function insert( $table, $data ) {
		$this->insert_id = isset( $data['id'] ) ? $data['id'] : count( isset( $this->tables[ $table ] ) ? $this->tables[ $table ] : array() ) + 1;

		$this->tables[ $table ][ $this->insert_id ] = array( 'id' => $this->insert_id ) + $data;
		return 1;
	}
	public function update( $table, $data, $where ) {
		if ( ! isset( $this->tables[ $table ][ $where['id'] ] ) ) {
			return 0;
		}
		$this->tables[ $table ][ $where['id'] ] = array_merge( $this->tables[ $table ][ $where['id'] ], $data );
		return 1;
	}
	public function delete( $table, $where ) {
		unset( $this->tables[ $table ][ $where['id'] ] );
		return 1;
	}
}

/**
 * Base class: fresh options, database and visitor for every test.
 */
abstract class BLT_Documents_Test_Case extends PHPUnit\Framework\TestCase {
	protected function setUp(): void {
		$GLOBALS['blt_test_options'] = array();
		$GLOBALS['blt_test_user']    = null;
		$GLOBALS['wpdb']             = new BLT_Test_WPDB();
		BLT_Documents_Folders::flush();
	}

	/**
	 * Insert a folder row.
	 */
	protected function folder( $id, $parent_id = 0, array $fields = array() ) {
		$row = $fields + array(
			'id'           => $id,
			'parent_id'    => $parent_id,
			'name'         => 'Folder ' . $id,
			'slug'         => 'folder-' . $id,
			'access'       => 'inherit',
			'access_roles' => '',
		);
		$GLOBALS['wpdb']->insert( BLT_Documents_Folders::table(), $row );
		BLT_Documents_Folders::flush();
		return (object) $row;
	}

	/**
	 * Insert a file row.
	 */
	protected function file( $id, array $fields = array() ) {
		$row = $fields + array(
			'id'                 => $id,
			'folder_id'          => 0,
			'title'              => 'File ' . $id,
			'slug'               => 'file-' . $id,
			'status'             => 'published',
			'access'             => 'inherit',
			'access_roles'       => '',
			'history_access'     => 'default',
			'current_version_id' => null,
		);
		$GLOBALS['wpdb']->insert( BLT_Documents_Files::table(), $row );
		return (object) $row;
	}

	/**
	 * Insert a version row.
	 */
	protected function version( $id, $file_id, $number ) {
		$GLOBALS['wpdb']->insert(
			BLT_Documents_Versions::table(),
			array(
				'id'             => $id,
				'file_id'        => $file_id,
				'version_number' => $number,
			)
		);
	}
}

spl_autoload_register(
	function ( $class_name ) {
		$file = BLT_DOCUMENTS_DIR . 'includes/class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';

		if ( 0 === strpos( $class_name, 'BLT_Documents_' ) && is_readable( $file ) ) {
			require_once $file;
		}
	}
);
