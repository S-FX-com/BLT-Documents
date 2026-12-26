<?php
/**
 * Where document files are kept.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one way in to storage, plus what both ways of reaching it share.
 *
 * A site either talks to its own R2 bucket (BLT_Documents_R2_Client) or to a
 * BLT Documents Worker (BLT_Documents_Worker_Client). Object keys are the same
 * either way, so a site can change from one to the other on the same bucket
 * without moving a file.
 */
class BLT_Documents_Storage {

	/**
	 * The client class for the configured storage mode.
	 *
	 * @return string
	 */
	private static function client() {
		return 'worker' === BLT_Documents_Settings::storage_mode() ? 'BLT_Documents_Worker_Client' : 'BLT_Documents_R2_Client';
	}

	/**
	 * Verify connectivity and credentials.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function health() {
		$client = self::client();

		return $client::health();
	}

	/**
	 * Whether a stored file can be found, where that is cheap to ask.
	 *
	 * @param string $key R2 object key.
	 * @return bool|null Null when only downloading it would tell (Worker).
	 */
	public static function has_object( $key ) {
		return 'worker' === BLT_Documents_Settings::storage_mode() ? null : BLT_Documents_R2_Client::has_object( $key );
	}

	/**
	 * Upload a local file under the given key. An existing object is never
	 * replaced; sending the same bytes again succeeds.
	 *
	 * @param string $key       R2 object key.
	 * @param string $file_path Absolute path to the local file.
	 * @param string $mime      Content type.
	 * @param string $sha256    Lowercase hex SHA-256 of the file (integrity).
	 * @return true|WP_Error
	 */
	public static function put_object( $key, $file_path, $mime, $sha256 ) {
		$client = self::client();

		return $client::put_object( $key, $file_path, $mime, $sha256 );
	}

	/**
	 * Fetch an object, streamed to a temporary local file the caller removes.
	 *
	 * @param string $key  R2 object key.
	 * @param int    $size Expected size in bytes (0 = unknown), for the timeout.
	 * @return array{file:string,mime:string}|WP_Error
	 */
	public static function get_object_to_file( $key, $size = 0 ) {
		$client = self::client();

		return $client::get_object_to_file( $key, $size );
	}

	/**
	 * Build the immutable R2 object key for a version.
	 *
	 * Structure: {site-id}/{folder-slug}/{file-slug}/v{n}-{sha12}.{ext}
	 *
	 * The content-hash fragment keeps two simultaneous uploads, which can both
	 * be handed the same version number, from writing to the same key. Keys made
	 * before it was introduced (v{n}.{ext}) stay valid: each version row stores
	 * its own key, and a key is never recomputed.
	 *
	 * @param string $folder_slug Folder slug.
	 * @param string $file_slug   File slug.
	 * @param int    $version     Version number.
	 * @param string $ext         File extension (no dot).
	 * @param string $sha256      Lowercase hex SHA-256 of the file ('' = old key shape).
	 * @return string
	 */
	public static function object_key( $folder_slug, $file_slug, $version, $ext, $sha256 = '' ) {
		$parts = array(
			sanitize_key( (string) BLT_Documents_Settings::get( 'site_id' ) ),
			self::key_segment( $folder_slug, 'folder' ),
			self::key_segment( $file_slug, 'file' ),
			'v' . absint( $version )
				. ( preg_match( '/^[a-f0-9]{64}$/', $sha256 ) ? '-' . substr( $sha256, 0, 12 ) : '' )
				. ( '' !== $ext ? '.' . preg_replace( '/[^a-z0-9]/', '', strtolower( $ext ) ) : '' ),
		);

		return implode( '/', array_filter( $parts, 'strlen' ) );
	}

	/**
	 * One path segment of an object key.
	 *
	 * WordPress percent-encodes non-Latin slugs, but the Worker only accepts
	 * [A-Za-z0-9/_.-] in a key. The encoded characters are dropped; file slugs
	 * start with the file id, so the key stays unique.
	 *
	 * @param string $slug     Slug.
	 * @param string $fallback Used when nothing is left.
	 * @return string
	 */
	private static function key_segment( $slug, $fallback ) {
		$slug = preg_replace( '/%[a-f0-9]{2}/', '', sanitize_title( $slug ) );
		$slug = trim( (string) preg_replace( '/[^a-z0-9_-]+/', '', $slug ), '-' );

		return '' !== $slug ? $slug : $fallback;
	}

	/**
	 * Seconds to allow for moving a number of bytes.
	 *
	 * Assumes no less than 256 KB/s and stops at 30 minutes. This is a ceiling
	 * for slow links, not an expected duration.
	 *
	 * @param int $bytes Transfer size.
	 * @param int $base  Allowance for the request itself.
	 * @return int
	 */
	public static function transfer_timeout( $bytes, $base = 30 ) {
		return min( 1800, $base + (int) ceil( max( 0, (int) $bytes ) / ( 256 * 1024 ) ) );
	}

	/**
	 * Let a long transfer outlive the default PHP execution limit.
	 *
	 * @param int $timeout HTTP timeout in seconds.
	 * @return void
	 */
	public static function extend_time_limit( $timeout ) {
		$limit = (int) ini_get( 'max_execution_time' );

		// 0 is "unlimited" (the WP-CLI default) and must stay that way.
		if ( $limit > 0 && $limit < $timeout + 30 && function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hosts may forbid it.
			@set_time_limit( $timeout + 30 );
		}
	}

	/**
	 * Send a local file as a request body without holding it in memory.
	 *
	 * The WP HTTP API only takes a body as a string. Its cURL transport fires
	 * http_api_curl once the handle is set up and just before it executes, which
	 * is where the (empty) string body is swapped for a file handle. The size is
	 * always declared: R2 does not accept a stream of unknown length. A host
	 * without cURL sends the file from memory, if there is room for it.
	 *
	 * @param string   $path   Local file.
	 * @param int      $size   File size.
	 * @param string   $method HTTP method the server expects.
	 * @param callable $send   Performs the request: receives the WP HTTP
	 *                         arguments to merge in, returns the response.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function send_file( $path, $size, $method, callable $send ) {
		$timeout = self::transfer_timeout( $size, 60 );

		self::extend_time_limit( $timeout );

		$response = self::send_streamed( $path, $size, $method, $timeout, $send );

		return null !== $response ? $response : self::send_buffered( $path, $size, $timeout, $send );
	}

	/**
	 * Upload with the body read from disk by cURL.
	 *
	 * @param string   $path    Local file.
	 * @param int      $size    File size.
	 * @param string   $method  HTTP method.
	 * @param int      $timeout HTTP timeout.
	 * @param callable $send    Performs the request.
	 * @return array<string,mixed>|WP_Error|null Null when the request did not go
	 *                                           through cURL, so no file was sent.
	 */
	private static function send_streamed( $path, $size, $method, $timeout, callable $send ) {
		// Without these WordPress does not use cURL, and the request would go
		// out with an empty body.
		if ( ! function_exists( 'curl_setopt_array' ) || ! function_exists( 'curl_init' ) || ! function_exists( 'curl_exec' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- cURL needs a real file handle.
		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return new WP_Error( 'blt_documents_read_failed', __( 'Could not read the upload file.', 'blt-documents' ) );
		}

		$marker   = wp_generate_uuid4();
		$attached = false;
		$attach   = function ( $curl, $request ) use ( $handle, $size, $method, $marker, &$attached ) {
			// Only this very request; anything else sent meanwhile is not ours.
			if ( ! isset( $request['blt_documents_upload'] ) || $marker !== $request['blt_documents_upload'] ) {
				return;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- The handle belongs to the WP HTTP API.
			$attached = curl_setopt_array(
				$curl,
				array(
					CURLOPT_UPLOAD        => true,
					// CURLOPT_UPLOAD implies PUT; the Worker's contract is POST.
					CURLOPT_CUSTOMREQUEST => $method,
					CURLOPT_INFILE        => $handle,
					CURLOPT_INFILESIZE    => $size,
				)
			);
		};

		add_action( 'http_api_curl', $attach, 99, 2 );

		try {
			$response = $send(
				array(
					'method'               => $method,
					'timeout'              => $timeout,
					'blt_documents_upload' => $marker,
				)
			);
		} finally {
			remove_action( 'http_api_curl', $attach, 99 );
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Opened above.
		}

		// If the hook never ran, the server was sent an empty body and refused it
		// (or something answered in its place). A transport error stands as is.
		return $attached || is_wp_error( $response ) ? $response : null;
	}

	/**
	 * Upload with the whole file in memory, for hosts without cURL.
	 *
	 * @param string   $path    Local file.
	 * @param int      $size    File size.
	 * @param int      $timeout HTTP timeout.
	 * @param callable $send    Performs the request.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function send_buffered( $path, $size, $timeout, callable $send ) {
		wp_raise_memory_limit( 'admin' );

		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		// The stream transport copies the body when it assembles the request.
		if ( $limit > 0 && memory_get_usage( true ) + 3 * $size > $limit ) {
			return new WP_Error( 'blt_documents_no_memory', __( 'This file is too large to upload without the PHP cURL extension. Ask your host to enable cURL, or raise the PHP memory limit.', 'blt-documents' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temp file, not a remote fetch.
		$bytes = file_get_contents( $path );

		if ( false === $bytes ) {
			return new WP_Error( 'blt_documents_read_failed', __( 'Could not read the upload file.', 'blt-documents' ) );
		}

		return $send(
			array(
				'timeout' => $timeout,
				'body'    => $bytes,
			)
		);
	}

	/**
	 * An empty private temp file for a download.
	 *
	 * The file is also removed at shutdown, in case the visitor disconnects or
	 * PHP times out before the caller gets to delete it.
	 *
	 * @return string|WP_Error Path.
	 */
	public static function temp_file() {
		// wp_tempnam() is an admin function, absent on front-end and REST requests.
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$tmp = wp_tempnam( 'blt-documents-' );

		if ( ! $tmp ) {
			return new WP_Error( 'blt_documents_tmp_failed', __( 'Could not create a temporary file.', 'blt-documents' ) );
		}

		// The temp directory is often shared with other accounts on the server,
		// and this file may hold a permission-locked document: owner only. The
		// HTTP transport reopens the existing file, so the mode stays.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.PHP.NoSilencedErrors.Discouraged -- A local temp file, before WP_Filesystem is loaded; not every filesystem has modes.
		@chmod( $tmp, 0600 );

		register_shutdown_function(
			function () use ( $tmp ) {
				self::discard( $tmp );
			}
		);

		return $tmp;
	}

	/**
	 * Remove a temp file if it exists.
	 *
	 * @param string $path Temp file path.
	 * @return void
	 */
	public static function discard( $path ) {
		if ( $path && file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}
}
