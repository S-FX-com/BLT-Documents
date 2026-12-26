<?php
/**
 * AWS Signature Version 4 for R2's S3-compatible API.
 *
 * @package Blt_Documents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure, unit-tested signing helper: no settings, no WordPress, no clock.
 *
 * Only what the plugin needs is implemented: header authentication of a
 * single request without a query string.
 */
class BLT_Documents_S3_Signer {

	const ALGORITHM = 'AWS4-HMAC-SHA256';

	/**
	 * SHA-256 of an empty body.
	 */
	const EMPTY_PAYLOAD = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	/**
	 * Percent-encode a path the way S3 canonicalizes it, keeping the slashes.
	 *
	 * @param string $path Unencoded path.
	 * @return string
	 */
	public static function encode_path( $path ) {
		return implode( '/', array_map( 'rawurlencode', explode( '/', (string) $path ) ) );
	}

	/**
	 * The headers that authenticate one request.
	 *
	 * @param string               $method       HTTP method.
	 * @param string               $host         Host header value, with the port if not the default.
	 * @param string               $path         Encoded absolute path, as sent.
	 * @param array<string,string> $headers      Other headers to send and sign.
	 * @param string               $payload_hash Lowercase hex SHA-256 of the body.
	 * @param string               $access_key   Access Key ID.
	 * @param string               $secret_key   Secret Access Key.
	 * @param int                  $time         Unix timestamp.
	 * @param string               $region       R2 calls its only region "auto".
	 * @return array<string,string> $headers plus x-amz-content-sha256, x-amz-date and
	 *                              Authorization. Host is signed but left to the
	 *                              transport to send.
	 */
	public static function headers( $method, $host, $path, array $headers, $payload_hash, $access_key, $secret_key, $time, $region = 'auto' ) {
		$date = gmdate( 'Ymd', (int) $time );

		$headers['x-amz-content-sha256'] = $payload_hash;
		$headers['x-amz-date']           = gmdate( 'Ymd\THis\Z', (int) $time );

		$signed = array( 'host' => $host );

		foreach ( $headers as $name => $value ) {
			$signed[ strtolower( $name ) ] = trim( (string) preg_replace( '/ +/', ' ', (string) $value ) );
		}

		ksort( $signed, SORT_STRING );

		$canonical_headers = '';

		foreach ( $signed as $name => $value ) {
			$canonical_headers .= $name . ':' . $value . "\n";
		}

		$names   = implode( ';', array_keys( $signed ) );
		$request = implode( "\n", array( strtoupper( $method ), $path, '', $canonical_headers, $names, $payload_hash ) );
		$scope   = $date . '/' . $region . '/s3/aws4_request';
		$to_sign = implode( "\n", array( self::ALGORITHM, $headers['x-amz-date'], $scope, hash( 'sha256', $request ) ) );

		$key = 'AWS4' . $secret_key;

		foreach ( array( $date, $region, 's3', 'aws4_request' ) as $part ) {
			$key = hash_hmac( 'sha256', $part, $key, true );
		}

		$headers['Authorization'] = self::ALGORITHM
			. ' Credential=' . $access_key . '/' . $scope
			. ', SignedHeaders=' . $names
			. ', Signature=' . hash_hmac( 'sha256', $to_sign, $key );

		return $headers;
	}
}
