<?php
/**
 * Integration: the env hash counts PHP as major.minor, and results stored by 0.9.0
 * (env hash with the full PHP version) are moved over once after the update.
 *
 * @package MT8\Monomi
 */

use MT8\Monomi\Changelog_Parser;
use MT8\Monomi\Collector;
use MT8\Monomi\Plugin;
use MT8\Monomi\Rule_Scorer;
use MT8\Monomi\Store;

class EnvHashTest extends WP_UnitTestCase {

	private $file = 'hello.php';

	public function set_up() {
		parent::set_up();
		Plugin::reset();
		delete_option( Store::OPTION_SCORES );
		delete_option( Store::OPTION_SCORING );
		add_filter(
			'plugins_api',
			static function () {
				return new WP_Error( 'offline', 'offline' );
			}
		);
		$this->assertArrayHasKey( $this->file, get_plugins(), 'Hello Dolly must be installed in the test site.' );
		set_site_transient(
			'update_plugins',
			(object) array(
				'last_checked' => time(),
				'response'     => array(
					$this->file => (object) array(
						'slug'        => 'hello-dolly',
						'plugin'      => $this->file,
						'new_version' => '99.0',
					),
				),
			)
		);
	}

	public function tear_down() {
		delete_site_transient( 'update_plugins' );
		parent::tear_down();
	}

	/**
	 * Collector.
	 *
	 * @return Collector
	 */
	private function collector() {
		return new Collector( new Changelog_Parser() );
	}

	/**
	 * @group ms-required
	 */
	public function test_network_activation_changes_hash_and_counts_only_once() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Requires multisite.' );
		}
		$collector = $this->collector();
		update_option( 'active_plugins', array() );
		update_site_option( 'active_sitewide_plugins', array() );
		$before = $collector->environment( false );

		update_site_option( 'active_sitewide_plugins', array( $this->file => time() ) );
		$network = $collector->environment( true );
		$hidden  = $collector->environment( false );
		$this->assertNotSame( $before['hash'], $network['hash'] );
		$this->assertSame( array( 'hello' ), array_column( $network['active_plugins'], 'slug' ) );
		$this->assertSame( array(), $hidden['active_plugins'] );
		$this->assertSame( $network['hash'], $hidden['hash'] );

		update_option( 'active_plugins', array( $this->file ) );
		$this->assertSame( $network, $collector->environment( true ) );
	}

	/**
	 * The environment as Collector::environment() builds it, with another PHP version.
	 *
	 * @param string $php PHP version.
	 * @return array
	 */
	private function env_with_php( $php ) {
		$env = $this->collector()->environment( true );
		unset( $env['hash'] );
		$env['php_version'] = $php;
		return $env;
	}

	/**
	 * A stored result for Hello Dolly with the given env hash.
	 *
	 * @param string $hash    Env hash.
	 * @param int    $scoring Scoring version.
	 * @return array
	 */
	private function result( $hash, $scoring = Rule_Scorer::SCORING_VERSION ) {
		$from = (string) get_plugins()[ $this->file ]['Version'];
		return array(
			'slug'                => 'hello-dolly',
			'name'                => 'Hello Dolly',
			'from_version'        => $from,
			'to_version'          => '99.0',
			'env_hash'            => $hash,
			'cache_key'           => Store::cache_key( 'hello-dolly', $from, '99.0', $hash ),
			'analyzed_at'         => 1000,
			'status'              => 'complete',
			'changelog_available' => false,
			'changelog_truncated' => false,
			'versions_in_range'   => 1,
			'category'            => null,
			'score'               => 10,
			'rule_score'          => 10,
			'ai_adjustment'       => 0,
			'level'               => 'low',
			'confidence'          => 'low',
			'urgency'             => 'normal',
			'blocker'             => false,
			'recommendation'      => 'update',
			'rule_signals'        => array(
				array(
					'id'      => 'base',
					'points'  => 5,
					'args'    => array(),
					'message' => 'base',
					'source'  => 'update',
				),
			),
			'ai'                  => null,
			'ai_status'           => 'skipped',
			'ai_error'            => null,
			'scoring'             => $scoring,
			'evidence'            => array(),
		);
	}

	/**
	 * Whether the listed row for Hello Dolly is stale.
	 *
	 * @return bool
	 */
	private function listed_stale() {
		foreach ( Plugin::analyzer()->list_scores() as $row ) {
			if ( 'hello-dolly' === $row['slug'] ) {
				$this->assertNotNull( $row['result'] );
				return $row['stale'];
			}
		}
		$this->fail( 'Hello Dolly is not listed.' );
	}

	public function test_hash_uses_php_major_minor() {
		$env = $this->collector()->environment( true );
		$this->assertSame( PHP_VERSION, $env['php_version'] ); // Shown to AI and checked against requires_php as is.
		$this->assertSame( Collector::env_hash( $this->env_with_php( PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.999' ) ), $env['hash'] );
		$this->assertSame( $env['hash'], $this->collector()->environment( false )['hash'] );
	}

	public function test_another_php_patch_release_is_not_stale() {
		// Analyzed from WP-CLI on another patch release of the same PHP.
		$hash = Collector::env_hash( $this->env_with_php( PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.999' ) );
		Plugin::analyzer()->store()->put( 'hello-dolly', $this->result( $hash ) );
		$this->assertFalse( $this->listed_stale() );
	}

	public function test_another_php_minor_version_is_stale() {
		$hash = Collector::env_hash( $this->env_with_php( PHP_MAJOR_VERSION . '.' . ( PHP_MINOR_VERSION + 1 ) . '.0' ) );
		Plugin::analyzer()->store()->put( 'hello-dolly', $this->result( $hash ) );
		$this->assertTrue( $this->listed_stale() );
	}

	public function test_results_stored_by_0_9_0_are_moved_over_once() {
		$store = Plugin::analyzer()->store();
		$now   = $this->collector()->environment( true )['hash'];
		// 0.9.0: md5 of the environment with the full PHP version, made from the web on another patch release.
		$old = md5( (string) wp_json_encode( $this->env_with_php( PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.98' ) ) );
		$this->assertNotSame( $now, $old );
		$store->put( 'hello-dolly', $this->result( $old, 1 ) );
		$this->assertTrue( $this->listed_stale() );

		Plugin::maybe_rescore();

		$r = $store->get( 'hello-dolly' );
		$this->assertSame( $now, $r['env_hash'] );
		$this->assertSame( Store::cache_key( 'hello-dolly', $r['from_version'], '99.0', $now ), $r['cache_key'] );
		$this->assertSame( Rule_Scorer::SCORING_VERSION, $r['scoring'] );
		$this->assertSame( 1000, $r['analyzed_at'] );
		$this->assertFalse( $this->listed_stale() );
	}

	public function test_0_9_0_results_from_another_environment_stay_stale() {
		$store = Plugin::analyzer()->store();
		// Another PHP minor version.
		$old = md5( (string) wp_json_encode( $this->env_with_php( PHP_MAJOR_VERSION . '.' . ( PHP_MINOR_VERSION + 1 ) . '.0' ) ) );
		$store->put( 'hello-dolly', $this->result( $old, 1 ) );

		Plugin::maybe_rescore();

		$r = $store->get( 'hello-dolly' );
		$this->assertSame( $old, $r['env_hash'] );
		$this->assertSame( Rule_Scorer::SCORING_VERSION, $r['scoring'] );
		$this->assertTrue( $this->listed_stale() );
	}
}
