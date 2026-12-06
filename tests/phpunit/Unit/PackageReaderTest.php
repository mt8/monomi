<?php
/**
 * Tests for Package_Reader (reading a zip without extracting it).
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Evidence\Package_Reader;

class PackageReaderTest extends TestCase {

	private $file;

	protected function setUp(): void {
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'ZipArchive is not available.' );
		}
		$this->file = tempnam( sys_get_temp_dir(), 'monomi-test' );
	}

	protected function tearDown(): void {
		remove_all_filters( 'monomi_package_limits' );
		if ( $this->file && file_exists( $this->file ) ) {
			unlink( $this->file );
		}
	}

	private function make( array $entries, $comment = null ) {
		$zip = new ZipArchive();
		$zip->open( $this->file, ZipArchive::OVERWRITE );
		if ( null !== $comment ) {
			$zip->setArchiveComment( $comment );
		}
		foreach ( $entries as $name => $data ) {
			if ( null === $data ) {
				$zip->addEmptyDir( $name );
			} else {
				$zip->addFromString( $name, $data );
			}
		}
		$zip->close();
		return $this->file;
	}

	private function limits( array $limits ) {
		add_filter(
			'monomi_package_limits',
			static function ( $defaults ) use ( $limits ) {
				return array_merge( $defaults, $limits );
			}
		);
	}

	public function test_reads_files_and_ignores_unsafe_names_and_directories() {
		$reader = new Package_Reader();
		$this->assertTrue(
			$reader->open(
				$this->make(
					array(
						'slug/'           => null,
						'slug/a.php'      => '<?php // a',
						'slug/../evil.php' => 'x',
						'/abs.php'        => 'x',
					)
				)
			)
		);
		$this->assertSame( array( 'slug/a.php' ), $reader->names() );
		$this->assertSame( '<?php // a', $reader->read( 'slug/a.php' ) );
		$this->assertSame( 'monomi_package_missing', $reader->read( 'slug/../evil.php' )->get_error_code() );
		$reader->close();
		$this->assertSame( array(), $reader->names() );
	}

	public function test_safe_name() {
		$this->assertTrue( Package_Reader::safe_name( 'slug/includes/a.php' ) );
		foreach ( array( '', '/a', '\\a', 'a\\b', "a\0b", 'C:/a', 'a/../b', './a', 'a//b' ) as $name ) {
			$this->assertFalse( Package_Reader::safe_name( $name ), $name );
		}
	}

	public function test_rejects_corrupt_and_empty_files() {
		file_put_contents( $this->file, 'not a zip' );
		$this->assertSame( 'monomi_package_corrupt', ( new Package_Reader() )->open( $this->file )->get_error_code() );
		file_put_contents( $this->file, '' );
		$this->assertSame( 'monomi_package_unreadable', ( new Package_Reader() )->open( $this->file )->get_error_code() );
	}

	public function test_limits() {
		$file = $this->make(
			array(
				'slug/a.php' => str_repeat( 'a', 5000 ),
				'slug/b.php' => '<?php',
			)
		);

		$this->limits( array( 'entries' => 1 ) );
		$this->assertSame( 'monomi_package_too_many_entries', ( new Package_Reader() )->open( $file )->get_error_code() );

		remove_all_filters( 'monomi_package_limits' );
		$this->limits( array( 'total' => 1000 ) );
		$this->assertSame( 'monomi_package_too_large', ( new Package_Reader() )->open( $file )->get_error_code() );

		remove_all_filters( 'monomi_package_limits' );
		$this->limits( array( 'ratio' => 1 ) );
		$this->assertSame( 'monomi_package_ratio', ( new Package_Reader() )->open( $file )->get_error_code(), 'Highly compressible content looks like a zip bomb.' );

		remove_all_filters( 'monomi_package_limits' );
		$this->limits( array( 'file' => 100 ) );
		$reader = new Package_Reader();
		$this->assertTrue( $reader->open( $file ) );
		$this->assertSame( 'monomi_package_file_too_large', $reader->read( 'slug/a.php' )->get_error_code() );
		$this->assertSame( '<?php', $reader->read( 'slug/b.php' ) );
	}

	/**
	 * Rewrites a field of the end of central directory record (comment-less zip).
	 */
	private function patch_eocd( $offset, $format, $value ) {
		$data = file_get_contents( $this->file );
		$at   = strlen( $data ) - 22;
		$this->assertSame( "PK\x05\x06", substr( $data, $at, 4 ) );
		$packed = pack( $format, $value );
		file_put_contents( $this->file, substr_replace( $data, $packed, $at + $offset, strlen( $packed ) ) );
	}

	public function test_directory_reads_the_end_record() {
		$file = $this->make(
			array(
				'slug/a.php' => '<?php // a',
				'slug/b.php' => '<?php // b',
			)
		);
		$directory = Package_Reader::directory( $file, filesize( $file ) );
		$this->assertSame( 2, $directory['entries'] );
		$this->assertGreaterThan( 0, $directory['size'] );
	}

	public function test_checks_the_directory_before_listing_entries() {
		$file = $this->make(
			array(
				'slug/a.php' => '<?php // a',
				'slug/b.php' => '<?php // b',
			)
		);
		$this->limits( array( 'directory' => 10 ) );
		$this->assertSame( 'monomi_package_too_many_entries', ( new Package_Reader() )->open( $file )->get_error_code() );

		remove_all_filters( 'monomi_package_limits' );
		// A record claiming more entries than the limit is refused from the record alone.
		$this->limits( array( 'entries' => 100 ) );
		$this->patch_eocd( 8, 'v', 5000 );
		$this->patch_eocd( 10, 'v', 5000 );
		$this->assertSame( 'monomi_package_too_many_entries', ( new Package_Reader() )->open( $file )->get_error_code() );
	}

	public function test_rejects_a_record_that_does_not_match_the_entries() {
		$this->make( array( 'slug/a.php' => '<?php // a' ) );
		$this->patch_eocd( 8, 'v', 0xFFFF );
		$this->patch_eocd( 10, 'v', 0xFFFF );
		$this->assertSame( 'monomi_package_corrupt', ( new Package_Reader() )->open( $this->file )->get_error_code(), 'ZIP64 markers are refused.' );

		$this->make( array( 'slug/a.php' => '<?php // a' ) );
		$this->patch_eocd( 6, 'v', 1 );
		$this->assertSame( 'monomi_package_corrupt', ( new Package_Reader() )->open( $this->file )->get_error_code(), 'Split archives are refused.' );

		$this->make( array( 'slug/a.php' => '<?php // a' ) );
		$this->patch_eocd( 16, 'V', 0x7FFFFFFF );
		$this->assertSame( 'monomi_package_corrupt', ( new Package_Reader() )->open( $this->file )->get_error_code(), 'The directory must lie before the record.' );
	}

	public function test_archive_comments() {
		$reader = new Package_Reader();
		$this->assertTrue( $reader->open( $this->make( array( 'slug/a.php' => '<?php // a' ), 'Plugin package' ) ) );
		$this->assertSame( array( 'slug/a.php' ), $reader->names() );

		// A second record signature in the comment could make libraries disagree about the directory.
		// libzip will not write such a comment, so append it to the record by hand.
		$file    = $this->make( array( 'slug/a.php' => '<?php // a' ) );
		$comment = "PK\x05\x06" . str_repeat( "\0", 18 ) . 'more comment';
		$this->patch_eocd( 20, 'v', strlen( $comment ) );
		file_put_contents( $file, $comment, FILE_APPEND );
		$this->assertSame( 'monomi_package_corrupt', ( new Package_Reader() )->open( $file )->get_error_code() );
	}
}
