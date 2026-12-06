<?php
/**
 * Integration: reading packages with PclZip (bundled with WordPress), the fallback when
 * ZipArchive is missing.
 *
 * @package MT8\Monomi
 */

use MT8\Monomi\Evidence\Package_Reader;

class PackageReaderPclZipTest extends WP_UnitTestCase {

	private $file;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'ZipArchive is needed to build the test packages.' );
		}
		$this->file = wp_tempnam( 'monomi-test' );
		$zip        = new ZipArchive();
		$zip->open( $this->file, ZipArchive::OVERWRITE );
		$zip->addFromString( 'slug/a.php', '<?php // a' );
		$zip->addFromString( 'slug/b.php', '<?php // b' );
		$zip->close();
	}

	public function tear_down() {
		remove_all_filters( 'monomi_package_limits' );
		if ( $this->file && file_exists( $this->file ) ) {
			unlink( $this->file );
		}
		parent::tear_down();
	}

	private function patch_eocd( $offset, $format, $value ) {
		$data = file_get_contents( $this->file );
		$at   = strlen( $data ) - 22;
		$this->assertSame( "PK\x05\x06", substr( $data, $at, 4 ) );
		$packed = pack( $format, $value );
		file_put_contents( $this->file, substr_replace( $data, $packed, $at + $offset, strlen( $packed ) ) );
	}

	public function test_reads_files_with_pclzip() {
		$reader = new Package_Reader();
		$this->assertTrue( $reader->open( $this->file, false ) );
		$this->assertSame( array( 'slug/a.php', 'slug/b.php' ), $reader->names() );
		$this->assertSame( '<?php // b', $reader->read( 'slug/b.php' ) );
	}

	public function test_entry_count_is_checked_before_pclzip_lists_entries() {
		// PclZip::listContent() would loop over the claimed number of entries.
		$this->patch_eocd( 8, 'v', 60000 );
		$this->patch_eocd( 10, 'v', 60000 );
		$this->assertSame( 'monomi_package_too_many_entries', ( new Package_Reader() )->open( $this->file, false )->get_error_code() );
	}

	public function test_directory_size_is_checked_before_pclzip_lists_entries() {
		add_filter(
			'monomi_package_limits',
			static function ( $limits ) {
				$limits['directory'] = 10;
				return $limits;
			}
		);
		$this->assertSame( 'monomi_package_too_many_entries', ( new Package_Reader() )->open( $this->file, false )->get_error_code() );
	}

	public function test_a_second_record_in_the_comment_is_refused() {
		// PclZip takes the first signature in the last 64 KB; it must not differ from the one checked.
		$comment = "PK\x05\x06" . pack( 'vvvvVVv', 0, 0, 60000, 60000, 0, 0, 0 ) . 'tail';
		$this->patch_eocd( 20, 'v', strlen( $comment ) );
		file_put_contents( $this->file, $comment, FILE_APPEND );
		$this->assertSame( 'monomi_package_corrupt', ( new Package_Reader() )->open( $this->file, false )->get_error_code() );
	}
}
