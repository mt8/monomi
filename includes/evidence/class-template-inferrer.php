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
 * Files are only read (never included). Nothing is written to disk.
 *
 * Walking a large plugin is slow, so the matches are kept in a transient until the plugin
 * (its directory or root PHP files) or the theme changes. The theme is not walked on each
 * request either: its directories' modification times are kept, and it is walked again
 * only when one of them changes (a file added, removed or renamed). A file edited in place
 * is not noticed until the cache expires; that only matters for matches by contents.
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
	 * Extensions of files that are neither templates nor directories: entries with these
	 * names are skipped without asking the disk what they are.
	 */
	const OTHER_EXTENSIONS = array( 'js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx', 'map', 'css', 'scss', 'sass', 'less', 'json', 'xml', 'yml', 'yaml', 'neon', 'lock', 'dist', 'txt', 'md', 'pot', 'po', 'mo', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'avif', 'ico', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp3', 'mp4', 'webm', 'pdf', 'zip', 'csv', 'sql', 'sh', 'inc', 'phtml', 'log' );

	/**
	 * Most files looked at in a plugin or theme.
	 */
	const MAX_FILES = 5000;

	/**
	 * Most directories walked in a plugin or theme.
	 */
	const MAX_DIRS = 5000;

	/**
	 * Most pairs of files whose contents are compared for one plugin.
	 */
	const MAX_COMPARISONS = 2000;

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
	 * Transient prefix for a theme's directories (under CACHE_PREFIX, so both are deleted together).
	 */
	const THEME_PREFIX = 'monomi_tpli_t_';

	/**
	 * Lifetime of cached matches (they are also dropped when the plugin or the theme changes).
	 */
	const CACHE_TTL = WEEK_IN_SECONDS;

	/**
	 * Most files whose parsed contents are kept in memory.
	 */
	const MAX_PARSED = 300;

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
	 * Modification times of the theme's directories, keyed by theme directory, then by relative path.
	 *
	 * @var array<string, array<string, int>>
	 */
	private $theme_dirs = array();

	/**
	 * Parsed contents (docblock and line hashes), keyed by file; emptied after each plugin.
	 *
	 * @var array<string, array{doc: string, doc_lines: int, lines: array<int, true>}>
	 */
	private $parsed = array();

	/**
	 * Content comparisons left for the plugin being matched.
	 *
	 * @var int
	 */
	private $comparisons = 0;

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
			if ( ! is_array( $row ) || array( 0, 1, 2 ) !== array_keys( $row ) || ! is_string( $row[0] ) || ! isset( $themes[ $row[0] ] ) ) {
				continue;
			}
			if ( ! is_string( $row[0] ) || ! is_string( $row[1] ) || ! is_string( $row[2] ) ) {
				continue;
			}
			list( $role, $path, $source ) = $row;
			// The cache is data: a path that leaves the plugin or the theme is not used.
			$real = self::inside( $themes[ $role ], $path );
			$orig = self::inside( $plugin_dir, $source );
			if ( null === $real || null === $orig ) {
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
	 * The real path of a file, when the relative path is plain (no empty, "." or ".."
	 * segment) and the file resolves inside the directory (no symlink out of it).
	 *
	 * @param string $dir      Real directory.
	 * @param string $relative Path relative to it.
	 * @return string|null
	 */
	private static function inside( $dir, $relative ) {
		$relative = (string) $relative;
		if ( '' === $relative || false !== strpos( $relative, "\0" ) || false !== strpos( $relative, '\\' ) ) {
			return null;
		}
		foreach ( explode( '/', $relative ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return null;
			}
		}
		$real = realpath( $dir . '/' . $relative );
		if ( ! $real || 0 !== strpos( $real, $dir . DIRECTORY_SEPARATOR ) || ! is_file( $real ) ) {
			return null;
		}
		return $real;
	}

	/**
	 * Cache key: the plugin (directory and root PHP files' times), the theme (directories
	 * and their times), the paths already found and the rules.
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
	 * Signature of a theme: its directories and their modification times. The theme is
	 * walked only when a directory changed since the last walk.
	 *
	 * @param string $dir Theme directory.
	 * @return string
	 */
	private function theme_signature( $dir ) {
		if ( isset( $this->theme_signatures[ $dir ] ) ) {
			return $this->theme_signatures[ $dir ];
		}
		$key  = self::THEME_PREFIX . md5( $dir );
		$dirs = get_transient( $key );
		$same = is_array( $dirs ) && $dirs && count( $dirs ) <= self::MAX_DIRS;
		if ( $same ) {
			foreach ( $dirs as $relative => $time ) {
				// The cache is data: only directories of the theme are looked at.
				if ( ! is_int( $time ) || false !== strpos( '/' . $relative, '/..' ) || @filemtime( $dir . '/' . $relative ) !== $time ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a removed directory is a change.
					$same = false;
					break;
				}
			}
		}
		if ( ! $same ) {
			$this->theme_files( $dir );
			$dirs = $this->theme_dirs[ $dir ];
			set_transient( $key, $dirs, self::CACHE_TTL );
		}
		$this->theme_signatures[ $dir ] = md5( (string) wp_json_encode( $dirs ) );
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
		$names             = self::names( $slug, $plugin_dir );
		$skip              = array_flip( $skip );
		$seen              = array();
		$out               = array();
		$this->comparisons = self::MAX_COMPARISONS;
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
				// Before anything is read: the file must be inside the theme (no symlink out of it).
				$real = self::inside( $dir, $path );
				if ( null === $real ) {
					continue;
				}
				$match = $this->best_match( $path, $real, $index[ $base ], $plugin_dir, $names );
				if ( ! $match ) {
					continue;
				}
				$seen[ $path ] = true;
				$out[]         = array(
					'role'        => $role,
					'file'        => $real,
					'path'        => $path,
					'source'      => $match[0],
					'source_file' => $match[1],
				);
			}
		}
		$this->parsed = array();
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
	 * @param string              $file       Theme file (real path).
	 * @param string[]            $candidates Plugin paths with the same file name.
	 * @param string              $plugin_dir Plugin directory.
	 * @param array<string, bool> $names      Plugin names.
	 * @return array{0: string, 1: string}|null Plugin path (relative, then real).
	 */
	private function best_match( $path, $file, array $candidates, $plugin_dir, array $names ) {
		$theme_segments = explode( '/', $path );
		$best           = null;
		$best_score     = 0;
		$theme_parsed   = null;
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
			if ( $needs_content && $this->comparisons <= 0 ) {
				continue;
			}
			// The original must be inside the plugin (no symlink out of it).
			$original = self::inside( $plugin_dir, $candidate );
			if ( null === $original ) {
				continue;
			}
			if ( $needs_content ) {
				--$this->comparisons;
				if ( null === $theme_parsed ) {
					$theme_parsed = $this->parsed( $file );
				}
				if ( ! self::similar( $theme_parsed, $this->parsed( $original ) ) ) {
					continue;
				}
			}
			$best       = array( $candidate, $original );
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
		return self::similar( self::parse( (string) $a ), self::parse( (string) $b ) );
	}

	/**
	 * Parsed contents of a file, read once.
	 *
	 * @param string $file File.
	 * @return array{doc: string, doc_lines: int, lines: array<int, true>}
	 */
	private function parsed( $file ) {
		if ( ! isset( $this->parsed[ $file ] ) ) {
			if ( count( $this->parsed ) >= self::MAX_PARSED ) {
				$this->parsed = array();
			}
			$this->parsed[ $file ] = self::parse( self::read( $file ) );
		}
		return $this->parsed[ $file ];
	}

	/**
	 * Docblock and lines of some contents, as hashes (small enough to keep many files).
	 *
	 * @param string $body Contents.
	 * @return array{doc: string, doc_lines: int, lines: array<int, true>}
	 */
	private static function parse( $body ) {
		$doc   = self::docblock( $body );
		$lines = array();
		foreach ( self::lines( $body ) as $line => $unused ) {
			$lines[ crc32( (string) $line ) ] = true;
		}
		return array(
			'doc'       => md5( implode( "\n", $doc ) ),
			'doc_lines' => count( $doc ),
			'lines'     => $lines,
		);
	}

	/**
	 * Whether two parsed files are copies of each other (see same_contents()).
	 *
	 * @param array $a Parsed contents.
	 * @param array $b Parsed contents.
	 * @return bool
	 */
	private static function similar( array $a, array $b ) {
		if ( ! $a['lines'] || ! $b['lines'] ) {
			return false;
		}
		if ( $a['doc_lines'] >= self::MIN_DOCBLOCK_LINES && $a['doc'] === $b['doc'] ) {
			return true;
		}
		$shared = count( array_intersect_key( $a['lines'], $b['lines'] ) );
		return $shared >= self::MIN_SHARED_LINES && $shared / min( count( $a['lines'] ), count( $b['lines'] ) ) >= self::MIN_LINE_SHARE;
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
			$dirs                      = array();
			$this->theme_files[ $dir ] = self::list_files( $dir, $dirs );
			$this->theme_dirs[ $dir ]  = $dirs;
		}
		return $this->theme_files[ $dir ];
	}

	/**
	 * Template files under a directory, relative to it, skipping hidden and dependency directories.
	 *
	 * Entries are told apart by name: templates and files of other kinds (scripts, styles,
	 * images) cost no stat, only names that may be directories do.
	 *
	 * @param string                  $dir  Directory.
	 * @param array<string, int>|null $dirs Filled with the modification time of each directory
	 *                                      walked (relative path, '' for the root) when an array is passed.
	 * @return string[]
	 */
	private static function list_files( $dir, &$dirs = null ) {
		$out  = array();
		$root = realpath( $dir );
		if ( ! $root || ! is_dir( $root ) ) {
			return $out;
		}
		$exts  = array_flip( Template_Checker::EXTENSIONS );
		$other = array_flip( self::OTHER_EXTENSIONS );
		$skip  = array_flip( self::SKIP_DIRS );
		$stack = array( '' );
		$found = 0;
		$seen  = 0;
		while ( $stack && $found < self::MAX_FILES && $seen < self::MAX_DIRS ) {
			$relative = array_pop( $stack );
			++$seen;
			$handle = @opendir( $root . '/' . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable directories are skipped.
			if ( ! $handle ) {
				continue;
			}
			if ( is_array( $dirs ) ) {
				$dirs[ $relative ] = @filemtime( $root . '/' . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false when removed meanwhile.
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
					// Taken for a file by its name; callers check a file again before they use it.
					$out[] = $path;
					++$found;
				} elseif ( ! isset( $other[ $ext ] ) && ! isset( $skip[ strtolower( $name ) ] ) && is_dir( $root . '/' . $path ) && ! is_link( $root . '/' . $path ) ) {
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
