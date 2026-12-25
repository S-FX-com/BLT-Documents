<?php
/**
 * REST API — the download route used by the admin history screen.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers wp-json/blt-documents/v1/download.
 *
 * The browser only ever sees this route — the R2 key, the Worker URL, and the
 * HMAC signature are all server-side. Every access rule lives in
 * BLT_Documents_Delivery, shared with the static share links. REST cookie
 * authentication applies: without a wp_rest nonce the caller counts as logged
 * out, whatever cookies it sends.
 */
class BLT_Documents_REST {

	/**
	 * Hook route registration and robots.txt disallow.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'robots_txt', array( __CLASS__, 'robots_txt' ), 10, 1 );
	}

	/**
	 * Register the download route.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			BLT_DOCUMENTS_REST_NS,
			'/download',
			array(
				'methods'             => WP_REST_Server::READABLE,
				// Access depends on the document and version, and is decided in
				// the callback by BLT_Documents_Delivery::resolve().
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'download' ),
				'args'                => array(
					'id'      => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'version' => array(
						'type'              => 'integer',
						'required'          => false,
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Keep the download route and the share links out of search indexes at the
	 * crawler level.
	 *
	 * The rules go out as a group of their own. Appended bare, they would
	 * belong to whichever group another plugin added last (say one that shuts
	 * out a single crawler) and bind no other crawler. Parsers merge this group
	 * with the "User-agent: *" group WordPress writes.
	 *
	 * @param string $output Existing robots.txt body.
	 * @return string
	 */
	public static function robots_txt( $output ) {
		$output .= "\nUser-agent: *\n";

		foreach ( array_merge( array( self::route_path() ), BLT_Documents_Links::robots_paths() ) as $path ) {
			$output .= 'Disallow: ' . $path . "\n";
		}

		return $output;
	}

	/**
	 * The download route as robots.txt has to name it: the path, and the query
	 * string on plain permalinks, of the URL WordPress really serves it on.
	 *
	 * @return string
	 */
	private static function route_path() {
		$parts = wp_parse_url( rest_url( BLT_DOCUMENTS_REST_NS . '/' ) );
		$path  = is_array( $parts ) && isset( $parts['path'] ) ? $parts['path'] : '/';

		return $path . ( is_array( $parts ) && isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	/**
	 * Resolve the requested version and stream it.
	 *
	 * @param WP_REST_Request $request Request. "version" is a version row id.
	 * @return WP_Error Only on failure; exits once the file has been streamed.
	 */
	public static function download( $request ) {
		$file    = BLT_Documents_Files::get( absint( $request['id'] ) );
		$version = BLT_Documents_Delivery::resolve( $file, 0, absint( $request['version'] ) );
		$error   = is_wp_error( $version ) ? $version : BLT_Documents_Delivery::send( $file, $version );

		BLT_Documents_Delivery::send_privacy_headers();

		return $error;
	}
}
