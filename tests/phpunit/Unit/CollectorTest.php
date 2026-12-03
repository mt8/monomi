<?php
/**
 * Tests for Collector's static helpers: versioning habit and plugin category.
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Collector;

class CollectorTest extends TestCase {

	/**
	 * Versions major.0 … major.$last for each major.
	 *
	 * @param array<int, int> $series Major => highest minor.
	 * @return string[]
	 */
	private static function versions( array $series ) {
		$out = array();
		foreach ( $series as $major => $last ) {
			for ( $minor = 0; $minor <= $last; $minor++ ) {
				$out[] = $major . '.' . $minor;
				$out[] = $major . '.' . $minor . '.1';
			}
		}
		$out[] = 'trunk';
		return $out;
	}

	public function test_decimal_versioning_from_the_last_three_finished_majors() {
		// Yoast SEO: 26.0 … 26.9, 27.0 … 27.9, 28.0 … 28.9, then 29.0.
		$this->assertSame( 'decimal', Collector::versioning( self::versions( array( 25 => 9, 26 => 9, 27 => 9, 28 => 9, 29 => 0 ) ) ) );
		// An older series that stopped elsewhere does not matter.
		$this->assertSame( 'decimal', Collector::versioning( self::versions( array( 2 => 4, 3 => 9, 4 => 9, 5 => 9, 6 => 2 ) ) ) );
	}

	public function test_other_versioning_keeps_majors_major() {
		// Elementor: 3.0 … 3.35, then 4.x.
		$this->assertNull( Collector::versioning( self::versions( array( 2 => 9, 3 => 35, 4 => 4 ) ) ) );
		// One of the last three finished majors ran past x.9.
		$this->assertNull( Collector::versioning( self::versions( array( 1 => 9, 2 => 9, 3 => 11, 4 => 10 ) ) ) );
		// Fewer than three finished majors: not enough history.
		$this->assertNull( Collector::versioning( self::versions( array( 4 => 9, 5 => 0 ) ) ) );
		$this->assertNull( Collector::versioning( array() ) );
		$this->assertNull( Collector::versioning( array( 'trunk', '1.0-beta' ) ) );
	}

	public function test_calendar_versioning() {
		$this->assertSame( 'calendar', Collector::versioning( array( '2025.11.0', '2025.12.1', '2026.1.0' ) ) );
	}

	public function test_category_from_slug_requires_and_tags() {
		$this->assertSame( 'ecommerce', Collector::detect_category( 'woocommerce' ) );
		// Query Monitor: a profiler that tags "performance".
		$this->assertNull( Collector::detect_category( 'query-monitor', array( 'debug', 'debug-bar', 'development', 'performance', 'query-monitor' ) ) );
		// WP Crontrol: tags "woocommerce" because it shows WooCommerce's cron events.
		$this->assertNull( Collector::detect_category( 'wp-crontrol', array( 'cron', 'crontrol', 'debug', 'woocommerce', 'wp-cron' ) ) );
		$this->assertNull( Collector::detect_category( 'some-tool', array( 'woocommerce', 'export' ) ) );
		// An add-on that requires WooCommerce is e-commerce.
		$this->assertSame( 'ecommerce', Collector::detect_category( 'acme-gateway', array( 'payments-api' ), array( 'woocommerce' ) ) );
		// "performance" alone does not mean cache; "cache" does.
		$this->assertNull( Collector::detect_category( 'acme-images', array( 'images', 'performance', 'optimize' ) ) );
		$this->assertSame( 'cache', Collector::detect_category( 'acme-cache', array( 'cache', 'performance' ) ) );
		$this->assertSame( 'ecommerce', Collector::detect_category( 'acme-shop', array( 'shop', 'products' ) ) );
	}

	/**
	 * An environment as Collector::environment() builds it before hashing.
	 *
	 * @param string $php PHP version.
	 * @return array
	 */
	private static function env( $php ) {
		return array(
			'wp_version'     => '7.1.5',
			'php_version'    => $php,
			'theme'          => 'Twenty Twenty-Five 1.3',
			'active_plugins' => array(
				array(
					'slug'    => 'akismet',
					'version' => '5.4',
				),
			),
		);
	}

	public function test_php_branch() {
		$this->assertSame( '8.3', Collector::php_branch( '8.3.30' ) );
		$this->assertSame( '8.3', Collector::php_branch( '8.3.6-0ubuntu0.24.04.5' ) );
		$this->assertSame( '7.4', Collector::php_branch( '7.4' ) );
	}

	public function test_env_hash_ignores_the_php_patch_release() {
		// Web (FPM) and WP-CLI on different patch releases.
		$this->assertSame( Collector::env_hash( self::env( '8.3.30' ) ), Collector::env_hash( self::env( '8.3.37' ) ) );
		$this->assertSame( Collector::env_hash( self::env( '8.3.30' ) ), Collector::env_hash( self::env( '8.3.37' ), '8.3' ) );
	}

	public function test_env_hash_changes_with_the_php_minor_version() {
		$this->assertNotSame( Collector::env_hash( self::env( '8.3.30' ) ), Collector::env_hash( self::env( '8.4.1' ) ) );
		$this->assertNotSame( Collector::env_hash( self::env( '8.3.30' ) ), Collector::env_hash( self::env( '7.3.30' ) ) );
	}

	public function test_legacy_env_hashes_cover_every_patch_of_the_same_minor() {
		// The hash Monomi 0.9.0 stored: the whole environment with the full PHP version.
		$stored = static function ( $php ) {
			return md5( (string) wp_json_encode( self::env( $php ) ) );
		};
		$legacy = Collector::legacy_env_hashes( self::env( '8.3.37' ) );
		$this->assertContains( $stored( '8.3.37' ), $legacy );
		$this->assertContains( $stored( '8.3.30' ), $legacy );
		$this->assertContains( $stored( '8.3.0' ), $legacy );
		$this->assertNotContains( $stored( '8.4.1' ), $legacy );
		$this->assertNotContains( Collector::env_hash( self::env( '8.3.37' ) ), array( $stored( '8.3.37' ) ) );

		// Another site setup is not taken for this one.
		$other               = self::env( '8.3.30' );
		$other['wp_version'] = '7.1.4';
		$this->assertNotContains( md5( (string) wp_json_encode( $other ) ), $legacy );

		// Distribution builds put more after the patch release.
		$this->assertContains( $stored( '8.3.6-0ubuntu0.24.04.5' ), Collector::legacy_env_hashes( self::env( '8.3.6-0ubuntu0.24.04.5' ) ) );
	}
}
