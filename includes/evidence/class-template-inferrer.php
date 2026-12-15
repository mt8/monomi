<?php
/**
 * Template inferrer: finds theme files that are copies of a plugin's templates when no
 * layout is known for the plugin, by matching the theme's files against the plugin's.
 *
 * A theme file `{theme_dir}/{tail}` matches a plugin file `{source_dir}/{tail}` (same
 * trailing path segments). The match is kept only with other evidence:
 *
 * - the theme's top directory is named after the plugin: its slug, its directory or a PHP
 *   file at its root (e.g. `algolia/` for wp-search-with-algolia's `algolia.php`); or a
 *   word of the slug when at least two trailing segments match, or
 * - the contents match (same header docblock, or most lines shared).
 *
 * Files at the theme's root (where some plugins also look) need the contents to match.
 *
 * Files are only read (never included). Nothing is written to disk. The matches are kept
 * in a transient until the plugin (its directory or root PHP files) or the theme's files change.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Evidence;

defined( 'ABSPATH' ) || exit;

/**
 * Infers template overrides.
 */
class Template_Inferrer {

	/**
	 * Directories never looked into (plugin or theme).
	 */
	const SKIP_DIRS = array( 'vendor', 'vendor_prefixed', 'vendor-prefixed', 'node_modules', 'bower_components', 'tests', 'test', 'languages', 'lang' );

	/**
	 * Most files looked at in a plugin or theme.
	 */
	const MAX_FILES = 5000;

	/**
	 * Bytes read to compare contents.
	 */
	const CONTENT_BYTES = 65536;

	/**
	 * Share of lines two files must have in common to match by contents.
	 */
	const MIN_LINE_SHARE = 0.6;

	/**
	 * Fewest shared lines for a match by contents.
	 */
	const MIN_SHARED_LINES = 5;

	/**
	 * Fewest docblock lines (other than `@version`) for a match by the docblock.
	 */
	const MIN_DOCBLOCK_LINES = 2;

	/**
	 * Words of a slug that do not name the plugin.
	 */
	const STOP_WORDS = array( 'wp', 'wordpress', 'plugin', 'plugins', 'for', 'with', 'and', 'the', 'by', 'of', 'to', 'on', 'in', 'lite', 'pro', 'free', 'premium', 'addon', 'addons', 'add', 'extension', 'extensions', 'integration', 'woocommerce', 'woo', 'wc', 'block', 'blocks', 'theme', 'themes', 'template', 'templates', 'index', 'uninstall', 'functions', 'main', 'init', 'load', 'loader' );

	/**
	 * Theme files never matched by contents at the theme's root (theme template hierarchy and theme files).
	 */
	const ROOT_RESERVED = array( 'index', 'functions', 'header', 'footer', 'sidebar', 'comments', 'searchform', 'style' );

	/**
	 * Transient prefix for matches.
	 */
	const CACHE_PREFIX = 'monomi_tpli_';

	/**
	 * Lifetime of cached matches (they are also dropped when the plugin or the theme changes).
	 */
	const CACHE_TTL = DAY_IN_SECONDS;

	/**
	 * Bumped when the matching rules change, to drop older cached matches.
	 */
	const RULES_VERSION = 1;

	/**
	 * Theme file lists, keyed by directory (one scan per request).
	 *
	 * @var array<string, string[]>
	 */
	private $theme_files = array();

	/**
	 * Theme signatures, keyed by directory (one per request).
	 *
	 * @var array<string, string>
	 */
	private $theme_signatures = array();

	/**
	 * Finds theme copies of a plugin's templates.
	 *
	 * @param string                $slug       Plugin slug.
	 * @param string                $plugin_dir Absolute plugin directory (real path, no trailing slash).
	 * @param array<string, string> $themes     Role => real theme directory, child first.
	 * @param string[]              $skip       Theme paths already found (relative to the theme).
	 * @return array[] Matches: `role`, `file` (absolute), `path` (relative to the theme),
	 *                 `source` (relative to the plugin), `source_file` (absolute).
	 */
	public function infer( $slug, $plugin_dir, array $themes, array $skip = array() ) {
		$key    = $this->cache_key( $slug, $plugin_dir, $themes, $skip );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $this->restore( $cached, $plugin_dir, $themes );
		}
		$out  = $this->match( $slug, $plugin_dir, $themes, $skip );
		$keep = array();
		foreach ( $out as $match ) {
			$keep[] = array( $match['role'], $match['path'], $match['source'] );
		}
		set_transient( $key, $keep, self::CACHE_TTL );
		return $out;
	}

	/**
	 * Matches from the cache, checked again against the disk.
	 *
	 * @param array                 $cached     Rows of [role, path, source].
	 * @param string                $plugin_dir Plugin directory.
	 * @param array<string, string> $themes     Role => theme directory.
	 * @return array[]
	 */
	private function restore( array $cached, $plugin_dir, array $themes ) {
		$out = array();
		foreach ( $cached as $row ) {
			if ( ! is_array( $row ) || 3 !== count( $row ) || ! isset( $themes[ $row[0] ] ) ) {
				continue;
			}
			list( $role, $path, $source ) = array_map( 'strval', $row );
			$dir                          = $themes[ $role ];
			$real                         = realpath( $dir . '/' . $path );
			$orig                         = $plugin_dir . '/' . $source;
			if ( ! $real || 0 !== strpos( $real, $dir . DIRECTORY_SEPARATOR ) || ! is_file( $orig ) ) {
				continue;
			}
			$out[] = array(
				'role'        => $role,
				'file'        => $real,
				'path'        => $path,
				'source'      => $source,
				'source_file' => $orig,
			);
		}
		return $out;
	}

	/**
	 * Cache key: the plugin (directory and root PHP files' times), the theme files (paths
	 * and times), the paths already found and the rules.
	 *
	 * @param string                $slug       Plugin slug.
	 * @param string                $plugin_dir Plugin directory.
	 * @param array<string, string> $themes     Role => theme directory.
	 * @param string[]              $skip       Theme paths already found.
	 * @return string
	 */
	private function cache_key( $slug, $plugin_dir, array $themes, array $skip ) {
		$parts = array( self::RULES_VERSION, $slug, $plugin_dir, (int) @filemtime( $plugin_dir ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing directory gives 0.
		foreach ( (array) glob( $plugin_dir . '/*.php' ) as $file ) {
			$parts[] = basename( $file ) . ':' . (int) @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file removed meanwhile gives 0.
		}
		foreach ( $themes as $role => $dir ) {
			$parts[] = $role . ':' . $dir . ':' . $this->theme_signature( $dir );
		}
		$parts[] = implode( ',', $skip );
		return self::CACHE_PREFIX . md5( implode( '|', $parts ) );
	}

	/**
	 * Signature of a theme's template files (paths and modification times).
	 *
	 * @param string $dir Theme directory.
	 * @return string
	 */
	private function theme_signature( $dir ) {
		if ( ! isset( $this->theme_signatures[ $dir ] ) ) {
			$parts = array();
			foreach ( $this->theme_files( $dir ) as $path ) {
				$parts[] = $path . ':' . (int) @filemtime( $dir . '/' . $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file removed meanwhile gives 0.
			}
			$this->theme_signatures[ $dir ] = md5( implode( "\n", $parts ) );
		}
		return $this->theme_signatures[ $dir ];
	}

	/**
	 * Matches the theme's files against the plugin's.
	 *
	 * @param string                $slug       Plugin slug.
	 * @param string                $plugin_dir Plugin directory.
	 * @param array<string, string> $themes     Role => theme directory.
	 * @param string[]              $skip       Theme paths already found.
	 * @return array[] See infer().
	 */
	private function match( $slug, $plugin_dir, array $themes, array $skip ) {
		$index = $this->plugin_index( $plugin_dir );
		if ( ! $index ) {
			return array();
		}
		$names = self::names( $slug, $plugin_dir );
		$skip  = array_flip( $skip );
		$seen  = array();
		$out   = array();
		foreach ( $themes as $role => $dir ) {
			foreach ( $this->theme_files( $dir ) as $path ) {
				// Child first: the parent's copy of a path the child has is not used.
				if ( isset( $skip[ $path ] ) || isset( $seen[ $path ] ) ) {
					continue;
				}
				$base = basename( $path );
				if ( ! isset( $index[ $base ] ) ) {
					continue;
				}
				$file  = $dir . '/' . $path;
				$match = $this->best_match( $path, $file, $index[ $base ], $plugin_dir, $names );
				if ( ! $match ) {
					continue;
				}
				$real = realpath( $file );
				if ( ! $real || 0 !== strpos( $real, $dir . DIRECTORY_SEPARATOR ) ) {
					continue;
				}
				$seen[ $path ] = true;
				$out[]         = array(
					'role'        => $role,
					'file'        => $real,
					'path'        => $path,
					'source'      => $match,
					'source_file' => $plugin_dir . '/' . $match,
				);
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $a['path'], $b['path'] );
			}
		);
		return $out;
	}

	/**
	 * Names a theme directory for the plugin may have (lowercase), each `true` when it
	 * names the plugin alone (slug, directory, root PHP file) and `false` for a word of the slug.
	 *
	 * @param string $slug       Plugin slug.
	 * @param string $plugin_dir Plugin directory.
	 * @return array<string, bool>
	 */
	public static function names( $slug, $plugin_dir ) {
		$names = array();
		$add   = static function ( $name, $strong ) use ( &$names ) {
			$name = strtolower( str_replace( '_', '-', (string) $name ) );
			if ( strlen( $name ) >= 3 && ! in_array( $name, self::STOP_WORDS, true ) ) {
				$names[ $name ] = $strong || ! empty( $names[ $name ] );
			}
		};
		foreach ( preg_split( '/[-_]+/', strtolower( (string) $slug ) ) as $word ) {
			$add( $word, false );
		}
		$add( $slug, true );
		$add( basename( (string) $plugin_dir ), true );
		foreach ( (array) glob( $plugin_dir . '/*.php' ) as $file ) {
			$add( basename( $file, '.php' ), true );
		}
		return $names;
	}

	/**
	 * Whether the theme's top directory is named after the plugin (where locate_template()
	 * overrides live; a folder deeper in the theme is usually the theme's own code).
	 *
	 * @param string[]            $prefix Theme directory segments.
	 * @param array<string, bool> $names  Plugin names.
	 * @param int                 $tail   Trailing segments matched.
	 * @return bool
	 */
	private static function named( array $prefix, array $names, $tail ) {
		if ( ! $prefix ) {
			return false;
		}
		$top = strtolower( str_replace( '_', '-', $prefix[0] ) );
		return isset( $names[ $top ] ) && ( $names[ $top ] || $tail >= 2 );
	}

	/**
	 * The plugin file this theme file copies, if the evidence is enough.
	 *
	 * @param string              $path       Theme path.
	 * @param string              $file       Theme file.
	 * @param string[]            $candidates Plugin paths with the same file name.
	 * @param string              $plugin_dir Plugin directory.
	 * @param array<string, bool> $names      Plugin names.
	 * @return string|null Plugin path.
	 */
	private function best_match( $path, $file, array $candidates, $plugin_dir, array $names ) {
		$theme_segments = explode( '/', $path );
		$best           = null;
		$best_score     = 0;
		$theme_body     = null;
		foreach ( $candidates as $candidate ) {
			$tail          = self::common_tail( $theme_segments, explode( '/', $candidate ) );
			$theme_prefix  = array_slice( $theme_segments, 0, count( $theme_segments ) - $tail );
			$named         = self::named( $theme_prefix, $names, $tail );
			$score         = $tail * 2 + ( $named ? 1 : 0 );
			$needs_content = ! $named;
			if ( ! $theme_prefix && in_array( strtolower( pathinfo( $path, PATHINFO_FILENAME ) ), self::ROOT_RESERVED, true ) ) {
				continue;
			}
			if ( $score <= $best_score ) {
				continue;
			}
			if ( $needs_content ) {
				if ( null === $theme_body ) {
					$theme_body = self::read( $file );
				}
				if ( ! self::same_contents( $theme_body, self::read( $plugin_dir . '/' . $candidate ) ) ) {
					continue;
				}
			}
			$best       = $candidate;
			$best_score = $score;
		}
		return $best;
	}

	/**
	 * Number of trailing path segments two paths share.
	 *
	 * @param string[] $a Segments.
	 * @param string[] $b Segments.
	 * @return int
	 */
	private static function common_tail( array $a, array $b ) {
		$n = 0;
		for ( $i = count( $a ) - 1, $j = count( $b ) - 1; $i >= 0 && $j >= 0 && $a[ $i ] === $b[ $j ]; $i--, $j-- ) {
			++$n;
		}
		return $n;
	}

	/**
	 * Whether two files' contents show one is a copy of the other: the same header
	 * docblock (other than `@version`) or most lines in common.
	 *
	 * @param string $a Contents.
	 * @param string $b Contents.
	 * @return bool
	 */
	public static function same_contents( $a, $b ) {
		if ( '' === $a || '' === $b ) {
			return false;
		}
		$doc_a = self::docblock( $a );
		if ( count( $doc_a ) >= self::MIN_DOCBLOCK_LINES && self::docblock( $b ) === $doc_a ) {
			return true;
		}
		$lines_a = self::lines( $a );
		$lines_b = self::lines( $b );
		if ( ! $lines_a || ! $lines_b ) {
			return false;
		}
		$shared = count( array_intersect_key( $lines_a, $lines_b ) );
		return $shared >= self::MIN_SHARED_LINES && $shared / min( count( $lines_a ), count( $lines_b ) ) >= self::MIN_LINE_SHARE;
	}

	/**
	 * Lines of the first docblock, without `@version` (the line a copy changes).
	 *
	 * @param string $body Contents.
	 * @return string[]
	 */
	private static function docblock( $body ) {
		if ( ! preg_match( '#/\*\*(.*?)\*/#s', $body, $m ) ) {
			return array();
		}
		$out = array();
		foreach ( preg_split( '/\R/', $m[1] ) as $line ) {
			$line = trim( $line, " \t*" );
			if ( '' === $line || preg_match( '/^@version\b/i', $line ) ) {
				continue;
			}
			$out[] = preg_replace( '/\s+/', ' ', $line );
		}
		return $out;
	}

	/**
	 * Distinct meaningful lines (trimmed, at least 4 characters).
	 *
	 * @param string $body Contents.
	 * @return array<string, true>
	 */
	private static function lines( $body ) {
		$out = array();
		foreach ( preg_split( '/\R/', $body ) as $line ) {
			$line = trim( $line );
			if ( strlen( $line ) >= 4 ) {
				$out[ $line ] = true;
			}
		}
		return $out;
	}

	/**
	 * First bytes of a file.
	 *
	 * @param string $file File.
	 * @return string
	 */
	private static function read( $file ) {
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return '';
		}
		// Reads a local template as text (never included).
		$data = file_get_contents( $file, false, null, 0, self::CONTENT_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, read only.
		return false === $data ? '' : $data;
	}

	/**
	 * Plugin template files below the root, keyed by file name.
	 *
	 * @param string $dir Plugin directory.
	 * @return array<string, string[]>
	 */
	private function plugin_index( $dir ) {
		$index = array();
		foreach ( self::list_files( $dir ) as $path ) {
			if ( false === strpos( $path, '/' ) ) {
				continue; // Files at the plugin's root are its code, not templates.
			}
			$index[ basename( $path ) ][] = $path;
		}
		return $index;
	}

	/**
	 * Theme template files (cached per directory).
	 *
	 * @param string $dir Theme directory.
	 * @return string[]
	 */
	private function theme_files( $dir ) {
		if ( ! isset( $this->theme_files[ $dir ] ) ) {
			$this->theme_files[ $dir ] = self::list_files( $dir );
		}
		return $this->theme_files[ $dir ];
	}

	/**
	 * Template files under a directory, relative to it, skipping hidden and dependency directories.
	 *
	 * Entries are told apart by name first, so that files of other kinds (scripts, styles,
	 * images) are skipped without a stat.
	 *
	 * @param string $dir Directory.
	 * @return string[]
	 */
	private static function list_files( $dir ) {
		$out  = array();
		$root = realpath( $dir );
		if ( ! $root || ! is_dir( $root ) ) {
			return $out;
		}
		$exts  = array_flip( Template_Checker::EXTENSIONS );
		$skip  = array_flip( self::SKIP_DIRS );
		$stack = array( '' );
		$found = 0;
		while ( $stack && $found < self::MAX_FILES ) {
			$relative = array_pop( $stack );
			$handle   = @opendir( $root . '/' . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable directories are skipped.
			if ( ! $handle ) {
				continue;
			}
			// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- readdir loop.
			while ( false !== ( $name = readdir( $handle ) ) ) {
				if ( '' === $name || '.' === $name[0] ) {
					continue;
				}
				$path = $relative . $name;
				$dot  = strrpos( $name, '.' );
				$ext  = false === $dot ? '' : strtolower( substr( $name, $dot + 1 ) );
				if ( isset( $exts[ $ext ] ) ) {
					if ( is_file( $root . '/' . $path ) ) {
						$out[] = $path;
						++$found;
					}
				} elseif ( ! isset( $skip[ strtolower( $name ) ] ) && is_dir( $root . '/' . $path ) && ! is_link( $root . '/' . $path ) ) {
					$stack[] = $path . '/';
				}
			}
			closedir( $handle );
		}
		$out = array_slice( $out, 0, self::MAX_FILES );
		sort( $out );
		return $out;
	}
}
