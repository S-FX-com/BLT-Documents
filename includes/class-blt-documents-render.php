<?php
/**
 * Front-end shortcodes: attributes, permissions and data.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The [blt_documents] and [blt_document] shortcodes.
 *
 * This class decides WHAT a visitor gets; BLT_Documents_Render_Views turns it
 * into markup. Every download link is a share link from
 * BLT_Documents_Links::url(), never a file or REST URL.
 *
 * Locked documents:
 * - [blt_documents] omits them (locked="hide", the default), or lists them
 *   without description, size or any link to the file (locked="show").
 * - [blt_document] renders nothing at all for a document the viewer may not
 *   open, matching the locked="hide" default, so its title never leaks.
 *
 * Filters:
 * - blt_documents_render_atts     ( array $atts, array|string $raw, string $shortcode )
 * - blt_documents_render_rows     ( object[] $rows, array $atts ) Runs BEFORE the
 *                                  permission check, so it cannot expose anything.
 * - blt_documents_render_item     ( array $item, object $row, array $atts )
 * - blt_documents_empty_message   ( string $message, array $atts )
 * - blt_documents_render_html     ( string $html, array $atts, string $shortcode )
 */
class BLT_Documents_Render {

	const SHORTCODE = 'blt_documents';
	const SINGLE    = 'blt_document';
	const HANDLE    = 'blt-documents-frontend';
	const MAX_ROWS  = 500;

	/**
	 * Register the shortcodes and front-end assets.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	/**
	 * Register the shortcode tags.
	 *
	 * @return void
	 */
	public static function register_shortcode() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		add_shortcode( self::SINGLE, array( __CLASS__, 'single_shortcode' ) );
	}

	/**
	 * Register (not enqueue) the front-end CSS/JS, once.
	 *
	 * @return void
	 */
	public static function register_assets() {
		if ( wp_style_is( self::HANDLE, 'registered' ) ) {
			return;
		}

		wp_register_style(
			self::HANDLE,
			BLT_DOCUMENTS_URL . 'assets/css/blt-documents-frontend.css',
			array(),
			BLT_DOCUMENTS_VERSION
		);

		wp_register_script(
			self::HANDLE,
			BLT_DOCUMENTS_URL . 'assets/js/blt-documents-frontend.js',
			array(),
			BLT_DOCUMENTS_VERSION,
			true
		);
	}

	/**
	 * Parse and whitelist shortcode attributes. Pure.
	 *
	 * Anything unrecognized falls back to the default, which is always the more
	 * restrictive choice for locked= (hide).
	 *
	 * @param array<string,mixed>|string $atts      Raw attributes.
	 * @param string                     $shortcode 'blt_documents' or 'blt_document'.
	 * @return array<string,mixed>
	 */
	public static function normalize_atts( $atts, $shortcode = self::SHORTCODE ) {
		$atts = is_array( $atts ) ? $atts : array();

		$text = function ( $key ) use ( $atts ) {
			return isset( $atts[ $key ] ) && is_scalar( $atts[ $key ] ) ? trim( (string) $atts[ $key ] ) : '';
		};

		$pick = function ( $key, array $allowed ) use ( $text ) {
			$value = strtolower( $text( $key ) );
			return in_array( $value, $allowed, true ) ? $value : $allowed[0];
		};

		$versions = $pick( 'versions', array( 'auto', 'show', 'hide' ) );

		if ( self::SINGLE === $shortcode ) {
			return array(
				'id'       => absint( $text( 'id' ) ),
				// Not sanitize_text_field(): it would strip percent-encoded slugs.
				'slug'     => sanitize_title( $text( 'slug' ) ),
				'view'     => $pick( 'view', array( 'button', 'link', 'card', 'row' ) ),
				'label'    => sanitize_text_field( $text( 'label' ) ),
				'versions' => $versions,
			);
		}

		$view  = $pick( 'view', array( 'table', 'list', 'cards', 'tree' ) );
		$limit = $text( 'limit' );

		// A tree is meant to cover everything, so it is not cut short unless asked.
		$default_limit = 'tree' === $view ? self::MAX_ROWS : 50;
		$limit         = ctype_digit( $limit ) && (int) $limit > 0 ? min( (int) $limit, self::MAX_ROWS ) : $default_limit;

		return array(
			'folder'     => $text( 'folder' ),
			'view'       => $view,
			'type'       => sanitize_text_field( $text( 'type' ) ),
			'subfolders' => in_array( strtolower( $text( 'subfolders' ) ), array( 'yes', 'true', '1' ), true ),
			'orderby'    => $pick( 'orderby', array( 'updated_at', 'title', 'sort_order', 'file_type' ) ),
			'order'      => 'ASC' === strtoupper( $text( 'order' ) ) ? 'ASC' : 'DESC',
			'limit'      => $limit,
			'versions'   => $versions,
			'locked'     => $pick( 'locked', array( 'hide', 'show' ) ),
			'search'     => in_array( strtolower( $text( 'search' ) ), array( 'yes', 'true', '1' ), true ),
		);
	}

	/**
	 * Upper-case file extension of a filename. Pure.
	 *
	 * @param string $filename Filename.
	 * @return string '' when there is none.
	 */
	public static function extension( $filename ) {
		$ext = pathinfo( (string) $filename, PATHINFO_EXTENSION );

		return preg_match( '/^[A-Za-z0-9]{1,8}$/', $ext ) ? strtoupper( $ext ) : '';
	}

	/**
	 * Arrange items into the folder tree, dropping empty branches. Pure.
	 *
	 * @param array<int,array{folder:object,children:array}> $nodes     Folder tree nodes.
	 * @param array<int,array<int,mixed>>                   $by_folder Folder id => items.
	 * @return array<int,array{folder:object,items:array,children:array,count:int}>
	 */
	public static function prune_tree( array $nodes, array $by_folder ) {
		$out = array();

		foreach ( $nodes as $node ) {
			$id       = (int) $node['folder']->id;
			$items    = isset( $by_folder[ $id ] ) ? $by_folder[ $id ] : array();
			$children = self::prune_tree( $node['children'], $by_folder );
			$count    = count( $items ) + array_sum( array_column( $children, 'count' ) );

			if ( $count ) {
				$out[] = array(
					'folder'   => $node['folder'],
					'items'    => $items,
					'children' => $children,
					'count'    => $count,
				);
			}
		}

		return $out;
	}

	/**
	 * Find one folder's node in a tree. Pure.
	 *
	 * @param array<int,array{folder:object,children:array}> $nodes Folder tree nodes.
	 * @param int                                            $id    Folder id.
	 * @return array{folder:object,children:array}|null
	 */
	public static function find_node( array $nodes, $id ) {
		foreach ( $nodes as $node ) {
			if ( (int) $node['folder']->id === (int) $id ) {
				return $node;
			}

			$found = self::find_node( $node['children'], $id );

			if ( $found ) {
				return $found;
			}
		}

		return null;
	}

	/**
	 * [blt_documents] callback.
	 *
	 * @param array<string,mixed>|string $raw Shortcode attributes.
	 * @return string Escaped HTML.
	 */
	public static function shortcode( $raw ) {
		$atts = apply_filters( 'blt_documents_render_atts', self::normalize_atts( $raw ), $raw, self::SHORTCODE );
		$root = null;
		$args = array(
			'file_type' => $atts['type'],
			'orderby'   => $atts['orderby'],
			'order'     => $atts['order'],
			// Fetch the maximum: documents hidden below must not use up the limit.
			'limit'     => self::MAX_ROWS,
		);

		self::enqueue();

		if ( '' !== $atts['folder'] ) {
			$root = BLT_Documents_Folders::resolve( $atts['folder'] );

			// An unknown folder must never widen to "all documents".
			if ( ! $root ) {
				return self::finish( BLT_Documents_Render_Views::nothing( self::empty_message( $atts ) ), $atts, self::SHORTCODE );
			}

			$args['folder_ids'] = 'tree' === $atts['view'] || $atts['subfolders']
				? BLT_Documents_Folders::descendant_ids( (int) $root->id )
				: array( (int) $root->id );
		}

		$rows = BLT_Documents_Files::for_display( $args );

		// The SQL cap comes before permissions: in a full window, hidden
		// documents may have pushed viewable ones out of it.
		if ( 'show' !== $atts['locked'] && count( $rows ) >= self::MAX_ROWS
			&& count( BLT_Documents_Access::filter_viewable( $rows ) ) < $atts['limit'] ) {
			$rows = self::viewable_rows( $args );
		}

		$rows = (array) apply_filters( 'blt_documents_render_rows', $rows, $atts );

		if ( 'show' !== $atts['locked'] ) {
			$rows = BLT_Documents_Access::filter_viewable( $rows );
		}

		$rows = array_slice( $rows, 0, $atts['limit'] );

		if ( empty( $rows ) ) {
			return self::finish( BLT_Documents_Render_Views::nothing( self::empty_message( $atts ) ), $atts, self::SHORTCODE );
		}

		$items    = array();
		$versions = self::versions_for( $rows, $atts );

		foreach ( $rows as $row ) {
			$items[] = self::item( $row, $atts, $versions );
		}

		if ( 'tree' === $atts['view'] ) {
			$html = self::tree_html( $items, $root, $atts );
		} else {
			$html = BLT_Documents_Render_Views::collection( $atts['view'], $items, $root ? (string) $root->name : '', $atts['search'] );
		}

		return self::finish( $html, $atts, self::SHORTCODE );
	}

	/**
	 * The same query narrowed to documents this viewer may open, so that the
	 * cap counts only those. Reads every file in scope, one query per folder.
	 *
	 * @param array<string,mixed> $args Files::for_display() arguments.
	 * @return array<int,object>
	 */
	private static function viewable_rows( array $args ) {
		// Folder 0 holds the documents that are in no folder.
		$folder_ids = empty( $args['folder_ids'] )
			? array_merge( array( 0 ), array_keys( BLT_Documents_Folders::map() ) )
			: $args['folder_ids'];
		$ids        = array();

		foreach ( $folder_ids as $folder_id ) {
			foreach ( BLT_Documents_Access::filter_viewable( BLT_Documents_Files::get_by_folder( $folder_id ) ) as $file ) {
				$ids[] = (int) $file->id;
			}
		}

		// An empty ids filter would mean "any document".
		return $ids ? BLT_Documents_Files::for_display( array( 'ids' => $ids ) + $args ) : array();
	}

	/**
	 * [blt_document] callback.
	 *
	 * @param array<string,mixed>|string $raw Shortcode attributes.
	 * @return string Escaped HTML, or '' when there is nothing this viewer may open.
	 */
	public static function single_shortcode( $raw ) {
		$atts = apply_filters( 'blt_documents_render_atts', self::normalize_atts( $raw, self::SINGLE ), $raw, self::SINGLE );
		$id   = $atts['id'];

		if ( ! $id && '' !== $atts['slug'] ) {
			$file = BLT_Documents_Files::get_by_slug( $atts['slug'] );
			$id   = $file ? (int) $file->id : 0;
		}

		// An empty ids filter would mean "any document".
		if ( ! $id ) {
			return '';
		}

		$rows = BLT_Documents_Files::for_display(
			array(
				'ids'   => array( $id ),
				'limit' => 1,
			)
		);
		$rows = (array) apply_filters( 'blt_documents_render_rows', $rows, $atts );
		$rows = BLT_Documents_Access::filter_viewable( $rows );

		if ( empty( $rows ) ) {
			return '';
		}

		self::enqueue();

		$item = self::item( reset( $rows ), $atts, self::versions_for( $rows, $atts ) );

		return self::finish( BLT_Documents_Render_Views::single( $atts['view'], $item, $atts['label'] ), $atts, self::SINGLE );
	}

	/**
	 * Enqueue the assets for a shortcode that is rendering. Block themes render
	 * content before wp_enqueue_scripts, hence the registration here.
	 *
	 * @return void
	 */
	private static function enqueue() {
		self::register_assets();
		wp_enqueue_style( self::HANDLE );
		wp_enqueue_script( self::HANDLE );
	}

	/**
	 * Whether this viewer gets the previous versions of a document listed.
	 *
	 * @param object              $row  Row from Files::for_display().
	 * @param array<string,mixed> $atts Normalized attributes.
	 * @return bool
	 */
	private static function shows_history( $row, array $atts ) {
		return self::wants_history( $atts ) && BLT_Documents_Access::user_can_view( $row ) && BLT_Documents_Access::user_can_view_history( $row );
	}

	/**
	 * The versions of every document whose history will be listed, fetched in
	 * one query for the whole shortcode instead of one per document.
	 *
	 * @param array<int,object>   $rows Rows from Files::for_display().
	 * @param array<string,mixed> $atts Normalized attributes.
	 * @return array<int,array<int,object>> File id => versions, newest first.
	 */
	private static function versions_for( array $rows, array $atts ) {
		$ids = array();

		foreach ( $rows as $row ) {
			if ( self::shows_history( $row, $atts ) ) {
				$ids[] = (int) $row->id;
			}
		}

		return BLT_Documents_Versions::list_for_files( $ids );
	}

	/**
	 * Display data for one document, as this viewer may see it.
	 *
	 * @param object                       $row      Row from Files::for_display().
	 * @param array<string,mixed>          $atts     Normalized attributes.
	 * @param array<int,array<int,object>> $versions Versions from versions_for().
	 * @return array<string,mixed>
	 */
	private static function item( $row, array $atts, array $versions = array() ) {
		$locked = ! BLT_Documents_Access::user_can_view( $row );
		$ext    = self::extension( $row->original_filename );
		$type   = (string) $row->file_type;

		$item = array(
			'id'          => (int) $row->id,
			'folder_id'   => (int) $row->folder_id,
			'title'       => (string) $row->title,
			'description' => $locked ? '' : trim( (string) $row->description ),
			'type'        => 0 === strcasecmp( $type, $ext ) ? '' : $type,
			'ext'         => $ext,
			'size'        => $locked ? '' : self::size( $row->file_size ),
			'date'        => self::date( $row->updated_at ),
			'datetime'    => substr( (string) $row->updated_at, 0, 10 ),
			// The number would tell how often a restricted document was revised.
			'version'     => $locked ? 0 : (int) $row->version_number,
			'locked'      => $locked,
			'url'         => $locked ? '' : BLT_Documents_Links::url( $row ),
			'login_url'   => $locked && ! is_user_logged_in() ? wp_login_url( self::current_url() ) : '',
			'history'     => array(),
		);

		// Permission is decided here, per row; the prefetched map is only the data.
		if ( ! $locked && self::shows_history( $row, $atts ) ) {
			$file_id = (int) $row->id;

			foreach ( isset( $versions[ $file_id ] ) ? $versions[ $file_id ] : BLT_Documents_Versions::list_for_file( $file_id ) as $version ) {
				if ( (int) $version->id === (int) $row->current_version_id ) {
					continue;
				}

				$item['history'][] = array(
					'version'  => (int) $version->version_number,
					'date'     => self::date( $version->created_at ),
					'datetime' => substr( (string) $version->created_at, 0, 10 ),
					'size'     => self::size( $version->file_size ),
					'url'      => BLT_Documents_Links::url( $row, (int) $version->version_number ),
				);
			}
		}

		return (array) apply_filters( 'blt_documents_render_item', $item, $row, $atts );
	}

	/**
	 * Whether the shortcode asks for previous versions. Permission is separate.
	 *
	 * The inline link view only gets the (block-level) list when asked outright.
	 *
	 * @param array<string,mixed> $atts Normalized attributes.
	 * @return bool
	 */
	private static function wants_history( array $atts ) {
		if ( 'link' === $atts['view'] ) {
			return 'show' === $atts['versions'];
		}

		return 'hide' !== $atts['versions'];
	}

	/**
	 * Markup for view="tree".
	 *
	 * @param array<int,array<string,mixed>> $items Display items.
	 * @param object|null                    $root  Folder the tree is rooted at.
	 * @param array<string,mixed>            $atts  Normalized attributes.
	 * @return string
	 */
	private static function tree_html( array $items, $root, array $atts ) {
		$folders   = BLT_Documents_Folders::map();
		$by_folder = array();
		$loose     = array();

		foreach ( $items as $item ) {
			if ( isset( $folders[ $item['folder_id'] ] ) ) {
				$by_folder[ $item['folder_id'] ][] = $item;
			} else {
				$loose[] = $item;
			}
		}

		$nodes = BLT_Documents_Folders::tree();

		if ( $root ) {
			$node  = self::find_node( $nodes, (int) $root->id );
			$nodes = $node ? array( $node ) : array();
		}

		return BLT_Documents_Render_Views::tree( self::prune_tree( $nodes, $by_folder ), $loose, $atts['search'] );
	}

	/**
	 * Empty-state text.
	 *
	 * @param array<string,mixed> $atts Normalized attributes.
	 * @return string Unescaped.
	 */
	private static function empty_message( array $atts ) {
		return (string) apply_filters( 'blt_documents_empty_message', __( 'No documents available.', 'blt-documents' ), $atts );
	}

	/**
	 * Apply the final HTML filter.
	 *
	 * @param string              $html      Markup.
	 * @param array<string,mixed> $atts      Normalized attributes.
	 * @param string              $shortcode Shortcode tag.
	 * @return string
	 */
	private static function finish( $html, array $atts, $shortcode ) {
		return (string) apply_filters( 'blt_documents_render_html', $html, $atts, $shortcode );
	}

	/**
	 * Human-readable size.
	 *
	 * @param mixed $bytes Size in bytes.
	 * @return string '' when unknown.
	 */
	private static function size( $bytes ) {
		return (int) $bytes > 0 ? (string) size_format( (int) $bytes, (int) $bytes >= 1048576 ? 1 : 0 ) : '';
	}

	/**
	 * A stored local datetime in the site's date format.
	 *
	 * @param mixed $mysql MySQL datetime.
	 * @return string
	 */
	private static function date( $mysql ) {
		$time = strtotime( (string) $mysql );

		return $time ? (string) date_i18n( get_option( 'date_format' ), $time ) : '';
	}

	/**
	 * URL of the page being viewed, on the configured host (for "log in" links).
	 *
	 * @return string
	 */
	private static function current_url() {
		$home = wp_parse_url( home_url() );

		if ( empty( $home['host'] ) || empty( $_SERVER['REQUEST_URI'] ) ) {
			return home_url( '/' );
		}

		$port = isset( $home['port'] ) ? ':' . $home['port'] : '';

		return $home['scheme'] . '://' . $home['host'] . $port . esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
	}
}
