<?php
/**
 * Integration: the summary for remote management tools, through the REST route and through
 * MainWP Child's filters.
 *
 * @package MT8\Monomi
 */

use MT8\Monomi\Ai_Client;
use MT8\Monomi\Plugin;
use MT8\Monomi\Remote\Handler;

class Monomi_Remote_Fake_Client implements Ai_Client {
	public $calls = 0;
	public function is_available() {
		return true;
	}
	public function generate_json( $prompt, $system_instruction, array $schema ) {
		++$this->calls;
		return wp_json_encode(
			array(
				'breaking_changes'         => array(),
				'affected_areas'           => array( 'admin' ),
				'conflicts_with_installed' => array(),
				'db_migration'             => false,
				'risk_adjustment'          => 10,
				'confidence'               => 'medium',
				'recommendation'           => 'Back up first.',
				'summary'                  => 'Minor changes.',
			)
		);
	}
}

class RemoteTest extends WP_UnitTestCase {

	private $file = 'hello.php';

	public function set_up() {
		parent::set_up();
		Plugin::reset();

		// No network: every request fails, plugins_api included.
		add_filter(
			'pre_http_request',
			static function () {
				return new WP_Error( 'offline', 'offline' );
			}
		);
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
						'slug'         => 'hello-dolly',
						'plugin'       => $this->file,
						'new_version'  => '99.0',
						'requires_php' => '5.6',
					),
				),
			)
		);
	}

	public function tear_down() {
		delete_site_transient( 'update_plugins' );
		delete_option( 'monomi_scores' );
		delete_option( 'monomi_jobs' );
		Plugin::reset();
		parent::tear_down();
	}

	public function test_summary_lists_pending_updates_without_analyzing() {
		$summary = Handler::summary();

		$this->assertSame( 1, $summary['format'] );
		$this->assertSame( \MT8\Monomi\VERSION, $summary['monomi'] );
		$this->assertCount( 1, $summary['items'] );
		$this->assertSame( 'hello-dolly', $summary['items'][0]['slug'] );
		$this->assertSame( '99.0', $summary['items'][0]['to'] );
		$this->assertSame( 'none', $summary['items'][0]['status'] );
		$this->assertFalse( get_option( 'monomi_scores' ) );
	}

	public function test_rest_summary_requires_update_plugins() {
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/monomi/v1/summary' ) )->get_status() );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/monomi/v1/summary' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'hello-dolly', $response->get_data()['items'][0]['slug'] );
		$this->assertArrayNotHasKey( 'result', $response->get_data()['items'][0] );
	}

	public function test_mainwp_sync_answers_only_when_asked() {
		$this->assertSame( 10, has_filter( 'mainwp_site_sync_others_data', array( 'MT8\Monomi\Remote\Mainwp_Child', 'sync' ) ) );

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- MainWP Child's hooks.
		$this->assertSame( array( 'x' => 1 ), apply_filters( 'mainwp_site_sync_others_data', array( 'x' => 1 ), array( 'other' => 1 ) ) );

		$information = apply_filters( 'mainwp_site_sync_others_data', array( 'x' => 1 ), array( 'monomi' => 1 ) );
		// phpcs:enable
		$this->assertSame( 1, $information['x'] );
		$this->assertSame( 'hello-dolly', $information['monomi']['items'][0]['slug'] );
	}

	public function test_filter_turns_the_mainwp_answers_off() {
		$tools = array();
		add_filter(
			'monomi_remote_enabled',
			static function ( $enabled, $tool ) use ( &$tools ) {
				$tools[] = $tool;
				return false;
			},
			10,
			2
		);

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- MainWP Child's hooks.
		$this->assertSame( array( 'x' => 1 ), apply_filters( 'mainwp_site_sync_others_data', array( 'x' => 1 ), array( 'monomi' => 1 ) ) );
		$this->assertSame(
			array(),
			apply_filters(
				'mainwp_child_extra_execution',
				array(),
				array(
					'monomi_action' => 'analyze',
					'slug'          => 'hello-dolly',
					'ai'            => '0',
				)
			)
		);
		// phpcs:enable
		$this->assertSame( array( 'mainwp', 'mainwp' ), $tools );
		$this->assertFalse( get_option( 'monomi_scores' ), 'Nothing was analyzed.' );
	}

	public function test_exception_is_reported_as_fixed_text() {
		add_filter(
			'monomi_analysis_result',
			static function () {
				throw new RuntimeException( 'secret /var/www/html/path' );
			}
		);

		$answer = Handler::handle(
			'analyze',
			array(
				'slug' => 'hello-dolly',
				'ai'   => false,
			)
		);
		$this->assertSame( 'Analysis failed', $answer['error'] );
		$this->assertStringNotContainsString( 'secret', (string) wp_json_encode( $answer ) );
		$this->assertSame( 'hello-dolly', $answer['summary']['items'][0]['slug'] );
	}

	public function test_mainwp_execute_analyzes_and_reports_errors() {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- MainWP Child's hooks.
		// A request of another extension is left alone.
		$this->assertSame( array(), apply_filters( 'mainwp_child_extra_execution', array(), array( 'action' => 'something' ) ) );

		$information = apply_filters(
			'mainwp_child_extra_execution',
			array(),
			array(
				'monomi_action' => 'analyze',
				'slug'          => 'hello-dolly',
				'ai'            => '0',
			)
		);
		$this->assertArrayNotHasKey( 'monomi_error', $information );
		$item = $information['monomi']['items'][0];
		$this->assertContains( $item['status'], array( 'partial', 'complete' ) );
		$this->assertIsInt( $item['score'] );
		$this->assertNotSame( 'ok', $item['ai_status'] );

		$information = apply_filters(
			'mainwp_child_extra_execution',
			array(),
			array(
				'monomi_action' => 'analyze',
				'slug'          => 'not-pending',
			)
		);
		// phpcs:enable
		$this->assertNotEmpty( $information['monomi_error'] );
		$this->assertSame( 'hello-dolly', $information['monomi']['items'][0]['slug'] );

		$scores = Handler::handle( 'scores', array( 'advance' => true ) );
		$this->assertNull( $scores['error'] );
		$this->assertSame( 'hello-dolly', $scores['summary']['items'][0]['slug'] );
	}

	/**
	 * Sends a request the way MainWP Child does: $_POST, slashed.
	 *
	 * @param array $post Request.
	 * @return array
	 */
	private function execute( array $post ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- MainWP Child's hook.
		return apply_filters( 'mainwp_child_extra_execution', array(), wp_slash( $post ) );
	}

	/**
	 * Replaces the AI client.
	 *
	 * @return Monomi_Remote_Fake_Client
	 */
	private function fake_ai() {
		$client = new Monomi_Remote_Fake_Client();
		add_filter(
			'monomi_ai_client',
			static function () use ( $client ) {
				return $client;
			}
		);
		Plugin::reset();
		return $client;
	}

	/**
	 * Continues the evidence job until the result is complete.
	 *
	 * @return array The item.
	 */
	private function finish() {
		$item = array( 'status' => 'none' );
		for ( $i = 0; $i < 10; $i++ ) {
			$information = $this->execute(
				array(
					'monomi_action' => 'scores',
					'advance'       => '1',
				)
			);
			$item        = $information['monomi']['items'][0];
			if ( 'complete' === $item['status'] ) {
				break;
			}
		}
		$this->assertSame( 'complete', $item['status'] );
		return $item;
	}

	public function test_mainwp_filters_leave_what_is_not_theirs() {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- MainWP Child's hooks.
		$this->assertSame( 'text', apply_filters( 'mainwp_site_sync_others_data', 'text', array( 'monomi' => 1 ) ) );
		$this->assertSame( array(), apply_filters( 'mainwp_site_sync_others_data', array(), 'monomi' ) );
		$this->assertSame( 'text', apply_filters( 'mainwp_child_extra_execution', 'text', array( 'monomi_action' => 'scores' ) ) );
		$this->assertSame( array(), apply_filters( 'mainwp_child_extra_execution', array(), 'monomi_action=scores' ) );
		$this->assertSame( array(), apply_filters( 'mainwp_child_extra_execution', array(), array( 'monomi_action' => array( 'scores' ) ) ) );
		// phpcs:enable
	}

	public function test_scores_and_unknown_actions_analyze_nothing() {
		foreach ( array( 'scores', 'delete-everything' ) as $action ) {
			$information = $this->execute( array( 'monomi_action' => $action ) );
			$this->assertArrayNotHasKey( 'monomi_error', $information );
			$this->assertSame( 'none', $information['monomi']['items'][0]['status'] );
		}
		$this->assertFalse( get_option( 'monomi_scores' ) );
	}

	public function test_slug_is_unslashed_and_sanitized() {
		$information = $this->execute(
			array(
				'monomi_action' => 'analyze',
				'slug'          => "hello-dolly'\\<script>",
				'ai'            => '0',
			)
		);
		$this->assertNotEmpty( $information['monomi_error'], 'hello-dollyscript is not pending.' );

		$information = $this->execute(
			array(
				'monomi_action' => 'analyze',
				'slug'          => 'hello-dolly/',
				'ai'            => '0',
			)
		);
		$this->assertArrayNotHasKey( 'monomi_error', $information );
		$this->assertNotSame( 'none', $information['monomi']['items'][0]['status'] );
	}

	public function test_ai_is_used_unless_refused_and_force_analyzes_again() {
		$client = $this->fake_ai();

		$this->execute(
			array(
				'monomi_action' => 'analyze',
				'slug'          => 'hello-dolly',
				'ai'            => '0',
			)
		);
		$item = $this->finish();
		$this->assertSame( 0, $client->calls, 'ai=0 calls no AI.' );
		$this->assertNotSame( 'ok', $item['ai_status'] );

		$this->execute(
			array(
				'monomi_action' => 'analyze',
				'slug'          => 'hello-dolly',
			)
		);
		$item = $this->finish();
		$this->assertSame( 1, $client->calls, 'AI is used by default.' );
		$this->assertSame( 'ok', $item['ai_status'] );
		$this->assertSame( 'AI: Minor changes.', $item['reasons'][0] );
		$this->assertTrue( $this->execute( array( 'monomi_action' => 'scores' ) )['monomi']['ai_available'] );

		$this->execute(
			array(
				'monomi_action' => 'analyze',
				'slug'          => 'hello-dolly',
			)
		);
		$this->finish();
		$this->assertSame( 1, $client->calls, 'A stored result is reused.' );

		$this->execute(
			array(
				'monomi_action' => 'analyze',
				'slug'          => 'hello-dolly',
				'force'         => '1',
			)
		);
		$this->finish();
		$this->assertSame( 2, $client->calls, 'force analyzes again.' );
	}

	public function test_advance_continues_a_running_job_and_plain_scores_does_not() {
		$analyzer = Plugin::analyzer();
		$analyzer->analyze(
			'hello-dolly',
			array(
				'use_ai' => false,
				'run'    => false,
			)
		);
		$job = $analyzer->jobs()->running_for( 'hello-dolly' );
		$this->assertIsArray( $job, 'The analysis left a job to run.' );

		$information = $this->execute( array( 'monomi_action' => 'scores' ) );
		$this->assertSame( 'partial', $information['monomi']['items'][0]['status'] );
		$this->assertSame( $job['step'], $analyzer->jobs()->running_for( 'hello-dolly' )['step'], 'Reading the scores runs nothing.' );

		$this->finish();
		$this->assertNull( $analyzer->jobs()->running_for( 'hello-dolly' ) );
	}

	public function test_a_failure_to_list_the_scores_breaks_nothing() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		add_filter(
			'site_transient_update_plugins',
			static function () {
				throw new RuntimeException( 'secret /var/www/html/path' );
			}
		);

		$this->assertSame( array( 'error' => 'monomi_failed' ), Handler::summary() );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- MainWP Child's hook.
		$information = apply_filters( 'mainwp_site_sync_others_data', array( 'x' => 1 ), array( 'monomi' => 1 ) );
		$this->assertSame(
			array(
				'x'      => 1,
				'monomi' => array( 'error' => 'monomi_failed' ),
			),
			$information
		);

		$information = $this->execute(
			array(
				'monomi_action' => 'analyze',
				'slug'          => 'hello-dolly',
			)
		);
		$this->assertSame( 'Analysis failed', $information['monomi_error'] );
		$this->assertStringNotContainsString( 'secret', (string) wp_json_encode( $information ) );

		do_action( 'rest_api_init' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/monomi/v1/summary' ) );
		$this->assertSame( 500, $response->get_status() );
		$this->assertStringNotContainsString( 'secret', (string) wp_json_encode( $response->get_data() ) );
	}
}
