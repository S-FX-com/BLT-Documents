<?php
/**
 * Document delivery: the single path from a request to a file's bytes.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves which version a visitor may have, fetches it through the Worker and
 * streams it. The static share link and the REST route both come through here,
 * so neither can skip a permission lock the other enforces.
 */
class BLT_Documents_Delivery {

	/**
	 * Resolve a file + version for the current visitor.
	 *
	 * Without history access, every request for a version other than the
	 * current one gets the same refusal whether or not that version exists, so
	 * the response never reveals how many versions a document has.
	 *
	 * @param object|null $file           File row.
	 * @param int         $version_number Version number (0 = current).
	 * @param int         $version_id     Version row id; wins over the number when set.
	 * @return object|WP_Error Version row, or an error whose data carries the HTTP status.
	 */
	public static function resolve( $file, $version_number = 0, $version_id = 0 ) {
		if ( ! is_object( $file ) || ! in_array( $file->status, array( 'published', 'draft' ), true ) ) {
			return self::not_found();
		}

		if ( ! BLT_Documents_Access::user_can_view( $file ) ) {
			// A draft must be indistinguishable from a document that does not exist.
			return 'draft' === $file->status ? self::not_found() : self::denied();
		}

		$version_number = absint( $version_number );
		$version_id     = absint( $version_id );
		$current        = $file->current_version_id ? self::owned( $file, BLT_Documents_Versions::get( $file->current_version_id ) ) : null;

		if ( $version_id ) {
			$is_current = $current && (int) $current->id === $version_id;
		} elseif ( $version_number ) {
			$is_current = $current && (int) $current->version_number === $version_number;
		} else {
			$is_current = true;
		}

		if ( $is_current ) {
			return $current ? $current : self::not_found();
		}

		if ( ! BLT_Documents_Access::user_can_view_history( $file ) ) {
			return self::denied();
		}

		$version = $version_id
			? BLT_Documents_Versions::get( $version_id )
			: BLT_Documents_Versions::get_by_number( $file->id, $version_number );
		$version = self::owned( $file, $version );

		return $version ? $version : self::not_found();
	}

	/**
	 * Stream a version to the browser and exit.
	 *
	 * Performs no access check: only pass a version that resolve() returned.
	 * A HEAD request is answered from the version record, without touching R2.
	 *
	 * Nothing is sent once the response has started: without its headers a
	 * document would go out as text/html on this origin, cacheable and without
	 * nosniff. That request gets an error and no document bytes.
	 *
	 * @param object $file    File row.
	 * @param object $version Version row.
	 * @return WP_Error Only when the document could not be delivered; exits otherwise.
	 */
	public static function send( $file, $version ) {
		$mime     = self::content_type( $version->mime_type );
		$filename = '' !== (string) $version->original_filename ? $version->original_filename : 'document-' . absint( $file->id );
		$size     = (int) $version->file_size;

		// Before the storage round trip and the download action, so neither
		// happens for a file that cannot be delivered.
		if ( headers_sent( $source, $line ) ) {
			return self::unavailable( self::output_started( $source, $line ) );
		}

		if ( self::is_head_request() ) {
			self::send_headers( $filename, $mime, $size );
			exit;
		}

		$object = BLT_Documents_Worker_Client::get_object_to_file( $version->r2_key, $size );

		if ( is_wp_error( $object ) ) {
			return self::unavailable( $object );
		}

		$path   = $object['file'];
		$actual = (int) filesize( $path );

		if ( $size > 0 && $actual !== $size ) {
			wp_delete_file( $path );
			return self::unavailable( new WP_Error( 'blt_documents_incomplete', __( 'Storage returned an incomplete file.', 'blt-documents' ) ) );
		}

		/**
		 * Fires just before a document is streamed (not for HEAD requests).
		 *
		 * @param object $file    File row.
		 * @param object $version Version row.
		 * @param int    $user_id Current user id (0 = logged out).
		 */
		do_action( 'blt_documents_download', $file, $version, get_current_user_id() );

		// A listener can start the response too.
		if ( headers_sent( $source, $line ) ) {
			wp_delete_file( $path );
			return self::unavailable( self::output_started( $source, $line ) );
		}

		self::send_headers( $filename, $mime, $actual );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming a local temp file to the client.
		readfile( $path );

		wp_delete_file( $path );

		exit;
	}

	/**
	 * Headers that keep a response out of caches and search indexes.
	 *
	 * @return void
	 */
	public static function send_privacy_headers() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Convention shared by the page-cache plugins.
			define( 'DONOTCACHEPAGE', true );
		}

		if ( headers_sent() ) {
			return;
		}

		nocache_headers();
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'X-Content-Type-Options: nosniff', true );
		header( 'Referrer-Policy: no-referrer', true );
	}

	/**
	 * Build a Content-Disposition value: an ASCII filename for old clients plus
	 * the RFC 5987 filename* that current ones prefer.
	 *
	 * @param string $filename Original filename.
	 * @param bool   $inline   Display in the browser instead of downloading.
	 * @return string
	 */
	public static function content_disposition( $filename, $inline = false ) {
		$filename = sanitize_file_name( $filename );
		$ascii    = trim( (string) preg_replace( '/[^A-Za-z0-9._ -]+/', '', remove_accents( $filename ) ) );

		// Nothing readable left of a non-Latin name: keep only the extension.
		if ( '' === $ascii || '.' === $ascii[0] ) {
			$ascii = 'document' . $ascii;
		}

		if ( '' === $filename ) {
			$filename = $ascii;
		}

		return ( $inline ? 'inline' : 'attachment' ) . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode( $filename );
	}

	/**
	 * HTTP status carried by an error (500 when it has none).
	 *
	 * @param WP_Error $error Error.
	 * @return int
	 */
	public static function error_status( $error ) {
		$data = $error->get_error_data();

		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
	}

	/**
	 * Send the response headers and discard any buffered output.
	 *
	 * @param string $filename Download filename.
	 * @param string $mime     Content type.
	 * @param int    $size     Body size in bytes.
	 * @return void
	 */
	private static function send_headers( $filename, $mime, $size ) {
		// Compression would invalidate the Content-Length sent below.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky -- Hosts may lock the setting.
		@ini_set( 'zlib.output_compression', 'Off' );

		// Stray output would corrupt the file. A buffer that refuses to close
		// must end the loop, not spin it.
		while ( ob_get_level() > 0 && @ob_end_clean() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.CodeAnalysis.EmptyStatement.DetectedWhile
			continue;
		}

		$inline = 'application/pdf' === $mime && BLT_Documents_Settings::get( 'pdf_inline' );

		status_header( 200 );
		self::send_privacy_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: ' . self::content_disposition( $filename, $inline ) );
		header( 'Content-Length: ' . $size );
		header( 'Accept-Ranges: none' );

		if ( $inline ) {
			// "Content-Security-Policy: sandbox" is the usual hardening for user
			// files shown inline, but Chromium refuses to load its PDF viewer in a
			// sandboxed document, so the PDF would simply not display. It is not
			// needed either: what sandbox guards against is a file being run as
			// HTML on this origin, and an exact application/pdf type together with
			// nosniff already rules that out (scripts inside a PDF run in the
			// viewer's own sandbox, not on this origin). Restricting script or
			// object sources also breaks some viewers. frame-ancestors does not
			// affect rendering, and stops other sites from embedding the document.
			header( "Content-Security-Policy: frame-ancestors 'self'" );
		}
	}

	/**
	 * A well-formed content type, or the generic binary one.
	 *
	 * @param mixed $mime Stored mime type.
	 * @return string
	 */
	private static function content_type( $mime ) {
		$mime = strtolower( trim( (string) $mime ) );

		return preg_match( '#^[a-z0-9][a-z0-9.+-]*/[a-z0-9][a-z0-9.+-]*$#', $mime ) ? $mime : 'application/octet-stream';
	}

	/**
	 * Whether the client asked for headers only.
	 *
	 * @return bool
	 */
	private static function is_head_request() {
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'HEAD' === $_SERVER['REQUEST_METHOD'];
	}

	/**
	 * A version row, only if it belongs to the file.
	 *
	 * @param object      $file    File row.
	 * @param object|null $version Version row.
	 * @return object|null
	 */
	private static function owned( $file, $version ) {
		return $version && (int) $version->file_id === (int) $file->id ? $version : null;
	}

	/**
	 * Uniform 404 for anything that does not exist as far as the visitor knows.
	 *
	 * @return WP_Error
	 */
	private static function not_found() {
		return new WP_Error(
			'blt_documents_not_found',
			__( 'Document not found.', 'blt-documents' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Refusal: 401 when logging in might help, 403 when it cannot.
	 *
	 * @return WP_Error
	 */
	private static function denied() {
		if ( is_user_logged_in() ) {
			return new WP_Error(
				'blt_documents_forbidden',
				__( 'You do not have permission to open this document.', 'blt-documents' ),
				array( 'status' => 403 )
			);
		}

		return new WP_Error(
			'blt_documents_login_required',
			__( 'Please log in to open this document.', 'blt-documents' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * The error for a response that some other code already started.
	 *
	 * @param string $source File the output came from ('' when unknown).
	 * @param int    $line   Line in that file.
	 * @return WP_Error Shown to document managers only, see unavailable().
	 */
	private static function output_started( $source, $line ) {
		return new WP_Error(
			'blt_documents_output_started',
			sprintf(
				/* translators: 1: file path, 2: line number. */
				__( 'Other code on this site had already started the response (output began at %1$s, line %2$d), so the document could not be sent safely.', 'blt-documents' ),
				'' !== (string) $source ? $source : __( 'an unknown file', 'blt-documents' ),
				(int) $line
			)
		);
	}

	/**
	 * Turn a storage failure into a response that is safe to show.
	 *
	 * Transport errors name the Worker's host, which must never reach the
	 * browser, so only document managers see the underlying message.
	 *
	 * @param WP_Error $error Error from the Worker client.
	 * @return WP_Error
	 */
	private static function unavailable( $error ) {
		$message = __( 'This document is temporarily unavailable. Please try again later.', 'blt-documents' );

		if ( current_user_can( BLT_Documents_Roles::CAP_MANAGE ) ) {
			$message .= ' ' . $error->get_error_message();
		}

		return new WP_Error( 'blt_documents_unavailable', $message, array( 'status' => 502 ) );
	}
}
