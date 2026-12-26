<?php
/**
 * Client for a site's own Cloudflare R2 bucket, over R2's S3-compatible API.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the bucket named in Settings with the site's own R2 API
 * token. WordPress is the only caller: the browser never sees the keys, a
 * storage address or an object key.
 */
class BLT_Documents_R2_Client {

	/**
	 * The S3 endpoint of the configured account.
	 *
	 * @return string No trailing slash.
	 */
	public static function endpoint() {
		$account      = (string) BLT_Documents_Settings::get( 'r2_account_id' );
		$jurisdiction = (string) BLT_Documents_Settings::get( 'r2_jurisdiction' );
		$url          = 'https://' . $account . ( '' !== $jurisdiction ? '.' . $jurisdiction : '' ) . '.r2.cloudflarestorage.com';

		/**
		 * Filters the S3 endpoint, for local development against an emulator.
		 *
		 * The access keys sign requests sent to this address.
		 *
		 * @param string $url          Endpoint without a trailing slash.
		 * @param string $account      Cloudflare account ID.
		 * @param string $jurisdiction '' or the bucket's jurisdiction.
		 */
		return untrailingslashit( (string) apply_filters( 'blt_documents_r2_endpoint', $url, $account, $jurisdiction ) );
	}

	/**
	 * Whether every value needed to sign a request is there.
	 *
	 * @return bool
	 */
	private static function has_credentials() {
		foreach ( array( 'r2_account_id', 'r2_bucket', 'r2_access_key_id', 'r2_secret_access_key' ) as $key ) {
			if ( '' === (string) BLT_Documents_Settings::get( $key ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Send one signed request for one object.
	 *
	 * Redirects are never followed: the signature is for this address only.
	 *
	 * @param string               $method       HTTP method.
	 * @param string               $key          Object key.
	 * @param array<string,mixed>  $args         WP HTTP arguments (timeout, body, ...).
	 * @param array<string,string> $headers      Headers to send and sign.
	 * @param string               $payload_hash SHA-256 of the body.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function request( $method, $key, array $args, array $headers = array(), $payload_hash = BLT_Documents_S3_Signer::EMPTY_PAYLOAD ) {
		$url   = self::endpoint();
		$parts = wp_parse_url( $url );
		$host  = isset( $parts['host'] ) ? $parts['host'] : '';

		if ( isset( $parts['port'] ) ) {
			$host .= ':' . $parts['port'];
		}

		$prefix = isset( $parts['path'] ) ? untrailingslashit( $parts['path'] ) : '';
		$object = '/' . BLT_Documents_S3_Signer::encode_path( BLT_Documents_Settings::get( 'r2_bucket' ) . '/' . $key );

		$signed = BLT_Documents_S3_Signer::headers(
			$method,
			$host,
			$prefix . $object,
			$headers,
			$payload_hash,
			(string) BLT_Documents_Settings::get( 'r2_access_key_id' ),
			(string) BLT_Documents_Settings::get( 'r2_secret_access_key' ),
			time()
		);

		$args = array_merge(
			array(
				'method'      => $method,
				'headers'     => $signed,
				'body'        => '',
				'redirection' => 0,
			),
			$args
		);

		return wp_remote_request( $url . $object, $args );
	}

	/**
	 * Verify that this site can write to and read from its bucket.
	 *
	 * A token scoped to one bucket may not list or describe buckets, so the
	 * test does what the plugin does: it stores a small object and reads it
	 * back.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function health() {
		if ( ! self::has_credentials() ) {
			return array(
				'ok'      => false,
				'message' => __( 'Enter the account ID, bucket name and both keys, and save, first.', 'blt-documents' ),
			);
		}

		$key    = sanitize_key( (string) BLT_Documents_Settings::get( 'site_id' ) ) . '/.health';
		$prefix = 'BLT Documents connection test ';
		$body   = $prefix . wp_generate_uuid4();

		$response = self::request(
			'PUT',
			$key,
			array(
				'timeout' => 15,
				'body'    => $body,
			),
			array( 'content-type' => 'text/plain' ),
			hash( 'sha256', $body )
		);

		// Under a bucket lock the earlier test object cannot be rewritten.
		// Reading it back is then all there is to do.
		$locked = self::is_locked( $response );
		$error  = $locked ? null : self::failure( $response );

		if ( ! $error ) {
			$response = self::request( 'GET', $key, array( 'timeout' => 15 ) );
			$error    = self::failure( $response );
		}

		if ( ! $error ) {
			$read = (string) wp_remote_retrieve_body( $response );

			if ( $locked ? 0 !== strpos( $read, $prefix ) : $read !== $body ) {
				$error = new WP_Error( 'blt_documents_not_r2', __( 'Storage answered, but did not return what was written.', 'blt-documents' ) );
			}
		}

		if ( $error && 'http_request_failed' === $error->get_error_code() ) {
			/* translators: %s: the connection error. */
			$error = new WP_Error( 'blt_documents_unreachable', sprintf( __( 'Could not reach R2. Check the Account ID, and that your server may connect to Cloudflare. (%s)', 'blt-documents' ), $error->get_error_message() ) );
		}

		return array(
			'ok'      => ! $error,
			'message' => $error ? $error->get_error_message() : __( 'Connection OK. This site can write to and read from the bucket.', 'blt-documents' ),
		);
	}

	/**
	 * Whether R2 refused a write because a bucket lock protects the object.
	 *
	 * @param array<string,mixed>|WP_Error $response WP HTTP response.
	 * @return bool
	 */
	private static function is_locked( $response ) {
		return ! is_wp_error( $response )
			&& 409 === (int) wp_remote_retrieve_response_code( $response )
			&& false !== strpos( (string) wp_remote_retrieve_body( $response ), 'ObjectLockedByBucketPolicy' );
	}

	/**
	 * Whether an object exists under a key.
	 *
	 * @param string $key Object key.
	 * @return bool
	 */
	public static function has_object( $key ) {
		if ( ! self::has_credentials() ) {
			return false;
		}

		$response = self::request( 'HEAD', $key, array( 'timeout' => 15 ) );

		return ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * Upload a local file under the given key, without replacing anything.
	 *
	 * @param string $key       Object key.
	 * @param string $file_path Absolute path to the local file.
	 * @param string $mime      Content type.
	 * @param string $sha256    Lowercase hex SHA-256 of the file.
	 * @return true|WP_Error
	 */
	public static function put_object( $key, $file_path, $mime, $sha256 ) {
		if ( ! self::has_credentials() ) {
			return new WP_Error( 'blt_documents_not_configured', __( 'The R2 connection is not configured.', 'blt-documents' ) );
		}

		if ( ! is_readable( $file_path ) ) {
			return new WP_Error( 'blt_documents_unreadable', __( 'Upload file is not readable.', 'blt-documents' ) );
		}

		$size = (int) filesize( $file_path );

		if ( $size < 1 ) {
			return new WP_Error( 'blt_documents_empty_file', __( 'The file is empty.', 'blt-documents' ) );
		}

		$headers = array(
			'content-type'          => $mime,
			// Every version is written once: R2 refuses a key that is taken.
			'if-none-match'         => '*',
			// Both hashes let R2 refuse a damaged transfer instead of storing it.
			'x-amz-checksum-sha256' => base64_encode( (string) hex2bin( $sha256 ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The header's format.
			// Tells an identical retry from a different file under the key.
			'x-amz-meta-sha256'     => $sha256,
		);

		$response = BLT_Documents_Storage::send_file(
			$file_path,
			$size,
			'PUT',
			function ( array $args ) use ( $key, $headers, $sha256 ) {
				return self::request( 'PUT', $key, $args, $headers, $sha256 );
			}
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 412 === $code || self::is_locked( $response ) ) {
			return self::is_stored( $key, $sha256, $size )
				? true
				: new WP_Error( 'blt_documents_key_taken', __( 'A different file is already stored under this name in the bucket. Nothing was replaced.', 'blt-documents' ) );
		}

		$error = self::failure( $response );

		if ( $error ) {
			return $error;
		}

		// R2 names what it stored. A success status alone proves nothing.
		if ( '' === (string) wp_remote_retrieve_header( $response, 'etag' ) ) {
			return new WP_Error( 'blt_documents_not_r2', __( 'Storage answered, but not like R2. The file was not recorded.', 'blt-documents' ) );
		}

		return true;
	}

	/**
	 * Whether the object under a key holds this file.
	 *
	 * @param string $key    Object key.
	 * @param string $sha256 Lowercase hex SHA-256.
	 * @param int    $size   File size.
	 * @return bool
	 */
	private static function is_stored( $key, $sha256, $size ) {
		$response = self::request( 'HEAD', $key, array( 'timeout' => 15 ) );

		return ! is_wp_error( $response )
			&& 200 === (int) wp_remote_retrieve_response_code( $response )
			&& wp_remote_retrieve_header( $response, 'x-amz-meta-sha256' ) === $sha256
			&& (string) wp_remote_retrieve_header( $response, 'content-length' ) === (string) $size;
	}

	/**
	 * Fetch an object, streamed to a temporary local file.
	 *
	 * @param string $key  Object key.
	 * @param int    $size Expected size in bytes (0 = unknown), for the timeout.
	 * @return array{file:string,mime:string}|WP_Error
	 */
	public static function get_object_to_file( $key, $size = 0 ) {
		if ( ! self::has_credentials() ) {
			return new WP_Error( 'blt_documents_not_configured', __( 'The R2 connection is not configured.', 'blt-documents' ) );
		}

		$tmp = BLT_Documents_Storage::temp_file();

		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		$timeout = BLT_Documents_Storage::transfer_timeout( $size );
		BLT_Documents_Storage::extend_time_limit( $timeout );

		$response = self::request(
			'GET',
			$key,
			array(
				'timeout'  => $timeout,
				'stream'   => true,
				'filename' => $tmp,
			),
			// Not every transport decompresses a response it streams to disk.
			array( 'accept-encoding' => 'identity' )
		);

		$body = '';

		// On error the (small) XML body was streamed to the temp file.
		if ( ! is_wp_error( $response ) && 200 !== (int) wp_remote_retrieve_response_code( $response ) && is_readable( $tmp ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temp file.
			$body = (string) file_get_contents( $tmp, false, null, 0, 4096 );
		}

		$error = self::failure( $response, $body );

		if ( $error ) {
			BLT_Documents_Storage::discard( $tmp );
			return $error;
		}

		return array(
			'file' => $tmp,
			'mime' => (string) wp_remote_retrieve_header( $response, 'content-type' ),
		);
	}

	/**
	 * What went wrong with a request, if anything did.
	 *
	 * @param array<string,mixed>|WP_Error $response WP HTTP response.
	 * @param string                       $body     Error body, when it was streamed to disk.
	 * @return WP_Error|null Null for a 200.
	 */
	private static function failure( $response, $body = '' ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 200 === $code ) {
			return null;
		}

		if ( '' === $body ) {
			$body = (string) wp_remote_retrieve_body( $response );
		}

		$reason = preg_match( '/<Code>([A-Za-z0-9]{1,64})<\/Code>/', $body, $match ) ? $match[1] : '';

		return self::error( $code, $reason );
	}

	/**
	 * R2's refusal in words a site owner can act on.
	 *
	 * @param int    $code   HTTP status.
	 * @param string $reason S3 error code from the body, '' when there is none.
	 * @return WP_Error
	 */
	public static function error( $code, $reason ) {
		if ( 'NoSuchBucket' === $reason ) {
			return new WP_Error( 'blt_documents_no_bucket', __( 'R2 has no bucket with that name in this account. Check the bucket name, and the jurisdiction if the bucket has one.', 'blt-documents' ) );
		}

		if ( 404 === $code ) {
			return new WP_Error( 'blt_documents_not_found', __( 'The requested document could not be found in storage.', 'blt-documents' ) );
		}

		if ( 'SignatureDoesNotMatch' === $reason ) {
			return new WP_Error( 'blt_documents_bad_secret', __( 'R2 refused the Secret Access Key. Paste it again exactly as Cloudflare showed it (it is not the API token value).', 'blt-documents' ) );
		}

		if ( 'RequestTimeTooSkewed' === $reason ) {
			return new WP_Error( 'blt_documents_clock', __( 'R2 refused the request because this server’s clock is wrong. Ask your host to correct it.', 'blt-documents' ) );
		}

		if ( 401 === $code || 'InvalidAccessKeyId' === $reason || 'InvalidArgument' === $reason ) {
			return new WP_Error( 'blt_documents_bad_key', __( 'R2 did not accept the Access Key ID. Check that it was pasted completely and that the token has not been deleted.', 'blt-documents' ) );
		}

		if ( 403 === $code ) {
			return new WP_Error( 'blt_documents_denied', __( 'R2 refused access. Check the bucket name and jurisdiction, and that the API token has “Object Read & Write” permission for this bucket, in this account.', 'blt-documents' ) );
		}

		return new WP_Error(
			'blt_documents_r2_failed',
			sprintf(
				/* translators: 1: HTTP status code, 2: error name from storage, or "no details". */
				__( 'R2 returned HTTP %1$d (%2$s).', 'blt-documents' ),
				$code,
				'' !== $reason ? $reason : __( 'no details', 'blt-documents' )
			)
		);
	}
}
