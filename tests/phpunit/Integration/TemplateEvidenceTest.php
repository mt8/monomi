<?php
/**
 * Integration: template overrides as evidence (fixture plugin and themes, wp.org mocked).
 *
 * @package MT8\Monomi
 */

use MT8\Monomi\Evidence\Job_Runner;
use MT8\Monomi\Plugin;

class TemplateEvidenceTest extends WP_UnitTestCase {

	const SLUG = 'monomi-fixture-shop';
	const FILE = 'monomi-fixture-shop/monomi-fixture-shop.php';

	private $client;
	private $requests = array();
	private $new_cart;
	private $on_wporg = true;
	private $tamper   = false;
	private $redirect = false;
	private $fixtures;
	private $plugin_dir;
	private $theme_dirs;

	public function set_up() {
		parent::set_up();
		$this->fixtures   = dirname( __DIR__, 2 ) . '/fixtures';
		$this->plugin_dir = WP_PLUGIN_DIR . '/' . self::SLUG;
		self::copy_dir( $this->fixtures . '/plugins/' . self::SLUG, $this->plugin_dir );
		wp_clean_plugins_cache( false );

		$this->theme_dirs = $GLOBALS['wp_theme_directories'];
		register_theme_directory( $this->fixtures . '/themes' );
		search_theme_directories( true );
		switch_theme( 'monomi-fixture-child' );
		$this->assertSame( 'monomi-fixture-child', get_stylesheet() );

		add_filter(
			'monomi_template_sources',
			static function ( $sources ) {
				$sources[ self::SLUG ] = array(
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

		$this->client           = new Monomi_Fake_Client();
		$this->client->response = wp_json_encode(
			array(
				'breaking_changes'         => array(),
				'affected_areas'           => array( 'frontend_display' ),
				'conflicts_with_installed' => array(),
				'db_migration'             => false,
				'risk_adjustment'          => 0,
				'confidence'               => 'medium',
				'recommendation'           => 'Update the theme templates.',
				'summary'                  => 'Template changes.',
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

		// These tests are about templates; the code diff and the forum have their own tests.
		$no_code = static function ( $value ) {
			return array_merge(
				is_array( $value ) ? $value : array(),
				array(
					'check_code'  => false,
					'check_forum' => false,
				)
			);
		};
		add_filter( 'option_monomi_settings', $no_code );
		add_filter( 'default_option_monomi_settings', $no_code );

		add_filter( 'plugins_api', array( $this, 'plugins_api' ), 10, 3 );
		add_filter( 'pre_http_request', array( $this, 'http' ), 10, 3 );

		$this->new_cart = "<?php\n/**\n * @version 2.1.0\n */\necho 'new cart';\n";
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
		delete_option( 'monomi_scores' );
		delete_option( 'monomi_jobs' );
		delete_option( 'monomi_settings' );
		\MT8\Monomi\Store::delete_caches();
		wp_unschedule_hook( Job_Runner::CRON_HOOK );
		self::remove_dir( $this->plugin_dir );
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
			'sections'     => array( 'changelog' => "= 2.0.0 =\n* Updated cart template.\n\n= 1.0.0 =\n* First." ),
			'last_updated' => gmdate( 'Y-m-d g:ia', time() - 30 * DAY_IN_SECONDS ) . ' GMT',
			'versions'     => array(
				'1.0.0' => '',
				'2.0.0' => '',
			),
		);
	}

	public function http( $pre, $args, $url ) {
		$this->requests[] = $url;
		if ( $this->redirect ) {
			return array(
				'headers'  => array( 'location' => 'https://evil.example/checksums.json' ),
				'body'     => '',
				'response' => array(
					'code'    => 302,
					'message' => 'Found',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		$dir = $this->plugin_dir . '/templates/';
		if ( 'https://downloads.wordpress.org/plugin-checksums/' . self::SLUG . '/2.0.0.json' === $url ) {
			$body = wp_json_encode(
				array(
					'plugin'  => self::SLUG,
					'version' => '2.0.0',
					'source'  => 'https://plugins.svn.wordpress.org/' . self::SLUG . '/tags/2.0.0/',
					'files'   => array(
						'templates/cart/cart.php'    => array( 'sha256' => hash( 'sha256', $this->new_cart ) ),
						'templates/emails/order.php' => array( 'sha256' => hash_file( 'sha256', $dir . 'emails/order.php' ) ),
						'templates/loop/price.php'   => array( 'sha256' => hash_file( 'sha256', $dir . 'loop/price.php' ) ),
					),
				)
			);
		} elseif ( 'https://plugins.svn.wordpress.org/' . self::SLUG . '/tags/2.0.0/templates/cart/cart.php' === $url ) {
			$body = $this->tamper ? 'tampered' : $this->new_cart;
		} else {
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 404,
					'message' => 'Not Found',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function signal_ids( array $result ) {
		return array_column( $result['rule_signals'], 'id' );
	}

	private function items_by_path( array $result ) {
		$out = array();
		foreach ( $result['evidence']['templates']['items'] as $item ) {
			$out[ $item['path'] ] = $item;
		}
		return $out;
	}

	public function test_update_makes_overrides_outdated() {
		$result = Plugin::analyzer()->analyze( self::SLUG );

		$this->assertSame( 'complete', $result['status'] );
		$this->assertArrayNotHasKey( 'job', $result );
		$t = $result['evidence']['templates'];
		$this->assertSame( 'complete', $t['status'] );
		$this->assertSame( 'ok', $t['compare_new'] );
		$this->assertSame( 'monomi-fixture-child', $t['theme'] );
		$this->assertSame( 1, $t['counts']['outdated_after_update'] );
		$this->assertSame( 1, $t['counts']['already_outdated'] );
		$this->assertSame( 1, $t['counts']['source_removed'] );

		$items = $this->items_by_path( $result );
		$this->assertSame( 'outdated_after_update', $items['shop/cart/cart.php']['status'] );
		$this->assertSame( 'parent', $items['shop/cart/cart.php']['theme'] );
		$this->assertSame( '2.1.0', $items['shop/cart/cart.php']['new_version'] );
		$this->assertSame( 'already_outdated', $items['shop/emails/order.php']['status'] );
		$this->assertSame( 'ok', $items['shop/loop/price.php']['status'] );
		$this->assertSame( 'source_removed', $items['shop/removed.php']['status'] );
		$this->assertArrayNotHasKey( 'current_sha256', $items['shop/cart/cart.php'] );
		$this->assertArrayNotHasKey( 'override_sha256', $items['shop/cart/cart.php'] );
		$this->assertNotEmpty( $t['fingerprint'] );

		$ids = $this->signal_ids( $result );
		$this->assertContains( 'template_outdated_after_update', $ids );
		$this->assertContains( 'template_critical_path', $ids );
		$this->assertContains( 'template_already_outdated', $ids );

		// AI ran once, after the evidence, with paths and versions but no file contents.
		$this->assertSame( 1, $this->client->calls );
		$this->assertStringContainsString( 'shop/cart/cart.php', $this->client->last_prompt );
		$this->assertStringNotContainsString( 'new cart', $this->client->last_prompt );
		$this->assertStringNotContainsString( 'parentcart', $this->client->last_prompt );

		// Only fixed wordpress.org URLs; the update's package URL is never used.
		$this->assertSame(
			array(
				'https://downloads.wordpress.org/plugin-checksums/' . self::SLUG . '/2.0.0.json',
				'https://plugins.svn.wordpress.org/' . self::SLUG . '/tags/2.0.0/templates/cart/cart.php',
			),
			$this->requests
		);

		// Cached: no new requests or AI calls.
		$again = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertTrue( $again['cached'] );
		$this->assertSame( 1, $this->client->calls );
		$this->assertCount( 2, $this->requests );

		// Forced: checksums and the template version come from the cache.
		Plugin::analyzer()->analyze( self::SLUG, array( 'force' => true ) );
		$this->assertCount( 2, $this->requests );
		$this->assertSame( 2, $this->client->calls );
	}

	public function test_editing_an_override_invalidates_the_cached_result() {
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
			$this->assertStringStartsWith( realpath( $copy ), realpath( get_stylesheet_directory() ) );
			$this->assertFalse( $first['cached'] );
			$this->assertTrue( Plugin::analyzer()->analyze( self::SLUG )['cached'] );

			file_put_contents( $copy . '/monomi-fixture-child/shop/loop/price.php', "<?php\n/**\n * @version 1.0.0\n */\necho 'edited';\n" );
			$this->assertFalse( Plugin::analyzer()->analyze( self::SLUG )['cached'], 'The theme side is read every time.' );
			$this->assertSame( 2, $this->client->calls );
		} finally {
			remove_filter( 'theme_root', $root );
			self::remove_dir( $copy );
		}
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
		$this->assertSame( 'running', $first['job']['status'] );
		$this->assertSame( 'pending', $first['ai_status'] );
		$this->assertSame( 'pending', $first['evidence']['templates']['status'] );
		$this->assertNotFalse( wp_next_scheduled( Job_Runner::CRON_HOOK, array( $first['job']['id'] ) ), 'WP-Cron continues the job if nobody else does.' );

		// The admin screen shows the running job.
		$rows = $analyzer->list_scores();
		$this->assertSame( $first['job']['id'], $rows[0]['job']['id'] );

		$id     = $first['job']['id'];
		$slices = 1;
		do {
			$job = $analyzer->run_job( $id );
			++$slices;
		} while ( Job_Runner::RUNNING === $job['status'] && $slices < 20 );

		$this->assertSame( Job_Runner::COMPLETE, $job['status'] );
		$this->assertGreaterThanOrEqual( 2, $job['slices'] );
		$this->assertFalse( wp_next_scheduled( Job_Runner::CRON_HOOK, array( $id ) ) );
		$this->assertSame( 1, $this->client->calls );

		$result = $analyzer->store()->get( self::SLUG );
		$this->assertSame( 'complete', $result['status'] );
		$this->assertSame( 1, $result['evidence']['templates']['counts']['outdated_after_update'] );
		$history = get_option( 'monomi_scores' )[ self::SLUG ]['history'];
		$this->assertSame( array(), $history, 'The partial result is not kept in history.' );

		$status = $analyzer->job_status( $analyzer->jobs()->get( $id ) );
		$this->assertSame( 'complete', $status['status'] );
		$this->assertSame( 'complete', $status['result']['status'] );
	}

	public function test_locked_job_is_not_run_twice() {
		$analyzer = Plugin::analyzer();
		$first    = $analyzer->analyze( self::SLUG, array( 'run' => false ) );
		$id       = $first['job']['id'];
		set_transient( Job_Runner::LOCK_PREFIX . $id, 1, 60 );
		$job = $analyzer->run_job( $id );
		$this->assertTrue( $job['locked'] );
		$this->assertSame( 0, $job['step'] );
		$this->assertSame( array(), $this->requests );
		delete_transient( Job_Runner::LOCK_PREFIX . $id );
		$this->assertSame( Job_Runner::COMPLETE, $analyzer->run_job( $id )['status'] );
	}

	public function test_stuck_job_is_finished_after_a_day() {
		$analyzer = Plugin::analyzer();
		$first    = $analyzer->analyze( self::SLUG, array( 'run' => false ) );
		$this->assertSame( 0, $analyzer->expire_jobs(), 'A fresh job is left alone.' );
		$this->assertSame( 1, $analyzer->expire_jobs( time() + DAY_IN_SECONDS + 1 ) );

		$result = $analyzer->store()->get( self::SLUG );
		$this->assertSame( 'complete', $result['status'] );
		$this->assertSame( 'error', $result['evidence']['templates']['status'] );
		$this->assertNotContains( 'template_outdated_after_update', $this->signal_ids( $result ) );
		$this->assertSame( 'ok', $result['ai_status'] );
		$this->assertSame( array(), $this->requests );

		// Finished jobs are forgotten after an hour.
		$analyzer->expire_jobs( time() + 2 * HOUR_IN_SECONDS );
		$this->assertNull( $analyzer->jobs()->get( $first['job']['id'] ) );
	}

	public function test_redirect_to_other_host_is_blocked() {
		$this->redirect = true;
		$result         = Plugin::analyzer()->analyze( self::SLUG );
		$t              = $result['evidence']['templates'];
		$this->assertSame( 'complete', $t['status'] );
		$this->assertSame( 'unavailable', $t['compare_new'] );
		$this->assertSame( 1, $t['counts']['already_outdated'], 'The local comparison still counts.' );
		$this->assertSame( 0, $t['counts']['outdated_after_update'] );
		$this->assertCount( 1, $this->requests, 'The redirect target is never requested.' );
	}

	public function test_checksum_mismatch_is_not_used() {
		$this->tamper = true;
		$result       = Plugin::analyzer()->analyze( self::SLUG );
		$items        = $this->items_by_path( $result );
		$this->assertSame( 'unavailable', $items['shop/cart/cart.php']['new_state'] );
		$this->assertSame( 'ok', $items['shop/cart/cart.php']['status'] );
		$this->assertSame( 0, $result['evidence']['templates']['counts']['outdated_after_update'] );
	}

	public function test_plugins_not_on_wporg_are_compared_locally_only() {
		$this->on_wporg = false;
		$result         = Plugin::analyzer()->analyze( self::SLUG );
		$t              = $result['evidence']['templates'];
		$this->assertSame( 'unavailable', $t['compare_new'] );
		$this->assertSame( 1, $t['counts']['already_outdated'] );
		$this->assertSame( array(), $this->requests, 'No request for plugins not on wordpress.org (decision D2).' );
	}

	public function test_evidence_can_be_turned_off() {
		$result = Plugin::analyzer()->analyze( self::SLUG, array( 'deep' => false ) );
		$this->assertSame( array(), $result['evidence'] );
		$this->assertSame( array(), $this->requests );

		$result = Plugin::analyzer()->analyze( self::SLUG, array( 'skip' => array( 'templates' ), 'force' => true ) );
		$this->assertSame( array(), $result['evidence'] );

		update_option( 'monomi_settings', array( 'check_templates' => false ) );
		$result = Plugin::analyzer()->analyze( self::SLUG, array( 'force' => true ) );
		$this->assertSame( array(), $result['evidence'] );
		$this->assertSame( array(), $this->requests );

		// A deep analysis does not reuse a result without evidence.
		update_option( 'monomi_settings', array() );
		$result = Plugin::analyzer()->analyze( self::SLUG );
		$this->assertFalse( $result['cached'] );
		$this->assertSame( 'complete', $result['evidence']['templates']['status'] );
	}

	public function test_template_overrides_listing() {
		activate_plugin( self::FILE );
		$rows = Plugin::analyzer()->template_overrides();
		$this->assertSame( array( self::SLUG ), array_column( $rows, 'slug' ) );
		$this->assertSame( '2.0.0', $rows[0]['new_version'] );
		$this->assertSame( 1, $rows[0]['counts']['already_outdated'] );
		$this->assertSame( array(), $this->requests, 'Local only.' );
		deactivate_plugins( self::FILE );
	}

	public function test_overrides_of_a_plugin_with_no_known_layout_are_inferred_and_cached() {
		global $wpdb;
		$slug = 'wp-search-with-algolia';
		$file = $slug . '/algolia.php';
		$dir  = WP_PLUGIN_DIR . '/' . $slug;
		self::copy_dir( $this->fixtures . '/plugins/monomi-fixture-algolia', $dir );
		wp_clean_plugins_cache( false );
		switch_theme( 'monomi-fixture-search' );
		$this->assertSame( 'monomi-fixture-search', get_stylesheet() );
		$count = static function () use ( $wpdb ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_monomi\\_tpli\\_%'" );
		};
		try {
			activate_plugin( $file );
			$rows = Plugin::analyzer()->template_overrides();
			$this->assertSame( array( $slug ), array_column( $rows, 'slug' ) );
			$items = array();
			foreach ( $rows[0]['items'] as $item ) {
				$items[ $item['path'] ] = $item;
			}
			$this->assertSame( array( 'algolia/autocomplete.php', 'instantsearch.php' ), array_keys( $items ) );
			$this->assertTrue( $items['algolia/autocomplete.php']['inferred'] );
			$this->assertSame( 'templates/autocomplete.php', $items['algolia/autocomplete.php']['source'] );
			$this->assertSame( 'already_outdated', $items['algolia/autocomplete.php']['status'] );
			$this->assertSame( 'ok', $items['instantsearch.php']['status'] );
			$this->assertSame( 1, $rows[0]['counts']['already_outdated'] );
			$this->assertSame( array(), $this->requests, 'Local only.' );

			// The matches and the theme's directories are kept in transients...
			$this->assertGreaterThanOrEqual( 2, $count() );

			// ...and a new request (new objects, empty object cache) gives the same rows from them.
			Plugin::reset();
			wp_cache_flush();
			$this->assertSame( $rows, Plugin::analyzer()->template_overrides() );

			// As evidence of an update: scored like any other override.
			set_site_transient(
				'update_plugins',
				(object) array(
					'last_checked' => time(),
					'response'     => array(
						$file => (object) array(
							'slug'        => $slug,
							'plugin'      => $file,
							'new_version' => '2.6.0',
							'package'     => '',
						),
					),
				)
			);
			Plugin::reset();
			$result = Plugin::analyzer()->analyze( $slug );
			$this->assertSame( 'complete', $result['evidence']['templates']['status'] );
			$this->assertSame( array( 'algolia/autocomplete.php', 'instantsearch.php' ), array_keys( $this->items_by_path( $result ) ) );
			$this->assertContains( 'template_already_outdated', $this->signal_ids( $result ) );

			// Deleted with the other caches.
			\MT8\Monomi\Store::delete_caches();
			$this->assertSame( 0, $count() );
		} finally {
			deactivate_plugins( $file );
			self::remove_dir( $dir );
		}
	}

	public function test_rest_routes() {
		do_action( 'rest_api_init' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );

		add_filter(
			'monomi_job_time_budget',
			static function () {
				return 0.000001;
			}
		);
		$request = new WP_REST_Request( 'POST', '/monomi/v1/analyze' );
		$request->set_param( 'slug', self::SLUG );
		$data = rest_do_request( $request )->get_data();
		$this->assertSame( 'running', $data['job']['status'] );
		$id = $data['job']['id'];

		$get = rest_do_request( new WP_REST_Request( 'GET', '/monomi/v1/jobs/' . $id ) );
		$this->assertSame( 200, $get->get_status() );
		$this->assertSame( 'running', $get->get_data()['status'] );

		$status = '';
		for ( $i = 0; $i < 20 && 'complete' !== $status; $i++ ) {
			$status = rest_do_request( new WP_REST_Request( 'POST', '/monomi/v1/jobs/' . $id . '/run' ) )->get_data()['status'];
		}
		$this->assertSame( 'complete', $status );
		$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', '/monomi/v1/jobs/nojob' ) )->get_status() );

		$templates = rest_do_request( new WP_REST_Request( 'GET', '/monomi/v1/templates' ) );
		$this->assertSame( 200, $templates->get_status() );
		$this->assertSame( 'monomi-fixture-child', $templates->get_data()['theme'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/monomi/v1/templates' ) )->get_status() );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'POST', '/monomi/v1/jobs/' . $id . '/run' ) )->get_status() );
	}

	public function test_abilities_registered() {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API not available.' );
		}
		$this->assertNotNull( wp_get_ability( 'monomi/get-job' ) );
		$this->assertNotNull( wp_get_ability( 'monomi/get-template-overrides' ) );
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
