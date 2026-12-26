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

		$response = BLT_Documents_Storage::send_file(
			$file_path,
			$size,
			'POST',
			function ( array $args ) use ( $control ) {
				return self::request( '/v1/put', $control, $args, array( 'Content-Type' => 'application/octet-stream' ) );
			}
		);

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

		$tmp = BLT_Documents_Storage::temp_file();

		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		$control = array(
			'op'   => 'get',
			'key'  => $key,
			'site' => (string) BLT_Documents_Settings::get( 'site_id' ),
		);

		$timeout = BLT_Documents_Storage::transfer_timeout( $size );
		BLT_Documents_Storage::extend_time_limit( $timeout );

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
			BLT_Documents_Storage::discard( $tmp );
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
			BLT_Documents_Storage::discard( $tmp );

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
			BLT_Documents_Storage::discard( $tmp );

			return new WP_Error( 'blt_documents_not_worker', self::not_worker_message() );
		}

		return array(
			'file' => $tmp,
			'mime' => (string) wp_remote_retrieve_header( $response, 'content-type' ),
		);
	}
}
