<?php
/**
 * Integration: code diff and usages as evidence (fixture library 1.0.0 → 2.0.0, a theme and
 * an add-on that use what 2.0.0 removes; wordpress.org is mocked).
 *
 * @package MT8\Monomi
 */

use MT8\Monomi\Evidence\Job_Runner;
use MT8\Monomi\Evidence\Remote_Fetcher;
use MT8\Monomi\Plugin;

class CodeEvidenceTest extends WP_UnitTestCase {

	const SLUG  = 'monomi-fixture-lib';
	const FILE  = 'monomi-fixture-lib/monomi-fixture-lib.php';
	const ADDON = 'monomi-fixture-addon/monomi-fixture-addon.php';

	private $client;
	private $requests = array();
	private $fixtures;
	private $plugin_dir;
	private $addon_dir;
	private $theme_dirs;
	private $zip;
	private $on_wporg = true;
	private $tamper   = false;

	public function set_up() {
		parent::set_up();
		$this->fixtures   = dirname( __DIR__, 2 ) . '/fixtures';
		$this->plugin_dir = WP_PLUGIN_DIR . '/' . self::SLUG;
		$this->addon_dir  = WP_PLUGIN_DIR . '/monomi-fixture-addon';
		self::copy_dir( $this->fixtures . '/plugins/' . self::SLUG, $this->plugin_dir );
		self::copy_dir( $this->fixtures . '/plugins/monomi-fixture-addon', $this->addon_dir );
		wp_clean_plugins_cache( false );
		update_option( 'active_plugins', array( self::FILE, self::ADDON ) );

		$this->theme_dirs = $GLOBALS['wp_theme_directories'];
		register_theme_directory( $this->fixtures . '/themes' );
		search_theme_directories( true );
		switch_theme( 'monomi-fixture-consumer' );
		$this->assertSame( 'monomi-fixture-consumer', get_stylesheet() );

		$this->zip = $this->build_zip( $this->fixtures . '/packages/monomi-fixture-lib-2.0.0', false );

		$this->client           = new Monomi_Fake_Client();
		$this->client->response = wp_json_encode(
			array(
				'breaking_changes'         => array(),
				'affected_areas'           => array( 'frontend_display' ),
				'conflicts_with_installed' => array(),
				'db_migration'             => false,
				'risk_adjustment'          => 0,
				'confidence'               => 'medium',
				'recommendation'           => 'Fix the theme first.',
				'summary'                  => 'Removed API.',
			)
		);
		$client = $this->client;
		add_filter(
			'monomi_ai_client',
			static function () use ( $client ) {
				return $client;
			}
		);
		Plugin::reset();

		// The forum has its own tests (ForumEvidenceTest).
		$no_forum = static function ( $value ) {
			return array_merge( is_array( $value ) ? $value : array(), array( 'check_forum' => false ) );
		};
		add_filter( 'option_monomi_settings', $no_forum );
		add_filter( 'default_option_monomi_settings', $no_forum );

		add_filter( 'plugins_api', array( $this, 'plugins_api' ), 10, 3 );
		add_filter( 'pre_http_request', array( $this, 'http' ), 10, 3 );

		set_site_transient(
			'update_plugins',
			(object) array(
				'last_checked' => time(),
				'response'     => array(
					self::FILE => (object) array(
						'slug'        => self::SLUG,
						'plugin'      => self::FILE,
						'new_version' => '2.0.0',
						// Never used: URLs are built from slug and version.
						'package'     => 'https://evil.example/package.zip',
					),
				),
			)
		);
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'http' ), 10 );
		remove_filter( 'plugins_api', array( $this, 'plugins_api' ), 10 );
		delete_site_transient( 'update_plugins' );
		foreach ( array( 'monomi_scores', 'monomi_jobs', 'monomi_settings', 'monomi_code_diff' ) as $option ) {
			delete_option( $option );
		}
		update_option( 'active_plugins', array() );
		\MT8\Monomi\Store::delete_caches();
		wp_unschedule_hook( Job_Runner::CRON_HOOK );
		self::remove_dir( $this->plugin_dir );
		self::remove_dir( $this->addon_dir );
		if ( $this->zip && file_exists( $this->zip ) ) {
			unlink( $this->zip );
		}
		Remote_Fetcher::sweep_temp( 0 );
		wp_clean_plugins_cache( false );
		$GLOBALS['wp_theme_directories'] = $this->theme_dirs;
		search_theme_directories( true );
		Plugin::reset();
		parent::tear_down();
	}

	public function plugins_api( $result, $action, $args ) {
		if ( ! $this->on_wporg || self::SLUG !== $args->slug ) {
			return new WP_Error( 'plugins_api_failed', 'Not found' );
		}
		return (object) array(
			'slug'         => self::SLUG,
			'version'      => '2.0.0',
			'sections'     => array( 'changelog' => "= 2.0.0 =\n* Removed old API.\n\n= 1.0.0 =\n* First." ),
			'last_updated' => gmdate( 'Y-m-d g:ia', time() - 30 * DAY_IN_SECONDS ) . ' GMT',
			'versions'     => array(
				'1.0.0' => '',
				'2.0.0' => '',
			),
		);
	}

	public function http( $pre, $args, $url ) {
		$this->requests[] = $url;
		$base             = 'https://downloads.wordpress.org/';
		if ( $base . 'plugin-checksums/' . self::SLUG . '/2.0.0.json' === $url ) {
			return self::response( $this->checksums( $this->fixtures . '/packages/monomi-fixture-lib-2.0.0/' . self::SLUG, '2.0.0' ) );
		}
		if ( $base . 'plugin-checksums/' . self::SLUG . '/1.0.0.json' === $url ) {
			return self::response( $this->checksums( $this->fixtures . '/plugins/' . self::SLUG, '1.0.0' ) );
		}
		if ( $base . 'plugin/' . self::SLUG . '.2.0.0.zip' === $url ) {
			// Streamed requests write to $args['filename'] (pre_http_request skips that).
			$this->assertTrue( $args['stream'] );
			$this->assertStringStartsWith( 'monomi-pkg', basename( $args['filename'] ) );
			copy( $this->tamper ? $this->build_zip( $this->fixtures . '/packages/monomi-fixture-lib-2.0.0', true ) : $this->zip, $args['filename'] );
			return self::response( '' );
		}
		return self::response( '', 404 );
	}

	private static function response( $body, $code = 200 ) {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => 200 === $code ? 'OK' : 'Not Found',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function checksums( $dir, $version ) {
		$files = array();
		$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			$files[ substr( $file->getPathname(), strlen( $dir ) + 1 ) ] = array(
				'md5'    => md5_file( $file->getPathname() ),
				'sha256' => hash_file( 'sha256', $file->getPathname() ),
			);
		}
		return wp_json_encode(
			array(
				'plugin'  => self::SLUG,
				'version' => $version,
				'source'  => 'https://plugins.svn.wordpress.org/' . self::SLUG . '/tags/' . $version . '/',
				'files'   => $files,
			)
		);
	}

	private function build_zip( $root, $tamper ) {
		$file = get_temp_dir() . 'fixture-' . wp_generate_password( 6, false, false ) . '.zip';
		$zip  = new ZipArchive();
		$zip->open( $file, ZipArchive::CREATE );
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $entry ) {
			$name = substr( $entry->getPathname(), strlen( $root ) + 1 );
			$body = file_get_contents( $entry->getPathname() );
			if ( $tamper && false !== strpos( $name, 'functions.php' ) ) {
				$body .= "\n// tampered\n";
			}
			$zip->addFromString( $name, $body );
		}
		$zip->close();
		return $file;
	}

	private static function temp_files() {
		return glob( get_temp_dir() . 'monomi-*.tmp' );
	}

	private static function by( array $rows, $key ) {
		$out = array();
		foreach ( $rows as $row ) {
			$out[ $row[ $key ] ][] = $row;
		}
		return $out;
	}

	public function test_removed_code_used_by_theme_and_addon_is_found() {
		$result = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertSame( 'complete', $result['status'] );
		$code = $result['evidence']['code'];
		$this->assertSame( 'complete', $code['status'], isset( $code['reason'] ) ? $code['reason'] : '' );

		$items = self::by( $code['items'], 'name' );
		$this->assertSame( 'function_removed', $items['mfl_old_api'][0]['kind'] );
		$this->assertSame( 'includes/functions.php', $items['mfl_old_api'][0]['file'] );
		$this->assertSame( 'class_removed', $items['MFL_Cart'][0]['kind'] );
		$this->assertArrayNotHasKey( 'MFL_Cart::make', $items, 'Methods of a removed class are not listed again.' );
		$this->assertSame( 'hook_removed', $items['mfl_before'][0]['kind'] );
		$this->assertSame( 'shortcode_removed', $items['mfl_box'][0]['kind'] );
		$this->assertSame( 'block_removed', $items['mfl/box'][0]['kind'] );
		$this->assertSame( 'constant_removed', $items['MFL_LEGACY'][0]['kind'] );
		$this->assertSame( 'signature_tightened', $items['mfl_total'][0]['kind'] );
		$this->assertSame( 2, $items['mfl_total'][0]['required_new'] );
		$this->assertArrayNotHasKey( 'mfl_moved', $items, 'Moved to another file: not removed.' );
		$this->assertArrayNotHasKey( 'mfl_unchanged', $items );
		$this->assertArrayNotHasKey( 'mfl_kept', $items, 'Still fired.' );
		$this->assertArrayNotHasKey( 'mfl_render', $items );
		// 0.5.1: hooks the plugin stops firing but core or another plugin still fires are not removed.
		$this->assertArrayNotHasKey( 'the_title', $items );
		$this->assertArrayNotHasKey( 'mfl_shared', $items );
		$foreign = array_column( $code['foreign_hooks'], 'by', 'name' );
		$this->assertSame( 'core', $foreign['the_title'] );
		$this->assertSame( 'monomi-fixture-addon', $foreign['mfl_shared'] );
		$this->assertSame( 1, $code['counts']['hook_removed'] );

		$usages = self::by( $code['usages'], 'name' );
		$this->assertArrayNotHasKey( 'the_title', $usages );
		$this->assertArrayNotHasKey( 'mfl_shared', $usages );
		$this->assertSame( 'theme', $usages['mfl_old_api'][0]['component_type'] );
		$this->assertSame( 'monomi-fixture-consumer', $usages['mfl_old_api'][0]['component'] );
		$this->assertSame( 'functions.php', $usages['mfl_old_api'][0]['path'] );
		$this->assertSame( 4, $usages['mfl_old_api'][0]['line'] );
		$this->assertFalse( $usages['mfl_old_api'][0]['guarded'] );
		$this->assertSame( 5, $usages['MFL_Cart'][0]['line'] );
		$this->assertCount( 1, $usages['MFL_Cart'], 'MFL_Cart::class is only a name.' );
		$this->assertTrue( $usages['mfl_guarded'][0]['guarded'] );
		$this->assertSame( 'hook', $usages['mfl_before'][0]['usage'] );
		$this->assertCount( 1, $usages['mfl_total'], 'The call with two arguments is fine.' );
		$this->assertSame( 10, $usages['mfl_total'][0]['line'] );
		$this->assertSame( 'templates/index.html', $usages['mfl/box'][0]['path'] );
		$this->assertSame( 3, $usages['mfl/box'][0]['line'] );
		// The add-on (Requires Plugins) uses a removed function as a callback and a removed constant.
		$this->assertSame( 'monomi-fixture-addon', $usages['mfl_callback'][0]['component'] );
		$this->assertSame( 'callback', $usages['mfl_callback'][0]['usage'] );
		$this->assertSame( 'constant', $usages['MFL_LEGACY'][0]['usage'] );
		$this->assertSame( 'plugin', $usages['MFL_LEGACY'][0]['component_type'] );

		$this->assertSame( 4, $code['signals']['removed_used'] ); // mfl_old_api, MFL_Cart, mfl_callback, MFL_LEGACY.
		$this->assertSame( 1, $code['signals']['removed_used_guarded'] );
		$this->assertSame( 1, $code['signals']['signature_used'] );
		$this->assertSame( 1, $code['signals']['hook_removed_used'] );
		$this->assertSame( 1, $code['signals']['block_removed_used'] );
		$this->assertNotEmpty( $code['fingerprint'] );

		$signals = array_column( $result['rule_signals'], 'points', 'id' );
		$this->assertSame( 50, $signals['code_removed_used'] );
		$this->assertArrayNotHasKey( 'code_no_usage', $signals );
		$code_points = 0;
		foreach ( $result['rule_signals'] as $signal ) {
			if ( 'code' === $signal['source'] ) {
				$code_points += $signal['points'];
			}
		}
		$this->assertSame( 60, $code_points, 'Code evidence is capped at 60.' );
		$this->assertSame( 'staging', $result['recommendation'] );
		$this->assertSame( 'high', $result['confidence'] );

		// AI: names, component slugs, relative paths and lines; never code.
		$this->assertSame( 1, $this->client->calls );
		$this->assertStringContainsString( 'mfl_old_api', $this->client->last_prompt );
		$this->assertStringContainsString( '"path": "functions.php"', $this->client->last_prompt );
		$this->assertStringNotContainsString( 'MONOMI_CODE_MARKER', $this->client->last_prompt );
		$this->assertStringNotContainsString( 'return $amount', $this->client->last_prompt );

		// Only fixed wordpress.org URLs; the update's package URL is never used.
		$this->assertSame(
			array(
				'https://downloads.wordpress.org/plugin-checksums/' . self::SLUG . '/2.0.0.json',
				'https://downloads.wordpress.org/plugin-checksums/' . self::SLUG . '/1.0.0.json',
				'https://downloads.wordpress.org/plugin/' . self::SLUG . '.2.0.0.zip',
			),
			$this->requests
		);
		$this->assertSame( array(), self::temp_files(), 'The zip and the working state are deleted.' );

		// Cached result: nothing is fetched again.
		$again = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertTrue( $again['cached'] );
		$this->assertCount( 3, $this->requests );

		// Forced: the diff comes from the cache (no zip); usages are searched again.
		$forced = Plugin::analyzer()->analyze( self::SLUG, array( 'force' => true ) );
		$this->assertTrue( $forced['evidence']['code']['diff_cached'] );
		$this->assertSame( 4, $forced['evidence']['code']['signals']['removed_used'] );
		$this->assertNotContains( 'https://downloads.wordpress.org/plugin/' . self::SLUG . '.2.0.0.zip', array_slice( $this->requests, 3 ) );
	}

	public function test_editing_the_theme_invalidates_the_cached_result() {
		$copy = WP_CONTENT_DIR . '/monomi-themes-' . wp_generate_password( 6, false, false );
		self::copy_dir( $this->fixtures . '/themes', $copy );
		register_theme_directory( $copy );
		search_theme_directories( true );
		$root = static function () use ( $copy ) {
			return $copy;
		};
		add_filter( 'theme_root', $root );
		try {
			$first = Plugin::analyzer()->analyze( self::SLUG );
			$this->assertSame( 'complete', $first['evidence']['code']['status'] );
			$this->assertTrue( Plugin::analyzer()->analyze( self::SLUG )['cached'] );

			file_put_contents( $copy . '/monomi-fixture-consumer/functions.php', "<?php\n// Fixed.\n" );
			touch( $copy . '/monomi-fixture-consumer/functions.php', time() + 10 );
			$second = Plugin::analyzer()->analyze( self::SLUG );
			$this->assertFalse( $second['cached'], 'The code using the plugin is read every time.' );
			$this->assertSame( 0, $second['evidence']['code']['signals']['signature_used'] );
		} finally {
			remove_filter( 'theme_root', $root );
			self::remove_dir( $copy );
		}
	}

	public function test_published_posts_using_a_removed_shortcode_are_counted() {
		self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => 'Hello [mfl_box size="large"] world',
			)
		);
		self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_content' => '[mfl_box]',
			)
		);
		$result = Plugin::analyzer()->analyze( self::SLUG );
		$posts  = self::by( $result['evidence']['code']['posts'], 'name' );
		$this->assertSame( 1, $posts['mfl_box'][0]['count'], 'Only published posts are counted.' );
		$this->assertSame( 2, $result['evidence']['code']['signals']['block_removed_used'] );
	}

	public function test_automatic_analysis_never_downloads_the_package() {
		$result = Plugin::analyzer()->analyze( self::SLUG, array( 'auto' => true ) );
		$this->assertArrayNotHasKey( 'code', $result['evidence'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_checksum_mismatch_is_an_error() {
		$this->tamper = true;
		$result       = Plugin::analyzer()->analyze( self::SLUG );
		$code         = $result['evidence']['code'];
		$this->assertSame( 'error', $code['status'] );
		$this->assertStringContainsString( 'includes/functions.php', $code['reason'] );
		$this->assertNotContains( 'code_removed_used', array_column( $result['rule_signals'], 'id' ) );
		$this->assertSame( 'complete', $result['status'], 'The other steps go on.' );
		$this->assertSame( array(), self::temp_files() );
		$this->assertFalse( get_option( 'monomi_code_diff' ), 'A failed diff is not cached.' );
	}

	public function test_too_large_package_is_skipped() {
		add_filter(
			'monomi_max_package_bytes',
			static function () {
				return 10;
			}
		);
		$result = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertSame( 'skipped', $result['evidence']['code']['status'] );
		$this->assertSame( array(), self::temp_files() );
	}

	public function test_plugins_not_on_wporg_are_not_downloaded() {
		$this->on_wporg = false;
		$result         = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertSame( 'skipped', $result['evidence']['code']['status'] );
		$this->assertSame( array(), $this->requests, 'Decision D2.' );
	}

	public function test_code_diff_can_be_turned_off() {
		$result = Plugin::analyzer()->analyze( self::SLUG, array( 'skip' => array( 'code' ) ) );
		$this->assertArrayNotHasKey( 'code', $result['evidence'] );
		update_option( 'monomi_settings', array( 'check_code' => false ) );
		$result = Plugin::analyzer()->analyze( self::SLUG, array( 'force' => true ) );
		$this->assertArrayNotHasKey( 'code', $result['evidence'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_ai_does_not_get_the_code_diff_when_turned_off() {
		update_option( 'monomi_settings', array( 'ai_send_code' => false ) );
		Plugin::analyzer()->analyze( self::SLUG );
		$this->assertStringNotContainsString( 'mfl_old_api', $this->client->last_prompt );
	}

	public function test_job_is_interrupted_and_resumed() {
		add_filter(
			'monomi_job_time_budget',
			static function () {
				return 0.000001;
			}
		);
		$analyzer = Plugin::analyzer();
		$first    = $analyzer->analyze( self::SLUG );
		$this->assertSame( 'partial', $first['status'] );
		$id     = $first['job']['id'];
		$slices = 1;
		$seen   = false;
		do {
			$job = $analyzer->run_job( $id );
			if ( self::temp_files() ) {
				$seen = true; // The zip and working state live between slices.
			}
			++$slices;
		} while ( Job_Runner::RUNNING === $job['status'] && $slices < 100 );

		$this->assertSame( Job_Runner::COMPLETE, $job['status'] );
		$this->assertTrue( $seen );
		$this->assertGreaterThanOrEqual( 4, $job['slices'] );
		$result = $analyzer->store()->get( self::SLUG );
		$this->assertSame( 'complete', $result['evidence']['code']['status'] );
		$this->assertSame( 4, $result['evidence']['code']['signals']['removed_used'] );
		$this->assertSame( array(), self::temp_files() );
		$this->assertSame( 1, $this->client->calls );
	}

	public function test_stuck_job_deletes_its_temporary_files() {
		add_filter(
			'monomi_job_time_budget',
			static function () {
				return 0.000001;
			}
		);
		$analyzer = Plugin::analyzer();
		$first    = $analyzer->analyze( self::SLUG );
		for ( $i = 0; $i < 3 && ! self::temp_files(); $i++ ) {
			$analyzer->run_job( $first['job']['id'] );
		}
		$this->assertNotEmpty( self::temp_files() );
		$this->assertSame( 1, $analyzer->expire_jobs( time() + DAY_IN_SECONDS + 1 ) );
		$this->assertSame( array(), self::temp_files() );
		$this->assertSame( 'error', $analyzer->store()->get( self::SLUG )['evidence']['code']['status'] );
	}

	public function test_sweep_deletes_only_old_temporary_files() {
		$old = Remote_Fetcher::temp_file( 'pkg' );
		$new = Remote_Fetcher::temp_file( 'pkg' );
		touch( $old, time() - 2 * HOUR_IN_SECONDS );
		$this->assertSame( 1, Remote_Fetcher::sweep_temp() );
		$this->assertFileDoesNotExist( $old );
		$this->assertFileExists( $new );
		$other = get_temp_dir() . 'not-monomi-' . wp_generate_password( 8, false ) . '.tmp';
		$fake  = WP_CONTENT_DIR . '/monomi-' . wp_generate_password( 8, false ) . '.tmp';
		file_put_contents( $other, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $fake, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		Remote_Fetcher::delete_temp( $other );
		Remote_Fetcher::delete_temp( $fake );
		$this->assertFileExists( $other, 'Files without our prefix are kept.' );
		$this->assertFileExists( $fake, 'Files outside the temporary directory are kept.' );
		unlink( $other );
		unlink( $fake );
		Remote_Fetcher::delete_temp( $new );
		$this->assertFileDoesNotExist( $new );
	}

	public function test_cli_style_run_and_rest_skip() {
		do_action( 'rest_api_init' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$request = new WP_REST_Request( 'POST', '/monomi/v1/analyze' );
		$request->set_param( 'slug', self::SLUG );
		$request->set_param( 'skip', array( 'code' ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'code', $response->get_data()['evidence'] );
	}

	private function rest_suggest( $route, array $params ) {
		$request = new WP_REST_Request( 'POST', '/monomi/v1/' . $route );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	public function test_fix_suggestion_needs_the_setting_and_the_capability() {
		$result = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertStringNotContainsString( 'MONOMI_CODE_MARKER', $this->client->last_prompt, 'The analysis never sends code.' );
		$index = null;
		foreach ( $result['evidence']['code']['usages'] as $i => $usage ) {
			if ( 'mfl_old_api' === $usage['name'] ) {
				$index = $i;
			}
		}
		$this->assertNotNull( $index );
		$params = array(
			'slug'  => self::SLUG,
			'usage' => $index,
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		// Off by default.
		$off = $this->rest_suggest( 'suggest/preview', $params );
		$this->assertSame( 403, $off->get_status() );
		$this->assertSame( 'monomi_fix_off', $off->get_data()['code'] );

		$on = static function ( $value ) {
			return array_merge( is_array( $value ) ? $value : array(), array( 'ai_fix_suggestions' => true ) );
		};
		add_filter( 'option_monomi_settings', $on, 20 );
		add_filter( 'default_option_monomi_settings', $on, 20 );

		// The preview shows the lines and sends nothing.
		$calls   = $this->client->calls;
		$preview = $this->rest_suggest( 'suggest/preview', $params );
		$this->assertSame( 200, $preview->get_status() );
		$data = $preview->get_data();
		$this->assertSame( $calls, $this->client->calls );
		$this->assertSame( 1, $data['sent']['code']['start'] );
		$this->assertStringContainsString( 'MONOMI_CODE_MARKER', implode( "\n", $data['sent']['code']['lines'] ) );
		$this->assertSame( 'includes/functions.php', $data['sent']['definition']['path'] );
		$this->assertStringContainsString( 'function mfl_old_api', implode( "\n", $data['sent']['definition']['lines'] ) );

		// With the token of a preview that no longer matches: nothing is sent.
		$stale = $this->rest_suggest( 'suggest', $params + array( 'token' => 'x' ) );
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( $calls, $this->client->calls );

		$this->client->response = wp_json_encode(
			array(
				'can_fix'     => true,
				'fix_type'    => 'guard',
				'start_line'  => 4,
				'end_line'    => 4,
				'replacement' => "\t\$value = function_exists( 'mfl_old_api' ) ? mfl_old_api( 'MONOMI_CODE_MARKER' ) : 'MONOMI_CODE_MARKER';",
				'explanation' => 'Adds an existence check.',
				'confidence'  => 'low',
			)
		);
		// One request: the lines are sent, and returned with the answer.
		$fix = $this->rest_suggest( 'suggest', $params );
		$this->assertSame( $data['sent'], $fix->get_data()['sent'] );
		$this->assertSame( 200, $fix->get_status() );
		$this->assertSame( $calls + 1, $this->client->calls );
		$this->assertStringContainsString( 'MONOMI_CODE_MARKER', $this->client->last_prompt );
		$this->assertSame( 'suggested', $fix->get_data()['status'] );
		$ops = array_column( $fix->get_data()['diff'], 'text', 'op' );
		$this->assertStringContainsString( "\t\$value = mfl_old_api(", $ops['-'] );
		$this->assertStringContainsString( 'function_exists', $ops['+'] );
		$this->assertStringContainsString( 'MONOMI_CODE_MARKER', file_get_contents( get_stylesheet_directory() . '/functions.php' ) );
		$this->assertStringNotContainsString( 'function_exists( \'mfl_old_api\' )', file_get_contents( get_stylesheet_directory() . '/functions.php' ), 'Nothing is written.' );

		// A line that looks like a key near the usage: nothing is sent until it is confirmed.
		$theme_file = get_stylesheet_directory() . '/functions.php';
		$original   = file_get_contents( $theme_file );
		file_put_contents( $theme_file, str_replace( "\t\$cart  = MFL_Cart::make();", "\t\$cart  = MFL_Cart::make( 'Zx9kQ2mVb7Lp4RtY' );", $original ) );
		$calls   = $this->client->calls;
		$refused = $this->rest_suggest( 'suggest', $params );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( 'monomi_fix_secrets', $refused->get_data()['code'] );
		$this->assertSame( 5, $refused->get_data()['data']['lines'][0]['line'] );
		$this->assertSame( $calls, $this->client->calls );
		$confirmed = $this->rest_suggest( 'suggest', $params + array( 'confirm_secrets' => true ) );
		file_put_contents( $theme_file, $original );
		$this->assertSame( 200, $confirmed->get_status() );
		$this->assertSame( $calls + 1, $this->client->calls );

		// Without the capability to edit theme files (as with DISALLOW_FILE_EDIT): no code is shown.
		$no_edit = static function ( $caps ) {
			unset( $caps['edit_themes'] );
			return $caps;
		};
		add_filter( 'user_has_cap', $no_edit );
		$map = static function ( $caps, $cap ) {
			return 'edit_themes' === $cap ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $map, 10, 2 );
		$denied = $this->rest_suggest( 'suggest/preview', $params );
		remove_filter( 'user_has_cap', $no_edit );
		remove_filter( 'map_meta_cap', $map, 10 );
		remove_filter( 'option_monomi_settings', $on, 20 );
		remove_filter( 'default_option_monomi_settings', $on, 20 );
		$this->assertSame( rest_authorization_required_code(), $denied->get_status() );
		$this->assertSame( 'rest_forbidden', $denied->get_data()['code'] );
	}

	private static function copy_dir( $from, $to ) {
		wp_mkdir_p( $to );
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $from, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $iterator as $file ) {
			$target = $to . '/' . substr( $file->getPathname(), strlen( $from ) + 1 );
			if ( $file->isDir() ) {
				wp_mkdir_p( $target );
			} else {
				copy( $file->getPathname(), $target );
			}
		}
	}

	private static function remove_dir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( $dir );
	}
}
