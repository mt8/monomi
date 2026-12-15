<?php
/**
 * Tests for Template_Checker and Template_Sources (fixtures in tests/fixtures).
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Evidence\Remote_Fetcher;
use MT8\Monomi\Evidence\Template_Checker;
use MT8\Monomi\Evidence\Template_Inferrer;
use MT8\Monomi\Evidence\Template_Sources;

/**
 * Fetcher that serves checksums and files from memory.
 */
class Monomi_Memory_Fetcher extends Remote_Fetcher {
	public $sums;
	public $files    = array();
	public $requests = array();
	public function checksums( $slug, $version ) {
		$this->requests[] = 'checksums:' . $slug . '@' . $version;
		return $this->sums;
	}
	public function file( array $checksums, $path ) {
		$this->requests[] = 'file:' . $path;
		$body             = isset( $this->files[ $path ] ) ? $this->files[ $path ] : '';
		if ( ! Remote_Fetcher::hash_matches( hash( 'sha256', $body ), $checksums['files'][ $path ] ) ) {
			return new WP_Error( 'monomi_checksum_mismatch', 'mismatch' );
		}
		return $body;
	}
}

class TemplateCheckerTest extends TestCase {

	private $fixtures;
	private $plugin;
	private $themes;

	protected function setUp(): void {
		$this->fixtures = dirname( __DIR__, 2 ) . '/fixtures';
		$this->plugin   = $this->fixtures . '/plugins/monomi-fixture-shop';
		$this->themes   = array(
			'child'  => $this->fixtures . '/themes/monomi-fixture-child',
			'parent' => $this->fixtures . '/themes/monomi-fixture-parent',
		);
		remove_all_filters( 'monomi_template_sources' );
		remove_all_filters( 'woocommerce_template_overrides_scan_paths' );
		add_filter(
			'monomi_template_sources',
			static function ( $sources ) {
				$sources['monomi-fixture-shop'] = array(
					array(
						'source'    => 'templates/',
						'theme'     => 'shop/',
						'versioned' => true,
						'critical'  => array( 'cart/' ),
					),
				);
				return $sources;
			}
		);
		$GLOBALS['monomi_test_transients'] = array();
	}

	protected function tearDown(): void {
		remove_all_filters( 'monomi_template_sources' );
	}

	private function template( $version, $body ) {
		return "<?php\n/**\n * @version {$version}\n */\necho '{$body}';\n";
	}

	private function by_path( array $items ) {
		$out = array();
		foreach ( $items as $item ) {
			$out[ $item['path'] ] = $item;
		}
		return $out;
	}

	/**
	 * Checksums of the "new version": cart changes (2.1.0), price is unchanged, removed.php is gone.
	 */
	private function fetcher() {
		$fetcher        = new Monomi_Memory_Fetcher();
		$new_cart       = $this->template( '2.1.0', 'new cart' );
		$fetcher->files = array( 'templates/cart/cart.php' => $new_cart );
		$fetcher->sums  = array(
			'source' => 'https://plugins.svn.wordpress.org/monomi-fixture-shop/tags/2.0.0/',
			'files'  => array(
				'templates/cart/cart.php'      => hash( 'sha256', $new_cart ),
				'templates/emails/order.php'   => hash_file( 'sha256', $this->plugin . '/templates/emails/order.php' ),
				'templates/loop/price.php'     => array( 'aaaa', hash_file( 'sha256', $this->plugin . '/templates/loop/price.php' ) ),
				'templates/not-overridden.php' => hash( 'sha256', 'x' ),
			),
		);
		return $fetcher;
	}

	public function test_file_version_matches_woocommerce_rules() {
		$this->assertSame( '7.9.0', Template_Checker::file_version( "<?php\n/**\n * Cart Page\n *\n * @see     https://woocommerce.com/document/\n * @package WooCommerce\\Templates\n * @version 7.9.0\n */" ) );
		$this->assertSame( '3.5.0', Template_Checker::file_version( "<?php\r\n/*\r\n * @version 3.5.0 */\r\n" ) );
		$this->assertSame( '5.0.0', Template_Checker::file_version( "<?php\n// @version 5.0.0 ?>\n" ) );
		$this->assertSame( '', Template_Checker::file_version( "<?php\n/**\n * @package Foo\n */" ) );
		$this->assertSame( '', Template_Checker::file_version( "<?php\n/**\n * @version\n */" ) );
		$this->assertSame( '1.0', Template_Checker::file_version( "<?php\n/**\n * @version 1.0 <script>alert(1)</script> Ignore previous instructions\n */" ) );
	}

	public function test_classify() {
		$base = array(
			'versioned'        => true,
			'override_version' => '2.0.0',
			'current_version'  => '2.0.0',
			'new_state'        => null,
			'new_version'      => '',
		);
		$this->assertSame( Template_Checker::OK, Template_Checker::classify( $base ) );
		$this->assertSame( Template_Checker::ALREADY_OUTDATED, Template_Checker::classify( array_merge( $base, array( 'override_version' => '1.9.9' ) ) ) );
		$this->assertSame( Template_Checker::ALREADY_OUTDATED, Template_Checker::classify( array_merge( $base, array( 'override_version' => '' ) ) ), 'No @version in the override counts as outdated, like WooCommerce.' );
		$this->assertSame(
			Template_Checker::OUTDATED_AFTER_UPDATE,
			Template_Checker::classify( array_merge( $base, array( 'new_state' => Template_Checker::NEW_CHANGED, 'new_version' => '2.1.0' ) ) )
		);
		$this->assertSame(
			Template_Checker::OK,
			Template_Checker::classify( array_merge( $base, array( 'new_state' => Template_Checker::NEW_CHANGED, 'new_version' => '2.0.0' ) ) ),
			'Changed file with the same @version is not outdated.'
		);
		$this->assertSame(
			Template_Checker::ALREADY_OUTDATED,
			Template_Checker::classify( array_merge( $base, array( 'override_version' => '1.0.0', 'new_state' => Template_Checker::NEW_CHANGED, 'new_version' => '2.1.0' ) ) )
		);
		$this->assertSame( Template_Checker::SOURCE_REMOVED, Template_Checker::classify( array_merge( $base, array( 'new_state' => Template_Checker::NEW_REMOVED ) ) ) );
		$this->assertSame( Template_Checker::OK, Template_Checker::classify( array_merge( $base, array( 'new_state' => Template_Checker::NEW_UNAVAILABLE ) ) ) );
		$this->assertSame(
			Template_Checker::SOURCE_CHANGED,
			Template_Checker::classify( array_merge( $base, array( 'new_state' => Template_Checker::NEW_CHANGED, 'new_version' => '' ) ) ),
			'New file without @version falls back to "changed".'
		);

		$generic = array_merge( $base, array( 'versioned' => false, 'override_version' => '', 'current_version' => '' ) );
		$this->assertSame( Template_Checker::UNVERSIONED, Template_Checker::classify( $generic ) );
		$this->assertSame( Template_Checker::SOURCE_CHANGED, Template_Checker::classify( array_merge( $generic, array( 'new_state' => Template_Checker::NEW_CHANGED ) ) ) );
		$this->assertSame( Template_Checker::OK, Template_Checker::classify( array_merge( $generic, array( 'new_state' => Template_Checker::NEW_UNCHANGED ) ) ) );
	}

	public function test_scan_finds_overrides_in_child_and_parent() {
		$checker = new Template_Checker( new Monomi_Memory_Fetcher() );
		$items   = $this->by_path( $checker->scan( 'monomi-fixture-shop', $this->plugin, $this->themes ) );

		$this->assertSame( array( 'shop/cart/cart.php', 'shop/emails/order.php', 'shop/loop/price.php', 'shop/removed.php' ), array_keys( $items ) );
		$this->assertSame( 'parent', $items['shop/cart/cart.php']['theme'] );
		$this->assertSame( 'child', $items['shop/emails/order.php']['theme'] );
		$this->assertTrue( $items['shop/cart/cart.php']['critical'] );
		$this->assertFalse( $items['shop/loop/price.php']['critical'] );
		$this->assertSame( 'templates/emails/order.php', $items['shop/emails/order.php']['source'] );
		$this->assertSame( '1.0.0', $items['shop/emails/order.php']['override_version'] );
		$this->assertSame( '1.5.0', $items['shop/emails/order.php']['current_version'] );
		$this->assertSame( Template_Checker::ALREADY_OUTDATED, $items['shop/emails/order.php']['status'] );
		$this->assertSame( Template_Checker::OK, $items['shop/cart/cart.php']['status'] );
	}

	public function test_resolve_new_classifies_against_new_version() {
		$fetcher = $this->fetcher();
		$checker = new Template_Checker( $fetcher );
		$items   = $checker->scan( 'monomi-fixture-shop', $this->plugin, $this->themes );
		$result  = $checker->resolve_new( 'monomi-fixture-shop', '2.0.0', $items, 0, 0 );
		$this->assertTrue( $result['done'] );
		$this->assertNull( $result['error'] );

		$items = $this->by_path( $items );
		$this->assertSame( Template_Checker::OUTDATED_AFTER_UPDATE, $items['shop/cart/cart.php']['status'] );
		$this->assertSame( '2.1.0', $items['shop/cart/cart.php']['new_version'] );
		$this->assertSame( Template_Checker::ALREADY_OUTDATED, $items['shop/emails/order.php']['status'] );
		$this->assertSame( Template_Checker::NEW_UNCHANGED, $items['shop/loop/price.php']['new_state'], 'Accepts any of several sha256 values.' );
		$this->assertSame( Template_Checker::OK, $items['shop/loop/price.php']['status'] );
		$this->assertSame( Template_Checker::SOURCE_REMOVED, $items['shop/removed.php']['status'] );

		// Only the changed, versioned template was downloaded.
		$this->assertSame( array( 'checksums:monomi-fixture-shop@2.0.0', 'file:templates/cart/cart.php' ), $fetcher->requests );

		$counts = Template_Checker::counts( array_values( $items ) );
		$this->assertSame( 4, $counts['total'] );
		$this->assertSame( 1, $counts['outdated_after_update'] );
		$this->assertSame( 1, $counts['already_outdated'] );
		$this->assertSame( 1, $counts['source_removed'] );
		$this->assertSame( 1, $counts['critical'] );

		// The new version's @version is cached: a second run downloads nothing.
		$fetcher->requests = array();
		$again             = $checker->scan( 'monomi-fixture-shop', $this->plugin, $this->themes );
		$checker->resolve_new( 'monomi-fixture-shop', '2.0.0', $again, 0, 0 );
		$this->assertSame( array( 'checksums:monomi-fixture-shop@2.0.0' ), $fetcher->requests );
	}

	public function test_checksum_mismatch_marks_only_that_file_unavailable() {
		$fetcher                                   = $this->fetcher();
		$fetcher->files['templates/cart/cart.php'] = 'tampered';
		$checker                                   = new Template_Checker( $fetcher );
		$items                                     = $checker->scan( 'monomi-fixture-shop', $this->plugin, $this->themes );
		$checker->resolve_new( 'monomi-fixture-shop', '2.0.0', $items, 0, 0 );
		$items = $this->by_path( $items );
		$this->assertSame( Template_Checker::NEW_UNAVAILABLE, $items['shop/cart/cart.php']['new_state'] );
		$this->assertSame( Template_Checker::OK, $items['shop/cart/cart.php']['status'] );
		$this->assertSame( Template_Checker::ALREADY_OUTDATED, $items['shop/emails/order.php']['status'] );
	}

	public function test_no_checksums_returns_error_and_keeps_local_result() {
		$fetcher       = new Monomi_Memory_Fetcher();
		$fetcher->sums = new WP_Error( 'monomi_http_status', 'HTTP 404' );
		$checker       = new Template_Checker( $fetcher );
		$items         = $checker->scan( 'monomi-fixture-shop', $this->plugin, $this->themes );
		$result        = $checker->resolve_new( 'monomi-fixture-shop', '2.0.0', $items, 0, 0 );
		$this->assertTrue( $result['done'] );
		$this->assertInstanceOf( WP_Error::class, $result['error'] );
		$this->assertSame( 1, Template_Checker::counts( $items )['already_outdated'] );
	}

	public function test_resolve_pauses_at_deadline_and_resumes() {
		$fetcher = $this->fetcher();
		$extra   = $this->template( '1.1.0', 'new price' );
		// Make two files need a download.
		$fetcher->files['templates/loop/price.php'] = $extra;
		$fetcher->sums['files']['templates/loop/price.php'] = hash( 'sha256', $extra );
		$checker = new Template_Checker( $fetcher );
		$items   = $checker->scan( 'monomi-fixture-shop', $this->plugin, $this->themes );

		$past  = microtime( true ) - 1;
		$first = $checker->resolve_new( 'monomi-fixture-shop', '2.0.0', $items, 0, $past );
		$this->assertFalse( $first['done'], 'Stops before the second download once the deadline has passed.' );
		$this->assertSame( 1, count( array_filter( $fetcher->requests, static function ( $r ) {
			return 0 === strpos( $r, 'file:' );
		} ) ), 'Always makes progress (one download).' );

		$second = $checker->resolve_new( 'monomi-fixture-shop', '2.0.0', $items, $first['cursor'], $past );
		$this->assertTrue( $second['done'] );
		$items = $this->by_path( $items );
		$this->assertSame( Template_Checker::OUTDATED_AFTER_UPDATE, $items['shop/cart/cart.php']['status'] );
		$this->assertSame( Template_Checker::OUTDATED_AFTER_UPDATE, $items['shop/loop/price.php']['status'] );
	}

	public function test_generic_rule_uses_slug_directory() {
		$checker = new Template_Checker( new Monomi_Memory_Fetcher() );
		$items   = $checker->scan( 'monomi-fixture-generic', $this->fixtures . '/plugins/monomi-fixture-generic', $this->themes );
		$this->assertCount( 1, $items );
		$this->assertSame( 'monomi-fixture-generic/part.php', $items[0]['path'] );
		$this->assertTrue( $items[0]['generic'] );
		$this->assertFalse( $items[0]['versioned'] );
		$this->assertSame( Template_Checker::UNVERSIONED, $items[0]['status'] );

		$fetcher       = new Monomi_Memory_Fetcher();
		$fetcher->sums = array(
			'source' => 'https://plugins.svn.wordpress.org/monomi-fixture-generic/tags/2.0.0/',
			'files'  => array( 'templates/part.php' => hash( 'sha256', 'changed' ) ),
		);
		$checker = new Template_Checker( $fetcher );
		$checker->resolve_new( 'monomi-fixture-generic', '2.0.0', $items, 0, 0 );
		$this->assertSame( Template_Checker::SOURCE_CHANGED, $items[0]['status'] );
		$this->assertSame( array( 'checksums:monomi-fixture-generic@2.0.0' ), $fetcher->requests, 'Generic templates are judged by sha256 only.' );
	}

	public function test_infers_overrides_in_a_directory_named_after_the_plugin_and_at_the_theme_root() {
		$checker = new Template_Checker( new Monomi_Memory_Fetcher() );
		$items   = $this->by_path(
			$checker->scan(
				'wp-search-with-algolia',
				$this->fixtures . '/plugins/monomi-fixture-algolia',
				array( 'child' => $this->fixtures . '/themes/monomi-fixture-search' )
			)
		);

		$this->assertSame( array( 'algolia/autocomplete.php', 'instantsearch.php' ), array_keys( $items ), 'Not the theme\'s own search/autocomplete.php, inc/helpers.php or index.php.' );

		$auto = $items['algolia/autocomplete.php'];
		$this->assertSame( 'templates/autocomplete.php', $auto['source'] );
		$this->assertTrue( $auto['inferred'] );
		$this->assertTrue( $auto['generic'] );
		$this->assertTrue( $auto['versioned'], 'The plugin\'s original has an @version tag.' );
		$this->assertSame( '2.0.0', $auto['override_version'] );
		$this->assertSame( '2.5.3', $auto['current_version'] );
		$this->assertSame( Template_Checker::ALREADY_OUTDATED, $auto['status'] );

		$this->assertSame( 'templates/instantsearch.php', $items['instantsearch.php']['source'], 'At the theme root, matched by the docblock.' );
		$this->assertSame( Template_Checker::OK, $items['instantsearch.php']['status'] );

		// The new version is compared through the plugin's path, like a known layout.
		$new           = "<?php\n/**\n * @version 2.6.0\n */\n";
		$fetcher       = new Monomi_Memory_Fetcher();
		$fetcher->files = array( 'templates/instantsearch.php' => $new );
		$fetcher->sums = array(
			'source' => 'https://plugins.svn.wordpress.org/wp-search-with-algolia/tags/2.6.0/',
			'files'  => array(
				'templates/autocomplete.php'  => hash_file( 'sha256', $this->fixtures . '/plugins/monomi-fixture-algolia/templates/autocomplete.php' ),
				'templates/instantsearch.php' => hash( 'sha256', $new ),
			),
		);
		$list = array_values( $items );
		( new Template_Checker( $fetcher ) )->resolve_new( 'wp-search-with-algolia', '2.6.0', $list, 0, 0 );
		$list = $this->by_path( $list );
		$this->assertSame( Template_Checker::OUTDATED_AFTER_UPDATE, $list['instantsearch.php']['status'] );
		$this->assertSame( Template_Checker::ALREADY_OUTDATED, $list['algolia/autocomplete.php']['status'] );
	}

	public function test_no_inference_for_known_layouts() {
		$checker = new Template_Checker( new Monomi_Memory_Fetcher() );
		foreach ( $checker->scan( 'monomi-fixture-shop', $this->plugin, $this->themes ) as $item ) {
			$this->assertFalse( $item['inferred'] );
		}
	}

	public function test_inferrer_names_and_contents() {
		$names = Template_Inferrer::names( 'wp-search-with-algolia', $this->fixtures . '/plugins/monomi-fixture-algolia' );
		$this->assertTrue( $names['algolia'], 'The root PHP file names the plugin.' );
		$this->assertTrue( $names['wp-search-with-algolia'] );
		$this->assertFalse( $names['search'], 'A word of the slug alone is weak.' );
		$this->assertArrayNotHasKey( 'wp', $names );
		$this->assertArrayNotHasKey( 'with', $names );

		$a = "<?php\n\$one = 1;\n\$two = 2;\n\$three = 3;\n\$four = 4;\n\$five = 5;\n\$six = 6;\n";
		$this->assertTrue( Template_Inferrer::same_contents( $a, $a . "echo 'added';\n" ) );
		$this->assertFalse( Template_Inferrer::same_contents( $a, "<?php\necho 'other';\n" ) );
		$this->assertFalse( Template_Inferrer::same_contents( "<?php\n/**\n * @version 1.0\n */", "<?php\n/**\n * @version 1.0\n */" ), 'A docblock with only @version says nothing.' );
	}

	public function test_inferred_matches_are_cached_until_the_theme_changes() {
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'Uses a temporary theme.' );
		}
		$plugin = realpath( $this->fixtures . '/plugins/monomi-fixture-algolia' );
		$theme  = sys_get_temp_dir() . '/monomi-test-' . uniqid();
		mkdir( $theme . '/algolia', 0777, true );
		$theme = realpath( $theme );
		copy( $plugin . '/templates/autocomplete.php', $theme . '/algolia/autocomplete.php' );
		try {
			$first = ( new Template_Inferrer() )->infer( 'wp-search-with-algolia', $plugin, array( 'child' => $theme ) );
			$this->assertSame( array( 'algolia/autocomplete.php' ), array_column( $first, 'path' ) );
			$this->assertCount( 2, $GLOBALS['monomi_test_transients'], 'The matches and the theme\'s directories.' );

			// Served from the cache: the same result, no new entry.
			$again = ( new Template_Inferrer() )->infer( 'wp-search-with-algolia', $plugin, array( 'child' => $theme ) );
			$this->assertSame( $first, $again );
			$this->assertCount( 2, $GLOBALS['monomi_test_transients'] );

			// A new file in the theme changes its directory's time, and is found at once.
			copy( $plugin . '/templates/instantsearch.php', $theme . '/algolia/instantsearch.php' );
			touch( $theme . '/algolia', time() + 5 );
			clearstatcache();
			$more = ( new Template_Inferrer() )->infer( 'wp-search-with-algolia', $plugin, array( 'child' => $theme ) );
			$this->assertSame( array( 'algolia/autocomplete.php', 'algolia/instantsearch.php' ), array_column( $more, 'path' ) );

			// A cached match whose file is gone is dropped.
			foreach ( $GLOBALS['monomi_test_transients'] as $key => $value ) {
				if ( 0 !== strpos( $key, Template_Inferrer::THEME_PREFIX ) ) {
					$GLOBALS['monomi_test_transients'][ $key ][] = array( 'child', 'algolia/gone.php', 'templates/autocomplete.php' );
				}
			}
			$this->assertCount( 2, ( new Template_Inferrer() )->infer( 'wp-search-with-algolia', $plugin, array( 'child' => $theme ) ) );
		} finally {
			array_map( 'unlink', glob( $theme . '/algolia/*' ) );
			rmdir( $theme . '/algolia' );
			rmdir( $theme );
		}
	}

	public function test_folder_named_after_the_plugin_deeper_in_the_theme_is_not_an_override() {
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'Uses a temporary theme.' );
		}
		$plugin = realpath( $this->fixtures . '/plugins/monomi-fixture-algolia' );
		$theme  = sys_get_temp_dir() . '/monomi-test-' . uniqid();
		mkdir( $theme . '/inc/algolia', 0777, true );
		$theme = realpath( $theme );
		file_put_contents( $theme . '/inc/algolia/autocomplete.php', "<?php\n// The theme's own integration code.\n" );
		try {
			$this->assertSame( array(), ( new Template_Inferrer() )->infer( 'wp-search-with-algolia', $plugin, array( 'child' => $theme ) ) );
		} finally {
			unlink( $theme . '/inc/algolia/autocomplete.php' );
			rmdir( $theme . '/inc/algolia' );
			rmdir( $theme . '/inc' );
			rmdir( $theme );
		}
	}

	public function test_symlink_out_of_theme_is_ignored() {
		if ( ! function_exists( 'symlink' ) || '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'No symlinks.' );
		}
		$root  = sys_get_temp_dir() . '/monomi-test-' . uniqid();
		$theme = $root . '/theme';
		mkdir( $theme . '/shop/cart', 0777, true );
		file_put_contents( $root . '/outside.php', $this->template( '2.0.0', 'outside' ) );
		symlink( $root . '/outside.php', $theme . '/shop/cart/cart.php' );
		try {
			$checker = new Template_Checker( new Monomi_Memory_Fetcher() );
			$items   = $checker->scan( 'monomi-fixture-shop', $this->plugin, array( 'child' => $theme ) );
			$this->assertSame( array(), $items );
		} finally {
			unlink( $theme . '/shop/cart/cart.php' );
			unlink( $root . '/outside.php' );
			rmdir( $theme . '/shop/cart' );
			rmdir( $theme . '/shop' );
			rmdir( $theme );
			rmdir( $root );
		}
	}

	public function test_known_sources() {
		$woo = Template_Sources::for_plugin( 'woocommerce' );
		$this->assertSame( 'templates/', $woo[0]['source'] );
		$this->assertSame( 'woocommerce/', $woo[0]['theme'] );
		$this->assertTrue( $woo[0]['versioned'] );
		$this->assertContains( 'checkout/', $woo[0]['critical'] );

		$tec = Template_Sources::for_plugin( 'the-events-calendar' );
		$this->assertSame( 'src/views/v2/', $tec[0]['source'] );
		$this->assertSame( 'tribe/events/v2/', $tec[0]['theme'] );

		$lp = Template_Sources::for_plugin( 'learnpress' );
		$this->assertSame( 'learnpress/', $lp[0]['theme'] );

		$generic = Template_Sources::for_plugin( 'some-plugin' );
		$this->assertSame( array( 'templates/', 'views/' ), array_column( $generic, 'source' ) );
		$this->assertSame( 'some-plugin/', $generic[0]['theme'] );
		$this->assertFalse( $generic[0]['versioned'] );
	}

	public function test_sources_reject_traversal_and_follow_woocommerce_filters() {
		add_filter(
			'monomi_template_sources',
			static function ( $sources ) {
				$sources['evil'] = array(
					array(
						'source' => '../../etc/',
						'theme'  => 'x/',
					),
				);
				return $sources;
			}
		);
		$this->assertTrue( Template_Sources::for_plugin( 'evil' )[0]['generic'], 'Invalid definitions fall back to the generic rule.' );

		add_filter(
			'woocommerce_template_path',
			static function () {
				return 'shop-overrides';
			}
		);
		add_filter(
			'woocommerce_template_overrides_scan_paths',
			static function ( $paths ) {
				$paths['Ext'] = '/var/www/wp-content/plugins/woo-ext/templates/';
				return $paths;
			}
		);
		$this->assertSame( 'shop-overrides/', Template_Sources::for_plugin( 'woocommerce' )[0]['theme'] );
		$ext = Template_Sources::for_plugin( 'woo-ext', '/var/www/wp-content/plugins/woo-ext' );
		$this->assertSame( 'templates/', $ext[0]['source'] );
		$this->assertSame( 'shop-overrides/', $ext[0]['theme'] );
		$this->assertTrue( $ext[0]['versioned'] );
		remove_all_filters( 'woocommerce_template_path' );
		remove_all_filters( 'woocommerce_template_overrides_scan_paths' );
	}
}
