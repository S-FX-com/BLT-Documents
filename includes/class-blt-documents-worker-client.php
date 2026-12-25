<?php
/**
 * Client for the self-hosted Cloudflare Worker (R2 enforcement plane).
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Performs signed, server-to-server requests to the Worker. The browser never
 * talks to the Worker directly — WordPress is the only caller, and it holds
 * the shared secret. Every request is HMAC-signed and short-TTL.
 */
class BLT_Documents_Worker_Client {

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
	 * Normalized Worker base URL (no trailing slash).
	 *
	 * @return string
	 */
	private static function base_url() {
		return untrailingslashit( (string) BLT_Documents_Settings::get( 'worker_url' ) );
	}

	/**
	 * Verify connectivity + credentials against the Worker.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function health() {
		$secret = (string) BLT_Documents_Settings::get( 'worker_secret' );
		$base   = self::base_url();

		if ( '' === $base || '' === $secret ) {
			return array(
				'ok'      => false,
				'message' => __( 'Worker URL and secret must be set first.', 'blt-documents' ),
			);
		}

		$control = array(
			'op'   => 'health',
			'site' => (string) BLT_Documents_Settings::get( 'site_id' ),
		);

		$response = self::request( '/v1/health', $control, array( 'timeout' => 15 ) );

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => false,
				'message' => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = self::json_body( $response );

		if ( 200 === $code ) {
			// Any web server can answer 200; only the Worker answers like this.
			$is_worker = isset( $body['ok'], $body['worker'] ) && true === $body['ok'] && 'blt-documents' === $body['worker'];

			return array(
				'ok'      => $is_worker,
				'message' => $is_worker ? __( 'Connection OK.', 'blt-documents' ) : self::not_worker_message(),
				// Which secret the Worker matched: 'site' or 'master'.
				'auth'    => $is_worker && isset( $body['auth'] ) && is_string( $body['auth'] ) ? $body['auth'] : '',
			);
		}

		return array(
			'ok'      => false,
			'message' => self::error_text(
				$body,
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Worker returned HTTP %d.', 'blt-documents' ),
					$code
				)
			),
		);
	}

	/**
	 * The JSON object in a Worker response.
	 *
	 * @param array<string,mixed> $response WP HTTP response.
	 * @return array<string,mixed> Empty when the body is not a JSON object.
	 */
	private static function json_body( $response ) {
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return is_array( $body ) ? $body : array();
	}

	/**
	 * The Worker's own words for a failure, if it gave any.
	 *
	 * @param array<string,mixed> $body     Decoded response body.
	 * @param string              $fallback Used when there is no usable error text.
	 * @return string
	 */
	private static function error_text( array $body, $fallback ) {
		$text = isset( $body['error'] ) && is_string( $body['error'] ) ? sanitize_text_field( $body['error'] ) : '';

		return '' !== $text ? mb_substr( $text, 0, 300, 'UTF-8' ) : $fallback;
	}

	/**
	 * What to say when something other than the Worker answered with success.
	 *
	 * @return string
	 */
	private static function not_worker_message() {
		return __( 'The Worker URL answered, but not like a BLT Documents Worker. Check the Worker URL in Settings.', 'blt-documents' );
	}

	/**
	 * Send a signed request to the Worker.
	 *
	 * Redirects are never followed: the credentials are for this Worker only,
	 * and a redirected POST would lose its body anyway.
	 *
	 * @param string               $path    Endpoint path.
	 * @param array<string,mixed>  $control Signed operation descriptor.
	 * @param array<string,mixed>  $args    WP HTTP arguments (timeout, body, ...).
	 * @param array<string,string> $extra   Additional headers.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function request( $path, array $control, array $args, array $extra = array() ) {
		$secret = (string) BLT_Documents_Settings::get( 'worker_secret' );

		$args = array_merge(
			array(
				'headers'     => BLT_Documents_Signer::headers( $control, $secret, $extra ),
				'body'        => '',
				'redirection' => 0,
			),
			$args
		);

		return wp_remote_post( self::base_url() . $path, $args );
	}

	/**
	 * Let a long transfer outlive the default PHP execution limit.
	 *
	 * @param int $timeout HTTP timeout in seconds.
	 * @return void
	 */
	private static function extend_time_limit( $timeout ) {
		$limit = (int) ini_get( 'max_execution_time' );

		// 0 is "unlimited" (the WP-CLI default) and must stay that way.
		if ( $limit > 0 && $limit < $timeout + 30 && function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hosts may forbid it.
			@set_time_limit( $timeout + 30 );
		}
	}

	/**
	 * Upload a local file to R2 under the given key.
	 *
	 * The file is streamed from disk, so memory use does not depend on its size.
	 *
	 * @param string $key       R2 object key.
	 * @param string $file_path Absolute path to the local file.
	 * @param string $mime      Content type.
	 * @param string $sha256    Lowercase hex SHA-256 of the file (integrity).
	 * @return true|WP_Error
	 */
	public static function put_object( $key, $file_path, $mime, $sha256 ) {
		$secret = (string) BLT_Documents_Settings::get( 'worker_secret' );
		$base   = self::base_url();

		if ( '' === $base || '' === $secret ) {
			return new WP_Error( 'blt_documents_not_configured', __( 'The Worker connection is not configured.', 'blt-documents' ) );
		}

		if ( ! is_readable( $file_path ) ) {
			return new WP_Error( 'blt_documents_unreadable', __( 'Upload file is not readable.', 'blt-documents' ) );
		}

		$size = (int) filesize( $file_path );

		if ( $size < 1 ) {
			return new WP_Error( 'blt_documents_empty_file', __( 'The file is empty.', 'blt-documents' ) );
		}

		$control = array(
			'op'           => 'put',
			'key'          => $key,
			'sha256'       => $sha256,
			'content_type' => $mime,
			'site'         => (string) BLT_Documents_Settings::get( 'site_id' ),
		);

		self::extend_time_limit( self::transfer_timeout( $size, 60 ) );

		$response = self::put_streamed( $control, $file_path, $size );

		if ( null === $response ) {
			$response = self::put_buffered( $control, $file_path, $size );
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = self::json_body( $response );

		if ( 200 === $code || 201 === $code ) {
			// The Worker names the key it stored. A success status alone proves
			// nothing: a parked domain or a maintenance page answers 200 as well,
			// and the version would be recorded with its bytes stored nowhere.
			if ( isset( $body['ok'], $body['key'] ) && true === $body['ok'] && $key === $body['key'] ) {
				return true;
			}

			return new WP_Error( 'blt_documents_not_worker', self::not_worker_message() );
		}

		if ( 413 === $code ) {
			return new WP_Error( 'blt_documents_put_too_large', __( 'Cloudflare refused the upload because the file is larger than the account’s plan allows for a single request.', 'blt-documents' ) );
		}

		return new WP_Error(
			'blt_documents_put_failed',
			self::error_text(
				$body,
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Upload failed (HTTP %d).', 'blt-documents' ),
					$code
				)
			)
		);
	}

	/**
	 * Upload with the body read from disk by cURL.
	 *
	 * The WP HTTP API only takes a body as a string. Its cURL transport fires
	 * http_api_curl once the handle is set up and just before it executes, which
	 * is where the (empty) string body is swapped for a file handle. The size is
	 * always declared: R2 does not accept a stream of unknown length.
	 *
	 * @param array<string,mixed> $control Signed operation descriptor.
	 * @param string              $path    Local file.
	 * @param int                 $size    File size.
	 * @return array<string,mixed>|WP_Error|null Null when the request did not go
	 *                                           through cURL, so no file was sent.
	 */
	private static function put_streamed( array $control, $path, $size ) {
		if ( ! function_exists( 'curl_setopt_array' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- cURL needs a real file handle.
		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return new WP_Error( 'blt_documents_read_failed', __( 'Could not read the upload file.', 'blt-documents' ) );
		}

		$marker   = wp_generate_uuid4();
		$attached = false;
		$attach   = function ( $curl, $request ) use ( $handle, $size, $marker, &$attached ) {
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
					CURLOPT_CUSTOMREQUEST => 'POST',
					CURLOPT_INFILE        => $handle,
					CURLOPT_INFILESIZE    => $size,
				)
			);
		};

		add_action( 'http_api_curl', $attach, 99, 2 );

		try {
			$response = self::request(
				'/v1/put',
				$control,
				array(
					'timeout'              => self::transfer_timeout( $size, 60 ),
					'blt_documents_upload' => $marker,
				),
				array( 'Content-Type' => 'application/octet-stream' )
			);
		} finally {
			remove_action( 'http_api_curl', $attach, 99 );
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Opened above.
		}

		// If the hook never ran, the Worker was sent an empty body and refused it
		// (or something answered in its place). A transport error stands as is.
		return $attached || is_wp_error( $response ) ? $response : null;
	}

	/**
	 * Upload with the whole file in memory, for hosts without cURL.
	 *
	 * @param array<string,mixed> $control Signed operation descriptor.
	 * @param string              $path    Local file.
	 * @param int                 $size    File size.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function put_buffered( array $control, $path, $size ) {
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

		return self::request(
			'/v1/put',
			$control,
			array(
				'timeout' => self::transfer_timeout( $size, 60 ),
				'body'    => $bytes,
			),
			array( 'Content-Type' => 'application/octet-stream' )
		);
	}

	/**
	 * Fetch an object from R2, streamed to a temporary local file.
	 *
	 * Streaming to disk keeps memory bounded regardless of file size; the
	 * caller is responsible for readfile()-ing and unlink()-ing the temp file.
	 *
	 * The file is also removed at shutdown, in case the visitor disconnects or
	 * PHP times out before the caller gets to delete it.
	 *
	 * @param string $key  R2 object key.
	 * @param int    $size Expected size in bytes (0 = unknown), for the timeout.
	 * @return array{file:string,mime:string}|WP_Error
	 */
	public static function get_object_to_file( $key, $size = 0 ) {
		$secret = (string) BLT_Documents_Settings::get( 'worker_secret' );
		$base   = self::base_url();

		if ( '' === $base || '' === $secret ) {
			return new WP_Error( 'blt_documents_not_configured', __( 'The Worker connection is not configured.', 'blt-documents' ) );
		}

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
				self::cleanup( $tmp );
			}
		);

		$control = array(
			'op'   => 'get',
			'key'  => $key,
			'site' => (string) BLT_Documents_Settings::get( 'site_id' ),
		);

		$timeout = self::transfer_timeout( $size );
		self::extend_time_limit( $timeout );

		$response = self::request(
			'/v1/get',
			$control,
			array(
				'timeout'  => $timeout,
				'stream'   => true,
				'filename' => $tmp,
			),
			// Not every transport decompresses a response it streams to disk.
			array( 'Accept-Encoding' => 'identity' )
		);

		if ( is_wp_error( $response ) ) {
			self::cleanup( $tmp );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 200 !== $code ) {
			// On error the (small) JSON body was streamed to $tmp.
			$err = '';
			if ( is_readable( $tmp ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temp file.
				$decoded = json_decode( (string) file_get_contents( $tmp, false, null, 0, 4096 ), true );
				$err     = self::error_text( is_array( $decoded ) ? $decoded : array(), '' );
			}
			self::cleanup( $tmp );

			if ( 404 === $code ) {
				return new WP_Error( 'blt_documents_not_found', __( 'The requested document could not be found in storage.', 'blt-documents' ) );
			}

			return new WP_Error(
				'blt_documents_get_failed',
				'' !== $err ? $err : sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Download failed (HTTP %d).', 'blt-documents' ),
					$code
				)
			);
		}

		// The Worker marks every object it serves. Without the mark, the bytes in
		// the temp file are whatever else answered at that URL, not the document.
		if ( 'r2' !== wp_remote_retrieve_header( $response, 'x-blt-documents' ) ) {
			self::cleanup( $tmp );

			return new WP_Error( 'blt_documents_not_worker', self::not_worker_message() );
		}

		return array(
			'file' => $tmp,
			'mime' => (string) wp_remote_retrieve_header( $response, 'content-type' ),
		);
	}

	/**
	 * Remove a temp file if it exists.
	 *
	 * @param string $path Temp file path.
	 * @return void
	 */
	private static function cleanup( $path ) {
		if ( $path && file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}
}
