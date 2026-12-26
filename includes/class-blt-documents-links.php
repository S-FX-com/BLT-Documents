<?php
/**
 * Static share links.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gives every document a stable URL on the WordPress site — /{base}/{slug}/ —
 * that always serves its current version, and /{base}/{slug}/v/{n}/ for a
 * specific one. The link names a document, never a file: each request goes
 * through BLT_Documents_Delivery, which applies the permission locks.
 */
class BLT_Documents_Links {

	const DEFAULT_BASE = 'doc';
	const VAR_DOC      = 'blt_doc';
	const VAR_VERSION  = 'blt_v';

	/**
	 * Bases that would shadow WordPress routes. Anything starting "wp-" is
	 * rejected as well.
	 */
	const RESERVED = array( 'feed', 'page', 'comments', 'embed', 'index', 'author', 'category', 'tag', 'search', 'attachment' );

	/**
	 * Hook the rewrite rules and the request handler.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_rules' ) );
		// Late, so a flush sees the rules every other plugin registers on init.
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 999 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'parse_request', array( __CLASS__, 'handle_request' ) );
	}

	/**
	 * Normalize a link base.
	 *
	 * @param mixed $value Raw base.
	 * @return string Valid base, or '' when unusable or reserved.
	 */
	public static function sanitize_base( $value ) {
		$base = is_string( $value ) ? sanitize_title( $value ) : '';

		// ASCII only (a percent-encoded base cannot be matched reliably), and
		// not all digits, which would shadow year archives.
		if ( ! preg_match( '/^[a-z0-9_-]{1,64}$/', $base ) || ctype_digit( $base ) ) {
			return '';
		}

		if ( 0 === strpos( $base, 'wp-' ) || in_array( $base, self::RESERVED, true ) ) {
			return '';
		}

		return $base;
	}

	/**
	 * The configured link base.
	 *
	 * @return string
	 */
	public static function base() {
		$base = self::sanitize_base( BLT_Documents_Settings::get( 'link_base' ) );

		return '' !== $base ? $base : self::DEFAULT_BASE;
	}

	/**
	 * Why a link base cannot be used on this site because other content already
	 * has addresses under that word.
	 *
	 * The share-link rules outrank every other rewrite rule, so a base that is
	 * also the first word of other addresses would turn those into 404s.
	 * BLT_Documents_Settings::save() keeps the stored base instead of one this
	 * method objects to. A base that is already stored keeps working whatever
	 * this returns: changing it would break the links already handed out.
	 *
	 * @param mixed $base Candidate base.
	 * @return string Unescaped reason for the administrator, or '' when nothing else uses the word.
	 */
	public static function base_collision( $base ) {
		$base = is_string( $base ) ? sanitize_title( $base ) : '';

		if ( '' === $base ) {
			return '';
		}

		foreach ( self::claimed_paths() as $claim ) {
			// Only the first word matters: that is where the share-link rules match.
			if ( strtok( strtolower( trim( $claim[0], '/' ) ), '/' ) === $base ) {
				return sprintf( $claim[1], $base, $claim[2] );
			}
		}

		return '';
	}

	/**
	 * Everything an administrator should know before using a link base.
	 *
	 * Returns the reason the base would be refused (not a usable word, or
	 * base_collision()), or else a warning that does not stop it being saved:
	 * a published page already living at /{base}/.
	 *
	 * @param mixed $base Candidate base.
	 * @return string Unescaped message, or '' when the base is free.
	 */
	public static function base_conflict( $base ) {
		$clean = self::sanitize_base( $base );

		if ( '' === $clean ) {
			return __( 'This cannot be used as a link base. Use lowercase letters, numbers and hyphens, and not a word WordPress reserves, such as "feed", "page" or anything starting with "wp-".', 'blt-documents' );
		}

		$collision = self::base_collision( $clean );

		if ( '' !== $collision ) {
			return $collision;
		}

		$page = get_page_by_path( $clean );

		if ( $page && 'publish' === $page->post_status ) {
			return sprintf(
				/* translators: 1: link base, 2: page title. */
				__( 'The page "%2$s" already lives at /%1$s/. It and its subpages keep opening, but search engines are asked not to crawl addresses under /%1$s/, and a document takes the address of any subpage that has the same slug.', 'blt-documents' ),
				$clean,
				$page->post_title
			);
		}

		return '';
	}

	/**
	 * Static share URL of a document.
	 *
	 * @param object $file           File row (needs ->slug).
	 * @param int    $version_number Version number, or 0 for "always the latest".
	 * @return string Unescaped URL.
	 */
	public static function url( $file, $version_number = 0 ) {
		$slug      = isset( $file->slug ) ? (string) $file->slug : '';
		$number    = absint( $version_number );
		$structure = (string) get_option( 'permalink_structure' );

		if ( '' === $structure ) {
			return home_url( '/?' . self::VAR_DOC . '=' . $slug . ( $number ? '&' . self::VAR_VERSION . '=' . $number : '' ) );
		}

		return home_url( self::prefix( $structure ) . self::base() . '/' . $slug . '/' . ( $number ? 'v/' . $number . '/' : '' ) );
	}

	/**
	 * What robots.txt has to disallow to keep crawlers off the share links.
	 *
	 * Paths are relative to the domain root and spelled the way url() builds
	 * the links on this site: under the directory WordPress is served from,
	 * and behind index.php/ where the permalink structure has it. The query
	 * form reaches a document under every permalink setting.
	 *
	 * @return array<int,string>
	 */
	public static function robots_paths() {
		$structure = (string) get_option( 'permalink_structure' );
		$root      = '/' . ltrim( trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ) . '/', '/' );
		$paths     = array( $root . '?' . self::VAR_DOC . '=' );

		if ( '' !== $structure ) {
			$paths[] = $root . ltrim( self::prefix( $structure ), '/' ) . self::base() . '/';
		}

		return $paths;
	}

	/**
	 * The plugin's rewrite rules.
	 *
	 * @return array<string,string> Regex => query.
	 */
	public static function rules() {
		$base = self::base();

		return array(
			'^' . $base . '/([^/]+)/?$'            => 'index.php?' . self::VAR_DOC . '=$matches[1]',
			'^' . $base . '/([^/]+)/v/([0-9]+)/?$' => 'index.php?' . self::VAR_DOC . '=$matches[1]&' . self::VAR_VERSION . '=$matches[2]',
		);
	}

	/**
	 * Register the rewrite rules.
	 *
	 * @return void
	 */
	public static function register_rules() {
		foreach ( self::rules() as $regex => $query ) {
			add_rewrite_rule( $regex, $query, 'top' );
		}
	}

	/**
	 * Rebuild the stored rewrite rules when ours are not among them.
	 *
	 * Covers file-copy updates (no activation hook) and a changed link base,
	 * with no option of our own. Plain permalinks store no rules, and an empty
	 * rule set is rebuilt by WordPress itself, so neither triggers a flush.
	 *
	 * @return void
	 */
	public static function maybe_flush() {
		$stored = get_option( 'rewrite_rules' );

		if ( '' === (string) get_option( 'permalink_structure' ) || ! is_array( $stored ) || empty( $stored ) ) {
			return;
		}

		if ( array_diff_key( self::rules(), $stored ) ) {
			flush_rewrite_rules( false );
		}
	}

	/**
	 * Register the public query vars.
	 *
	 * @param array<int,string> $vars Query vars.
	 * @return array<int,string>
	 */
	public static function query_vars( $vars ) {
		$vars[] = self::VAR_DOC;
		$vars[] = self::VAR_VERSION;

		return $vars;
	}

	/**
	 * Serve a share link before the main query runs.
	 *
	 * @param WP $wp WordPress environment.
	 * @return void Exits unless the request is not for a document, is a 404, or
	 *              belongs to a page.
	 */
	public static function handle_request( $wp ) {
		if ( is_admin() || ! isset( $wp->query_vars[ self::VAR_DOC ] ) ) {
			return;
		}

		$slug   = $wp->query_vars[ self::VAR_DOC ];
		$number = self::parse_version( isset( $wp->query_vars[ self::VAR_VERSION ] ) ? $wp->query_vars[ self::VAR_VERSION ] : null );
		$file   = is_string( $slug ) && false !== $number ? BLT_Documents_Files::get_by_slug( $slug ) : null;

		if ( ! $file ) {
			$fallback = self::fallback_query( $wp );

			if ( $fallback ) {
				// Not a document at all: give the address back to the page that
				// lives there. Nothing document-related is sent, so the page is
				// cached and indexed like any other.
				unset( $wp->query_vars[ self::VAR_DOC ] );
				$wp->query_vars = array_merge( $wp->query_vars, $fallback );
				return;
			}
		}

		$version = BLT_Documents_Delivery::resolve( $file, (int) $number );
		$error   = is_wp_error( $version ) ? $version : BLT_Documents_Delivery::send( $file, $version );

		// Only errors get here: send() exits once it has streamed the file.
		$status = BLT_Documents_Delivery::error_status( $error );

		BLT_Documents_Delivery::send_privacy_headers();

		if ( 404 === $status ) {
			// The same request WordPress builds for any unknown URL, so the
			// theme renders its own 404 page.
			$wp->query_vars = array( 'error' => '404' );
			return;
		}

		if ( 401 === $status ) {
			// The login URL is this site's own configuration and may be on another
			// host (single sign-on, or a WordPress Address that differs from the
			// Site Address). wp_safe_redirect() would swap such a host for
			// wp-admin and lose the way back to the document, so this does what
			// core's auth_redirect() does. The only request-derived part is the
			// document's own URL, passed as a parameter.
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			wp_redirect( wp_login_url( self::url( $file, (int) $number ) ) );
			exit;
		}

		wp_die(
			esc_html( $error->get_error_message() ),
			esc_html__( 'Document unavailable', 'blt-documents' ),
			array( 'response' => (int) $status )
		);
	}

	/**
	 * The page a share-link address belongs to when no document does.
	 *
	 * The share-link rules catch every /{base}/{anything}/ address. Where a page
	 * lives at /{base}/, that includes its subpages and the page's own numbered,
	 * comment, feed, embed and trackback addresses. Each keeps working as long as no
	 * document has that slug. A document in any state keeps the address to
	 * itself, a draft or trashed one too: its link answers 404 and never shows a
	 * page instead.
	 *
	 * @param WP $wp WordPress environment.
	 * @return array<string,string> Query vars that show the page, or an empty array.
	 */
	public static function fallback_query( $wp ) {
		$slug = isset( $wp->query_vars[ self::VAR_DOC ] ) ? $wp->query_vars[ self::VAR_DOC ] : null;

		if ( ! is_string( $slug ) || '' === $slug || isset( $wp->query_vars[ self::VAR_VERSION ] ) ) {
			return array();
		}

		$base = self::base();
		$path = $base . '/' . $slug;

		// Only the pretty address itself can be a page: ?blt_doc= added to some
		// other URL names a document and nothing else.
		if ( ! isset( $wp->request ) || trim( (string) $wp->request, '/' ) !== $path || self::slug_exists( $slug ) ) {
			return array();
		}

		$page = get_page_by_path( $path );
		$vars = array();

		if ( ! $page ) {
			$vars = self::page_view_vars( $slug );
			$page = $vars ? get_page_by_path( $base ) : null;
		}

		if ( ! $page || ! self::may_show_page( $page ) ) {
			return array();
		}

		return array( 'pagename' => (string) get_page_uri( $page ) ) + $vars;
	}

	/**
	 * The query vars for a page's own address one segment below it. Pure.
	 *
	 * @param string $segment Last part of the address.
	 * @return array<string,string> Empty when the segment is not such an address.
	 */
	public static function page_view_vars( $segment ) {
		if ( ctype_digit( $segment ) ) {
			return array( 'page' => $segment );
		}

		if ( in_array( $segment, array( 'feed', 'rdf', 'rss', 'rss2', 'atom' ), true ) ) {
			return array( 'feed' => $segment );
		}

		if ( 'embed' === $segment ) {
			return array( 'embed' => 'true' );
		}

		if ( 'trackback' === $segment ) {
			return array( 'tb' => '1' );
		}

		return preg_match( '/^comment-page-([0-9]+)$/', $segment, $match )
			? array( 'cpage' => $match[1] )
			: array();
	}

	/**
	 * Whether this visitor would be shown a page at all.
	 *
	 * @param object $page Post object.
	 * @return bool
	 */
	private static function may_show_page( $page ) {
		if ( 'publish' === $page->post_status ) {
			return true;
		}

		return 'private' === $page->post_status && current_user_can( 'read_page', $page->ID );
	}

	/**
	 * Parse the version query var.
	 *
	 * @param mixed $value Raw query var (null = not requested).
	 * @return int|false Version number, 0 for the current version, false when invalid.
	 */
	public static function parse_version( $value ) {
		if ( null === $value ) {
			return 0;
		}

		return is_string( $value ) && ctype_digit( $value ) && (int) $value > 0 ? (int) $value : false;
	}

	/**
	 * What precedes the base in a share link: "/", or "/index.php/" on the
	 * "almost pretty" permalinks of servers without URL rewriting.
	 *
	 * @param string $structure Permalink structure.
	 * @return string
	 */
	private static function prefix( $structure ) {
		return preg_match( '#^/*index\.php#', $structure ) ? '/index.php/' : '/';
	}

	/**
	 * Whether any document, trashed ones included, has a slug.
	 *
	 * @param string $slug Slug as requested.
	 * @return bool
	 */
	private static function slug_exists( $slug ) {
		global $wpdb;

		$table = BLT_Documents_Files::table();
		$slug  = sanitize_title( $slug );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return '' !== $slug && null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s LIMIT 1", $slug ) );
	}

	/**
	 * Address prefixes WordPress content already answers on, each with the
	 * message for a base that would take its first word.
	 *
	 * Paths are relative to the site address, without index.php/, which is how
	 * rewrite rules see a request.
	 *
	 * @return array<int,array{0:string,1:string,2:string}> Path, message (%1$s = the base, %2$s = the third entry), name of what lives there.
	 */
	private static function claimed_paths() {
		$structure = (string) get_option( 'permalink_structure' );
		$cut       = strpos( $structure, '%' );

		// The fixed start of post permalinks, e.g. "blog/" for /blog/%postname%/.
		// Content registered "with front" sits behind it as well.
		$front  = (string) preg_replace( '#^/*(index\.php/+)?#', '', false === $cut ? '' : substr( $structure, 0, $cut ) );
		$claims = array();

		if ( '' !== $front ) {
			/* translators: %1$s: link base. */
			$claims[] = array( $front, __( '"%1$s" is the first word of the address of every post on this site (see Settings > Permalinks), so those posts would stop opening.', 'blt-documents' ), '' );
		}

		$category_base = trim( (string) get_option( 'category_base' ), '/' );
		$tag_base      = trim( (string) get_option( 'tag_base' ), '/' );

		if ( '' !== $category_base ) {
			/* translators: %1$s: link base. */
			$claims[] = array( $front . $category_base, __( '"%1$s" is the category base of this site (see Settings > Permalinks), so category archives would stop opening.', 'blt-documents' ), '' );
		}

		if ( '' !== $tag_base ) {
			/* translators: %1$s: link base. */
			$claims[] = array( $front . $tag_base, __( '"%1$s" is the tag base of this site (see Settings > Permalinks), so tag archives would stop opening.', 'blt-documents' ), '' );
		}

		if ( 0 === strpos( (string) preg_replace( '#^/*(index\.php/+)?#', '', $structure ), '%category%' ) ) {
			$categories = get_categories(
				array(
					'parent'     => 0,
					'hide_empty' => false,
				)
			);

			// Only top-level slugs can be the first word of a post's address.
			foreach ( $categories as $category ) {
				/* translators: 1: link base, 2: category name. */
				$claims[] = array( $category->slug, __( '"%1$s" is the first word of the address of every post in the category "%2$s", so those posts would stop opening.', 'blt-documents' ), $category->name );
			}
		}

		$objects = array_merge(
			array_values( get_post_types( array( 'publicly_queryable' => true ), 'objects' ) ),
			array_values( get_taxonomies( array( 'publicly_queryable' => true ), 'objects' ) )
		);

		foreach ( $objects as $object ) {
			// No rewrite rules, no addresses to take.
			if ( ! is_array( $object->rewrite ) || empty( $object->rewrite['slug'] ) ) {
				continue;
			}

			$before = ! isset( $object->rewrite['with_front'] ) || $object->rewrite['with_front'] ? $front : '';
			$label  = isset( $object->label ) && '' !== (string) $object->label ? (string) $object->label : (string) $object->name;
			$slugs  = array( $object->rewrite['slug'] );

			// A post type archive can have an address of its own.
			if ( isset( $object->has_archive ) && is_string( $object->has_archive ) && '' !== $object->has_archive ) {
				$slugs[] = $object->has_archive;
			}

			foreach ( $slugs as $slug ) {
				/* translators: 1: link base, 2: name of a content type or taxonomy, e.g. "Products". */
				$claims[] = array( $before . $slug, __( '"%1$s" is already the first word of the addresses of "%2$s" on this site, which would stop opening.', 'blt-documents' ), $label );
			}
		}

		return $claims;
	}
}
