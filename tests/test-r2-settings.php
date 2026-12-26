<?php
/**
 * Tests for the storage choice and the R2 settings.
 *
 * @package Blt_Documents
 */

/**
 * @covers BLT_Documents_Settings
 * @covers BLT_Documents_R2_Client
 */
class Test_BLT_Documents_R2_Settings extends BLT_Documents_Test_Case {

	const ACCOUNT = '0123456789abcdef0123456789abcdef';

	private function r2( array $change = array() ) {
		return $change + array(
			'storage'              => 'r2',
			'r2_account_id'        => self::ACCOUNT,
			'r2_bucket'            => 'club-documents',
			'r2_access_key_id'     => str_repeat( 'a1', 16 ),
			'r2_secret_access_key' => str_repeat( 'f', 64 ),
			'site_id'              => 'site1',
		);
	}

	public function test_a_new_site_uses_its_own_bucket() {
		$this->assertSame( 'r2', BLT_Documents_Settings::storage_mode() );
	}

	/**
	 * A site set up before the choice existed has a Worker URL and no choice.
	 */
	public function test_an_existing_worker_site_stays_on_its_worker() {
		update_option( BLT_Documents_Settings::OPTION, array( 'worker_url' => 'https://docs.example.com' ) );
		$this->assertSame( 'worker', BLT_Documents_Settings::storage_mode() );

		// Reactivating the plugin must not move it.
		BLT_Documents_Settings::seed_defaults();
		$this->assertSame( 'worker', BLT_Documents_Settings::storage_mode() );
	}

	public function test_configured_needs_every_r2_value() {
		foreach ( array( 'r2_account_id', 'r2_bucket', 'r2_access_key_id', 'r2_secret_access_key' ) as $missing ) {
			$GLOBALS['blt_test_options'] = array();
			$input                       = $this->r2();
			unset( $input[ $missing ] );
			BLT_Documents_Settings::save( $input );
			$this->assertFalse( BLT_Documents_Settings::is_configured(), $missing );
		}

		BLT_Documents_Settings::save( $this->r2() );
		$this->assertTrue( BLT_Documents_Settings::is_configured() );
	}

	public function test_r2_secret_is_encrypted_and_kept_when_blank() {
		BLT_Documents_Settings::save( $this->r2() );
		$stored = $GLOBALS['blt_test_options']['blt_documents_settings']['r2_secret_access_key'];
		$this->assertStringNotContainsString( str_repeat( 'f', 64 ), $stored );

		BLT_Documents_Settings::save( $this->r2( array( 'r2_secret_access_key' => '' ) ) );
		$this->assertSame( str_repeat( 'f', 64 ), BLT_Documents_Settings::get( 'r2_secret_access_key' ) );
	}

	public function test_the_endpoint_address_can_be_pasted_as_the_account_id() {
		BLT_Documents_Settings::save( $this->r2( array( 'r2_account_id' => ' https://' . strtoupper( self::ACCOUNT ) . '.eu.r2.cloudflarestorage.com/club-documents ' ) ) );

		$this->assertSame( self::ACCOUNT, BLT_Documents_Settings::get( 'r2_account_id' ) );
		$this->assertSame( 'eu', BLT_Documents_Settings::get( 'r2_jurisdiction' ) );
		$this->assertSame( 'https://' . self::ACCOUNT . '.eu.r2.cloudflarestorage.com', BLT_Documents_R2_Client::endpoint() );
	}

	/**
	 * The account ID and jurisdiction become part of the host the keys sign for.
	 */
	public function test_values_that_could_change_the_host_are_refused() {
		BLT_Documents_Settings::save( $this->r2() );

		foreach ( array( 'evil.example', self::ACCOUNT . '.evil.example', 'https://evil.example/' . self::ACCOUNT, self::ACCOUNT . '@evil.example' ) as $value ) {
			BLT_Documents_Settings::save(
				array(
					'r2_account_id'   => $value,
					'r2_jurisdiction' => 'evil.example/',
				)
			);
			$this->assertSame( 'https://' . self::ACCOUNT . '.r2.cloudflarestorage.com', BLT_Documents_R2_Client::endpoint(), $value );
		}
	}

	public function test_an_impossible_bucket_name_keeps_the_stored_one() {
		BLT_Documents_Settings::save( $this->r2() );

		foreach ( array( 'Has Capitals', 'a/b', '../x', 'ab', '-lead' ) as $value ) {
			BLT_Documents_Settings::save( array( 'r2_bucket' => $value ) );
			$this->assertSame( 'club-documents', BLT_Documents_Settings::get( 'r2_bucket' ), $value );
		}
	}

	public function test_refusals_are_explained() {
		$this->assertSame( 'blt_documents_no_bucket', BLT_Documents_R2_Client::error( 404, 'NoSuchBucket' )->get_error_code() );
		$this->assertSame( 'blt_documents_not_found', BLT_Documents_R2_Client::error( 404, 'NoSuchKey' )->get_error_code() );
		$this->assertSame( 'blt_documents_bad_secret', BLT_Documents_R2_Client::error( 403, 'SignatureDoesNotMatch' )->get_error_code() );
		$this->assertSame( 'blt_documents_bad_key', BLT_Documents_R2_Client::error( 401, 'Unauthorized' )->get_error_code() );
		$this->assertSame( 'blt_documents_denied', BLT_Documents_R2_Client::error( 403, 'AccessDenied' )->get_error_code() );
		$this->assertStringContainsString( '500', BLT_Documents_R2_Client::error( 500, '' )->get_error_message() );
	}

	public function test_a_working_connection_is_not_left_for_an_unfinished_one() {
		BLT_Documents_Settings::save(
			array(
				'worker_url'    => 'https://docs.example.com',
				'worker_secret' => 'shared-secret',
				'site_id'       => 'site1',
			)
		);

		// The R2 choice with a value missing or refused.
		BLT_Documents_Settings::save( $this->r2( array( 'r2_bucket' => 'Has Capitals' ) ) );

		$this->assertSame( 'worker', BLT_Documents_Settings::storage_mode() );
		$this->assertTrue( BLT_Documents_Settings::is_configured() );
		// What was typed correctly is kept for next time.
		$this->assertSame( self::ACCOUNT, BLT_Documents_Settings::get( 'r2_account_id' ) );

		BLT_Documents_Settings::save( $this->r2() );
		$this->assertSame( 'r2', BLT_Documents_Settings::storage_mode() );

		// And the same the other way round.
		BLT_Documents_Settings::save(
			array(
				'storage'    => 'worker',
				'worker_url' => '',
			)
		);
		$this->assertSame( 'r2', BLT_Documents_Settings::storage_mode() );
	}

	public function test_a_site_with_nothing_working_can_choose_freely() {
		BLT_Documents_Settings::save( array( 'storage' => 'worker' ) );
		$this->assertSame( 'worker', BLT_Documents_Settings::storage_mode() );
	}

	public function test_missing_values_are_named() {
		BLT_Documents_Settings::save( array( 'r2_bucket' => 'club-documents' ) );
		$all = BLT_Documents_Settings::all();

		$this->assertSame( array( 'r2_account_id', 'r2_access_key_id', 'r2_secret_access_key' ), BLT_Documents_Settings::missing( $all, 'r2' ) );
		$this->assertSame( array( 'worker_url', 'worker_secret' ), BLT_Documents_Settings::missing( $all, 'worker' ) );
	}

	public function test_a_worker_url_without_a_scheme_is_https() {
		BLT_Documents_Settings::save( array( 'worker_url' => 'docs.example.com' ) );
		$this->assertSame( 'https://docs.example.com', BLT_Documents_Settings::get( 'worker_url' ) );
	}
}
