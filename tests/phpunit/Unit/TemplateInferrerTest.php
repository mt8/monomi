<?php
/**
 * Tests for Template_Inferrer (plugins and themes built in a temporary directory).
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Evidence\Remote_Fetcher;
use MT8\Monomi\Evidence\Template_Checker;
use MT8\Monomi\Evidence\Template_Inferrer;

class TemplateInferrerTest extends TestCase {

	private $root;

	protected function setUp(): void {
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'Uses temporary directories with POSIX paths.' );
		}
		$this->root = sys_get_temp_dir() . '/monomi-inferrer-' . uniqid();
		mkdir( $this->root, 0777, true );
		$this->root                        = realpath( $this->root );
		$GLOBALS['monomi_test_transients'] = array();
	}

	protected function tearDown(): void {
		if ( $this->root && is_dir( $this->root ) ) {
			$this->remove( $this->root );
		}
	}

	private function remove( $dir ) {
		foreach ( scandir( $dir ) as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path = $dir . '/' . $name;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$this->remove( $path );
			} else {
				unlink( $path );
			}
		}
		rmdir( $dir );
	}

	/**
	 * Writes files (relative path => contents) under a new directory and returns it.
	 */
	private function tree( $name, array $files ) {
		$dir = $this->root . '/' . $name;
		foreach ( $files as $path => $body ) {
			$file = $dir . '/' . $path;
			if ( ! is_dir( dirname( $file ) ) ) {
				mkdir( dirname( $file ), 0777, true );
			}
			file_put_contents( $file, $body );
		}
		return $dir;
	}

	/**
	 * A template with a docblock that no other file shares, and enough lines to compare.
	 */
	private function template( $label, $extra = '' ) {
		$body = "<?php\n/**\n * Template: {$label}.\n *\n * @package Acme\n * @version 1.0.0\n */\n";
		for ( $i = 1; $i <= 10; $i++ ) {
			$body .= "echo '{$label} line {$i}';\n";
		}
		return $body . $extra;
	}

	private function paths( array $matches ) {
		$out = array();
		foreach ( $matches as $match ) {
			$out[ $match['path'] ] = $match['source'];
		}
		return $out;
	}

	private function infer( $slug, $plugin, array $themes, array $skip = array() ) {
		return ( new Template_Inferrer() )->infer( $slug, $plugin, $themes, $skip );
	}

	public function test_word_of_the_slug_needs_two_matching_segments() {
		$plugin = $this->tree(
			'acme-search-forms',
			array(
				'acme-search-forms.php'     => '<?php // Plugin.',
				'templates/forms/login.php' => $this->template( 'login' ),
				'templates/box.php'         => $this->template( 'box' ),
			)
		);
		$theme  = $this->tree(
			'theme',
			array(
				// "search" is only a word of the slug: forms/login.php (two segments) is enough.
				'search/forms/login.php' => "<?php\n// Rewritten by the theme.\n",
				// One segment is not.
				'search/box.php'         => "<?php\n// The theme's own box.\n",
			)
		);
		$this->assertSame(
			array( 'search/forms/login.php' => 'templates/forms/login.php' ),
			$this->paths( $this->infer( 'acme-search-forms', $plugin, array( 'child' => $theme ) ) )
		);
	}

	public function test_contents_match_in_a_folder_with_another_name() {
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'         => '<?php // Plugin.',
				'views/widget.php' => $this->template( 'widget' ),
				'views/list.php'   => $this->template( 'list' ),
				'views/card.php'   => "<?php\necho 'card';\n",
			)
		);
		$theme  = $this->tree(
			'theme',
			array(
				// Docblock removed, two lines added: most lines are still the plugin's.
				'partials/widget.php' => str_replace( "/**\n * Template: widget.\n *\n * @package Acme\n * @version 1.0.0\n */\n", '', $this->template( 'widget', "echo 'added by the theme';\necho 'and another line';\n" ) ),
				// Same name, other contents.
				'partials/list.php'   => "<?php\n// The theme's own list.\necho 'one';\necho 'two';\necho 'three';\necho 'four';\necho 'five';\n",
				// Too short to say anything, even when equal.
				'partials/card.php'   => "<?php\necho 'card';\n",
			)
		);
		$this->assertSame(
			array( 'partials/widget.php' => 'views/widget.php' ),
			$this->paths( $this->infer( 'acme', $plugin, array( 'child' => $theme ) ) )
		);
	}

	public function test_child_theme_comes_before_the_parent() {
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'           => '<?php // Plugin.',
				'templates/both.php' => $this->template( 'both' ),
				'templates/only.php' => $this->template( 'only' ),
			)
		);
		$child  = $this->tree( 'child', array( 'acme/both.php' => '<?php // Child.' ) );
		$parent = $this->tree(
			'parent',
			array(
				'acme/both.php' => '<?php // Parent.',
				'acme/only.php' => '<?php // Parent.',
			)
		);
		$roles = array();
		foreach ( $this->infer( 'acme', $plugin, array( 'child' => $child, 'parent' => $parent ) ) as $match ) {
			$roles[ $match['path'] ] = $match['role'];
			$this->assertSame( ( 'child' === $match['role'] ? $child : $parent ) . '/' . $match['path'], $match['file'] );
		}
		$this->assertSame(
			array(
				'acme/both.php' => 'child',
				'acme/only.php' => 'parent',
			),
			$roles
		);
	}

	public function test_paths_already_found_are_skipped() {
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'        => '<?php // Plugin.',
				'templates/a.php' => $this->template( 'a' ),
				'templates/b.php' => $this->template( 'b' ),
			)
		);
		$theme  = $this->tree(
			'theme',
			array(
				'acme/a.php' => '<?php // Theme.',
				'acme/b.php' => '<?php // Theme.',
			)
		);
		$this->assertSame(
			array( 'acme/b.php' => 'templates/b.php' ),
			$this->paths( $this->infer( 'acme', $plugin, array( 'child' => $theme ), array( 'acme/a.php' ) ) )
		);
	}

	public function test_the_longest_matching_path_wins() {
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'                 => '<?php // Plugin.',
				'templates/item.php'       => $this->template( 'item' ),
				'templates/admin/item.php' => $this->template( 'admin item' ),
				'templates/shop/item.php'  => $this->template( 'shop item' ),
			)
		);
		$theme  = $this->tree(
			'theme',
			array(
				'acme/shop/item.php' => '<?php // Theme.',
				'acme/item.php'      => '<?php // Theme.',
			)
		);
		$found = $this->paths( $this->infer( 'acme', $plugin, array( 'child' => $theme ) ) );
		$this->assertSame( 'templates/shop/item.php', $found['acme/shop/item.php'] );
		$this->assertArrayHasKey( 'acme/item.php', $found );
	}

	public function test_dependency_and_hidden_folders_other_files_and_the_plugin_root_are_ignored() {
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'                    => '<?php // Plugin.',
				'helpers.php'                 => $this->template( 'root helper' ),
				'vendor/lib/in-vendor.php'    => $this->template( 'vendor' ),
				'node_modules/x/in-node.php'  => $this->template( 'node' ),
				'tests/in-tests.php'          => $this->template( 'tests' ),
				'.hidden/in-hidden.php'       => $this->template( 'hidden' ),
				'templates/script.js'         => 'console.log(1);',
				'templates/v1.2/versioned.php' => $this->template( 'versioned' ),
				'templates/page.html'         => '<div>page</div>',
				'templates/real.php'          => $this->template( 'real' ),
			)
		);
		$theme  = $this->tree(
			'theme',
			array(
				'acme/helpers.php'             => '<?php // Theme.',
				'acme/in-vendor.php'           => '<?php // Theme.',
				'acme/in-node.php'             => '<?php // Theme.',
				'acme/in-tests.php'            => '<?php // Theme.',
				'acme/in-hidden.php'           => '<?php // Theme.',
				'acme/script.js'               => 'console.log(2);',
				'acme/v1.2/versioned.php'      => '<?php // Theme.',
				'acme/page.html'               => '<div>theme</div>',
				'acme/real.php'                => '<?php // Theme.',
				'node_modules/acme/real.php'   => '<?php // Not the theme\'s.',
				'.git/acme/real.php'           => '<?php // Not the theme\'s.',
			)
		);
		$this->assertSame(
			array(
				'acme/page.html'          => 'templates/page.html',
				'acme/real.php'           => 'templates/real.php',
				'acme/v1.2/versioned.php' => 'templates/v1.2/versioned.php',
			),
			$this->paths( $this->infer( 'acme', $plugin, array( 'child' => $theme ) ) )
		);
	}

	public function test_theme_file_names_at_the_root_are_never_matched() {
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'             => '<?php // Plugin.',
				'templates/header.php' => $this->template( 'header' ),
				'templates/promo.php'  => $this->template( 'promo' ),
			)
		);
		$theme  = $this->tree(
			'theme',
			array(
				'header.php' => $this->template( 'header' ),
				'promo.php'  => $this->template( 'promo' ),
			)
		);
		$this->assertSame(
			array( 'promo.php' => 'templates/promo.php' ),
			$this->paths( $this->infer( 'acme', $plugin, array( 'child' => $theme ) ) )
		);
	}

	public function test_symlink_out_of_the_theme_is_ignored() {
		if ( ! function_exists( 'symlink' ) ) {
			$this->markTestSkipped( 'No symlinks.' );
		}
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'           => '<?php // Plugin.',
				'templates/part.php' => $this->template( 'part' ),
			)
		);
		$theme  = $this->tree( 'theme', array( 'acme/keep.txt' => '' ) );
		file_put_contents( $this->root . '/outside.php', $this->template( 'part' ) );
		symlink( $this->root . '/outside.php', $theme . '/acme/part.php' );
		$this->assertSame( array(), $this->infer( 'acme', $plugin, array( 'child' => $theme ) ) );
	}

	public function test_cache_is_dropped_when_the_plugin_changes() {
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'        => '<?php // Plugin 1.0.',
				'templates/a.php' => $this->template( 'a' ),
			)
		);
		$theme  = $this->tree(
			'theme',
			array(
				'acme/a.php' => '<?php // Theme.',
				'acme/b.php' => '<?php // Theme.',
			)
		);
		$themes = array( 'child' => $theme );
		$this->assertSame( array( 'acme/a.php' ), array_keys( $this->paths( $this->infer( 'acme', $plugin, $themes ) ) ) );

		// A file added deep in the plugin, nothing else touched: the cached matches are served.
		file_put_contents( $plugin . '/templates/b.php', $this->template( 'b' ) );
		clearstatcache();
		$this->assertSame( array( 'acme/a.php' ), array_keys( $this->paths( $this->infer( 'acme', $plugin, $themes ) ) ) );

		// An update rewrites the main file: matched again.
		touch( $plugin . '/acme.php', time() + 5 );
		clearstatcache();
		$this->assertSame( array( 'acme/a.php', 'acme/b.php' ), array_keys( $this->paths( $this->infer( 'acme', $plugin, $themes ) ) ) );
	}

	public function test_theme_is_walked_again_only_when_a_directory_changes() {
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'            => '<?php // Plugin.',
				'templates/part.php'  => $this->template( 'part' ),
				'templates/promo.php' => $this->template( 'promo' ),
			)
		);
		$theme  = $this->tree(
			'theme',
			array(
				'acme/part.php' => '<?php // Theme.',
				'promo.php'     => "<?php\n// The theme's own promo.\n",
			)
		);
		$themes = array( 'child' => $theme );
		$this->assertSame( array( 'acme/part.php' ), array_keys( $this->paths( $this->infer( 'acme', $plugin, $themes ) ) ) );

		// Edited in place (same directory times): the copy at the root is not noticed yet.
		$times = array( filemtime( $theme ), filemtime( $theme . '/acme' ) );
		file_put_contents( $theme . '/promo.php', $this->template( 'promo' ) );
		touch( $theme, $times[0] );
		touch( $theme . '/acme', $times[1] );
		clearstatcache();
		$this->assertSame( array( 'acme/part.php' ), array_keys( $this->paths( $this->infer( 'acme', $plugin, $themes ) ) ) );

		// A directory changed (file added, removed or renamed): walked again.
		touch( $theme, time() + 5 );
		clearstatcache();
		$this->assertSame( array( 'acme/part.php', 'promo.php' ), array_keys( $this->paths( $this->infer( 'acme', $plugin, $themes ) ) ) );

		// A removed directory is a change too.
		unlink( $theme . '/acme/part.php' );
		rmdir( $theme . '/acme' );
		clearstatcache();
		$this->assertSame( array( 'promo.php' ), array_keys( $this->paths( $this->infer( 'acme', $plugin, $themes ) ) ) );
	}

	public function test_cached_paths_that_leave_the_plugin_or_the_theme_are_not_used() {
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'           => '<?php // Plugin.',
				'templates/part.php' => $this->template( 'part' ),
			)
		);
		$theme  = $this->tree( 'theme', array( 'acme/part.php' => '<?php // Theme.' ) );
		file_put_contents( $this->root . '/secret.php', '<?php // Outside.' );
		if ( function_exists( 'symlink' ) ) {
			symlink( $this->root . '/secret.php', $plugin . '/linked.php' );
		}
		$themes = array( 'child' => $theme );
		$this->infer( 'acme', $plugin, $themes );

		foreach ( $GLOBALS['monomi_test_transients'] as $key => $value ) {
			if ( 0 === strpos( $key, Template_Inferrer::THEME_PREFIX ) ) {
				continue;
			}
			$GLOBALS['monomi_test_transients'][ $key ] = array(
				array( 'child', 'acme/part.php', 'templates/part.php' ),
				array( 'child', 'acme/part.php', '../secret.php' ),
				array( 'child', '../secret.php', 'templates/part.php' ),
				array( 'child', 'acme/../acme/part.php', 'templates/part.php' ),
				array( 'child', 'acme//part.php', 'templates/part.php' ),
				array( 'child', 'acme/part.php', 'templates/./part.php' ),
				array( 'child', 'acme/part.php', 'linked.php' ),
				array( 'child', 'acme', 'templates/part.php' ),
				array( 'other', 'acme/part.php', 'templates/part.php' ),
				array( 'child', 'acme/part.php' ),
				array( 'child', array( 'acme/part.php' ), 'templates/part.php' ),
				array( 'child', 'acme/part.php', 123 ),
				array(
					'role'   => 'child',
					'path'   => 'acme/part.php',
					'source' => 'templates/part.php',
				),
				'not a row',
			);
		}
		$this->assertSame( array( 'acme/part.php' => 'templates/part.php' ), $this->paths( $this->infer( 'acme', $plugin, $themes ) ) );
	}

	public function test_symlink_out_of_the_plugin_is_not_an_original() {
		if ( ! function_exists( 'symlink' ) ) {
			$this->markTestSkipped( 'No symlinks.' );
		}
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'           => '<?php // Plugin.',
				'templates/keep.php' => $this->template( 'keep' ),
			)
		);
		file_put_contents( $this->root . '/outside.php', $this->template( 'outside' ) );
		symlink( $this->root . '/outside.php', $plugin . '/templates/linked.php' );
		$theme = $this->tree(
			'theme',
			array(
				// By the folder name and by the contents: neither makes the linked file an original.
				'acme/linked.php'  => '<?php // Theme.',
				'parts/linked.php' => $this->template( 'outside' ),
				'acme/keep.php'    => '<?php // Theme.',
			)
		);
		$this->assertSame(
			array( 'acme/keep.php' => 'templates/keep.php' ),
			$this->paths( $this->infer( 'acme', $plugin, array( 'child' => $theme ) ) )
		);
	}

	public function test_symlink_at_the_theme_root_is_not_matched_by_contents() {
		if ( ! function_exists( 'symlink' ) ) {
			$this->markTestSkipped( 'No symlinks.' );
		}
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'            => '<?php // Plugin.',
				'templates/promo.php' => $this->template( 'promo' ),
			)
		);
		$theme  = $this->tree( 'theme', array( 'style.css' => '' ) );
		file_put_contents( $this->root . '/outside.php', $this->template( 'promo' ) );
		symlink( $this->root . '/outside.php', $theme . '/promo.php' );
		$this->assertSame( array(), $this->infer( 'acme', $plugin, array( 'child' => $theme ) ) );
	}

	public function test_invalid_cached_theme_directories_are_walked_again() {
		$plugin = $this->tree(
			'acme',
			array(
				'acme.php'           => '<?php // Plugin.',
				'templates/part.php' => $this->template( 'part' ),
			)
		);
		$theme  = $this->tree( 'theme', array( 'acme/part.php' => '<?php // Theme.' ) );
		$themes = array( 'child' => $theme );
		$first  = $this->infer( 'acme', $plugin, $themes );
		$key    = Template_Inferrer::THEME_PREFIX . md5( $theme );
		$good   = $GLOBALS['monomi_test_transients'][ $key ];
		$this->assertSame( array( '', 'acme/' ), array_keys( $good ) );

		foreach ( array( array( '../' => filemtime( $this->root ) ), array( '' => (string) $good[''] ), array( '' => true ), 'text', array() ) as $bad ) {
			$GLOBALS['monomi_test_transients'][ $key ] = $bad;
			$this->assertSame( $first, $this->infer( 'acme', $plugin, $themes ) );
			$this->assertSame( $good, $GLOBALS['monomi_test_transients'][ $key ], 'Written again from the disk.' );
		}
	}

	public function test_content_comparisons_for_one_plugin_are_limited() {
		$build = function ( $name, $decoys ) {
			$files = array(
				'acme.php'    => '<?php // Plugin.',
				'zz/item.php' => $this->template( 'item' ),
			);
			for ( $i = 0; $i < $decoys; $i++ ) {
				$files[ sprintf( 'd%05d/item.php', $i ) ] = "<?php // Decoy {$i}.";
			}
			return $this->tree( $name, $files );
		};
		$theme = $this->tree( 'theme', array( 'parts/item.php' => $this->template( 'item' ) ) );

		$few = $build( 'few', 50 );
		$this->assertSame( array( 'parts/item.php' => 'zz/item.php' ), $this->paths( $this->infer( 'few', $few, array( 'child' => $theme ) ) ) );

		$many = $build( 'many', Template_Inferrer::MAX_COMPARISONS );
		$this->assertSame( array(), $this->infer( 'many', $many, array( 'child' => $theme ) ), 'Gives up rather than read without limit.' );
	}

	public function test_checker_judges_inferred_overrides_without_version_by_checksum() {
		// The theme folder is the main file's name, not the slug (the generic rule finds nothing).
		$plugin = $this->tree(
			'acme-widgets',
			array(
				'acme.php'           => '<?php // Plugin.',
				'templates/part.php' => "<?php\n// No version tag.\necho 'part';\n",
			)
		);
		$theme  = $this->tree( 'theme', array( 'acme/part.php' => "<?php\n/**\n * @version 9.9.9\n */\necho 'theme part';\n" ) );
		$fetcher = new class() extends Remote_Fetcher {
			public function checksums( $slug, $version ) {
				return array(
					'source' => 'https://plugins.svn.wordpress.org/acme-widgets/tags/2.0.0/',
					'files'  => array( 'templates/part.php' => hash( 'sha256', 'rewritten' ) ),
				);
			}
		};
		$checker = new Template_Checker( $fetcher );
		$items   = $checker->scan( 'acme-widgets', $plugin, array( 'child' => $theme ) );
		$this->assertCount( 1, $items );
		$this->assertTrue( $items[0]['inferred'] );
		$this->assertFalse( $items[0]['versioned'] );
		$this->assertSame( '', $items[0]['override_version'], 'The theme\'s tag is not read when the original has none.' );
		$this->assertSame( Template_Checker::UNVERSIONED, $items[0]['status'] );

		$checker->resolve_new( 'acme-widgets', '2.0.0', $items, 0, 0 );
		$this->assertSame( Template_Checker::SOURCE_CHANGED, $items[0]['status'] );
	}
}
