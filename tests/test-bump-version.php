<?php
/**
 * Tests for the CI version bump script (.github/scripts/bump-version.php).
 *
 * The script is safe to include: its CLI block only runs when invoked directly.
 * apply_bump() is exercised against temp copies of a fake plugin file and
 * readme, never the real repository files.
 *
 * @package Blt_Documents
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/.github/scripts/bump-version.php';

/**
 * @covers ::blt_documents_next_version
 * @covers ::blt_documents_apply_bump
 */
class Test_BLT_Documents_Bump_Version extends TestCase {

	/**
	 * Temp directory holding the fake plugin file and readme.
	 *
	 * @var string
	 */
	private $tmp_dir;

	/**
	 * Create a fresh temp directory per test.
	 */
	protected function setUp(): void {
		$this->tmp_dir = sys_get_temp_dir() . '/blt-bump-test-' . uniqid( '', true );
		mkdir( $this->tmp_dir, 0777, true );
	}

	/**
	 * Remove the temp directory.
	 */
	protected function tearDown(): void {
		foreach ( glob( $this->tmp_dir . '/*' ) as $file ) {
			unlink( $file );
		}
		rmdir( $this->tmp_dir );
	}

	/**
	 * Write a plugin file and readme with the given version markers.
	 *
	 * @param string      $version     Version used in the header and constant.
	 * @param string|null $const_value Override for the constant value (null = same as $version).
	 * @param bool        $with_header Whether to include the Version: header.
	 * @param bool        $with_const  Whether to include the BLT_DOCUMENTS_VERSION define.
	 * @return array{0:string,1:string} Paths to the plugin file and readme.
	 */
	private function write_fixture( $version, $const_value = null, $with_header = true, $with_const = true ) {
		$const_value = null === $const_value ? $version : $const_value;

		$plugin  = "<?php\n/**\n * Plugin Name:     BLT Documents\n";
		$plugin .= $with_header ? " * Version:           {$version}\n" : '';
		$plugin .= " */\n\n";
		$plugin .= $with_const ? "define( 'BLT_DOCUMENTS_VERSION', '{$const_value}' );\n" : '';

		$readme = "=== BLT Documents ===\nStable tag: {$version}\nLicense: GPLv2 or later\n";

		$plugin_file = $this->tmp_dir . '/blt-documents.php';
		$readme_file = $this->tmp_dir . '/readme.txt';
		file_put_contents( $plugin_file, $plugin );
		file_put_contents( $readme_file, $readme );

		return array( $plugin_file, $readme_file );
	}

	/**
	 * Patch bumps the third number and leaves the others alone.
	 */
	public function test_next_version_patch() {
		$this->assertSame( '1.2.4', blt_documents_next_version( '1.2.3', 'patch' ) );
		$this->assertSame( '0.0.1', blt_documents_next_version( '0.0.0', 'patch' ) );
	}

	/**
	 * Minor bumps the middle number and resets patch.
	 */
	public function test_next_version_minor() {
		$this->assertSame( '1.3.0', blt_documents_next_version( '1.2.3', 'minor' ) );
		$this->assertSame( '0.10.0', blt_documents_next_version( '0.9.9', 'minor' ) );
	}

	/**
	 * Major bumps the first number and resets minor and patch.
	 */
	public function test_next_version_major() {
		$this->assertSame( '2.0.0', blt_documents_next_version( '1.2.3', 'major' ) );
		$this->assertSame( '10.0.0', blt_documents_next_version( '9.9.9', 'major' ) );
	}

	/**
	 * Malformed current versions are rejected.
	 */
	public function test_next_version_rejects_malformed_current() {
		foreach ( array( '', '1.2', '1.2.3.4', 'v1.2.3', '1.2.3-beta', 'abc' ) as $bad ) {
			try {
				blt_documents_next_version( $bad, 'patch' );
				$this->fail( "Expected InvalidArgumentException for '{$bad}'" );
			} catch ( InvalidArgumentException $e ) {
				$this->assertStringContainsString( 'Not a X.Y.Z version', $e->getMessage() );
			}
		}
	}

	/**
	 * Unknown bump levels are rejected.
	 */
	public function test_next_version_rejects_unknown_level() {
		foreach ( array( '', 'hotfix', 'PATCH', 'minor ' ) as $bad ) {
			try {
				blt_documents_next_version( '1.2.3', $bad );
				$this->fail( "Expected InvalidArgumentException for level '{$bad}'" );
			} catch ( InvalidArgumentException $e ) {
				$this->assertStringContainsString( 'Unknown bump level', $e->getMessage() );
			}
		}
	}

	/**
	 * apply_bump rewrites the header, the constant and Stable tag consistently.
	 */
	public function test_apply_bump_rewrites_all_three_places() {
		list( $plugin_file, $readme ) = $this->write_fixture( '1.2.3' );

		$out = blt_documents_apply_bump( $plugin_file, $readme, 'minor' );

		$this->assertSame( '1.3.0', $out['version'] );
		$this->assertSame( $plugin_file, $out['plugin_file'] );
		$this->assertSame( $readme, $out['readme'] );

		$plugin = file_get_contents( $plugin_file );
		$this->assertStringContainsString( ' * Version:           1.3.0', $plugin );
		$this->assertStringContainsString( "define( 'BLT_DOCUMENTS_VERSION', '1.3.0' );", $plugin );
		$this->assertStringNotContainsString( '1.2.3', $plugin );

		$this->assertSame( "=== BLT Documents ===\nStable tag: 1.3.0\nLicense: GPLv2 or later\n", file_get_contents( $readme ) );
	}

	/**
	 * Each level works end-to-end on a file copy.
	 */
	public function test_apply_bump_each_level() {
		$expected = array(
			'patch' => '1.2.4',
			'minor' => '1.3.0',
			'major' => '2.0.0',
		);
		foreach ( $expected as $level => $version ) {
			list( $plugin_file, $readme ) = $this->write_fixture( '1.2.3' );
			$out                          = blt_documents_apply_bump( $plugin_file, $readme, $level );
			$this->assertSame( $version, $out['version'], "level {$level}" );
			$this->assertStringContainsString( "'{$version}' );", file_get_contents( $plugin_file ) );
			$this->assertStringContainsString( "Stable tag: {$version}", file_get_contents( $readme ) );
		}
	}

	/**
	 * A plugin file with no Version: header is refused and left untouched.
	 */
	public function test_apply_bump_refuses_missing_header() {
		list( $plugin_file, $readme ) = $this->write_fixture( '1.2.3', null, false, true );
		$before                       = file_get_contents( $plugin_file );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Could not find the Version: header.' );
		try {
			blt_documents_apply_bump( $plugin_file, $readme, 'patch' );
		} finally {
			$this->assertSame( $before, file_get_contents( $plugin_file ) );
		}
	}

	/**
	 * A missing BLT_DOCUMENTS_VERSION constant aborts before anything is written.
	 */
	public function test_apply_bump_refuses_missing_constant_without_writing() {
		list( $plugin_file, $readme ) = $this->write_fixture( '1.2.3', null, true, false );
		$plugin_before                = file_get_contents( $plugin_file );
		$readme_before                = file_get_contents( $readme );

		try {
			blt_documents_apply_bump( $plugin_file, $readme, 'patch' );
			$this->fail( 'Expected RuntimeException for missing constant' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'did not match exactly once', $e->getMessage() );
		}

		$this->assertSame( $plugin_before, file_get_contents( $plugin_file ) );
		$this->assertSame( $readme_before, file_get_contents( $readme ) );
	}
}
