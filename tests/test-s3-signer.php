<?php
/**
 * Tests for BLT_Documents_S3_Signer.
 *
 * @package Blt_Documents
 */

/**
 * @covers BLT_Documents_S3_Signer
 */
class Test_BLT_Documents_S3_Signer extends PHPUnit\Framework\TestCase {

	/**
	 * The worked example "GET Object" from AWS's Signature Version 4 docs for S3.
	 */
	public function test_aws_documented_example() {
		$headers = BLT_Documents_S3_Signer::headers(
			'GET',
			'examplebucket.s3.amazonaws.com',
			'/test.txt',
			array( 'range' => 'bytes=0-9' ),
			BLT_Documents_S3_Signer::EMPTY_PAYLOAD,
			'AKIAIOSFODNN7EXAMPLE',
			'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
			gmmktime( 0, 0, 0, 5, 24, 2013 ),
			'us-east-1'
		);

		$this->assertSame(
			'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, SignedHeaders=host;range;x-amz-content-sha256;x-amz-date, Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
			$headers['Authorization']
		);
	}

	/**
	 * The upload the plugin sends, signed the same way by botocore.
	 */
	public function test_matches_botocore_for_an_r2_upload() {
		$hash    = hash( 'sha256', 'hello' );
		$headers = BLT_Documents_S3_Signer::headers(
			'PUT',
			'0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com',
			'/my-bucket/site1/bylaws/12-rules/v1-abc.pdf',
			array(
				'content-type'      => 'application/pdf',
				'if-none-match'     => '*',
				'x-amz-meta-sha256' => $hash,
			),
			$hash,
			'AKIDEXAMPLE1234567',
			'secretEXAMPLE/with+chars',
			1767323045
		);

		$this->assertSame(
			'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE1234567/20260102/auto/s3/aws4_request, SignedHeaders=content-type;host;if-none-match;x-amz-content-sha256;x-amz-date;x-amz-meta-sha256, Signature=e105887eceb2bc9bfc94b28a006ed17f540fdb0007462d708f3503e877ef9efb',
			$headers['Authorization']
		);
		$this->assertSame( '20260102T030405Z', $headers['x-amz-date'] );
		$this->assertArrayNotHasKey( 'host', $headers );
	}

	public function test_encode_path_keeps_slashes() {
		$this->assertSame( 'b/a%20b/c%2Bd~e.pdf', BLT_Documents_S3_Signer::encode_path( 'b/a b/c+d~e.pdf' ) );
	}
}
