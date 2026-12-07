<?php
/**
 * Tests for Rule_Scorer.
 *
 * @package MT8\Monomi
 */

use PHPUnit\Framework\TestCase;
use MT8\Monomi\Rule_Scorer;

class RuleScorerTest extends TestCase {

	private $scorer;

	protected function setUp(): void {
		$this->scorer = new Rule_Scorer();
		remove_all_filters( 'monomi_rule_weights' );
	}

	private function ctx( array $over = array() ) {
		return array_merge(
			array(
				'current_version'     => '1.2.3',
				'new_version'         => '1.2.4',
				'requires'            => '6.5',
				'requires_php'        => '7.4',
				'tested'              => '7.1',
				'wp_version'          => '7.1.5',
				'php_version'         => '8.3.0',
				'last_updated'        => 1000000 - 30 * DAY_IN_SECONDS,
				'now'                 => 1000000,
				'changelog_available' => true,
				'versions_in_range'   => 1,
				'security'            => false,
				'requires_plugins'    => array(),
				'dependents'          => array(),
				'category'            => null,
			),
			$over
		);
	}

	/**
	 * Expected score of kinds combined as 100 × (1 − Π(1 − p / 100)).
	 *
	 * @param int ...$points Points of each kind.
	 * @return int
	 */
	private static function combined( ...$points ) {
		$safe = 1.0;
		foreach ( $points as $p ) {
			$safe *= 1 - $p / 100;
		}
		return (int) round( 100 * ( 1 - $safe ) );
	}

	private function ids( array $result ) {
		return array_column( $result['signals'], 'id' );
	}

	public function test_patch_update_is_low() {
		$r = $this->scorer->score( $this->ctx() );
		$this->assertSame( 8, $r['score'] );
		$this->assertFalse( $r['blocker'] );
		$this->assertSame( 'medium', $r['confidence'] );
		$this->assertSame( 'normal', $r['urgency'] );
	}

	public function test_major_update_scores_high_points() {
		$r = $this->scorer->score( $this->ctx( array( 'new_version' => '2.0.0' ) ) );
		$this->assertContains( 'version_major', $this->ids( $r ) );
		$this->assertSame( 40, $r['score'] );
	}

	public function test_requirement_mismatch_is_blocker() {
		$r = $this->scorer->score( $this->ctx( array( 'requires_php' => '8.4' ) ) );
		$this->assertTrue( $r['blocker'] );
		$this->assertContains( 'requires_php', $this->ids( $r ) );

		$r = $this->scorer->score( $this->ctx( array( 'requires' => '7.2' ) ) );
		$this->assertTrue( $r['blocker'] );
	}

	public function test_prerelease_wp_satisfies_same_release_requirement() {
		$r = $this->scorer->score( $this->ctx( array( 'wp_version' => '7.1-RC1', 'requires' => '7.1' ) ) );
		$this->assertFalse( $r['blocker'] );
	}

	public function test_tested_older_than_current_wp() {
		$r = $this->scorer->score( $this->ctx( array( 'tested' => '6.9' ) ) );
		$this->assertContains( 'tested_older', $this->ids( $r ) );
		$r = $this->scorer->score( $this->ctx( array( 'tested' => '7.1.2' ) ) );
		$this->assertNotContains( 'tested_older', $this->ids( $r ) );
	}

	public function test_fresh_release_and_skipped_versions() {
		$r = $this->scorer->score(
			$this->ctx(
				array(
					'last_updated'      => 1000000 - DAY_IN_SECONDS,
					'versions_in_range' => 4,
				)
			)
		);
		$this->assertContains( 'release_very_recent', $this->ids( $r ) );
		$this->assertContains( 'versions_skipped', $this->ids( $r ) );
		$this->assertSame( 8 + 10 + 12, $r['score'] );
	}

	public function test_dependents_category_and_caps() {
		$r = $this->scorer->score(
			$this->ctx(
				array(
					'new_version' => '10.0.0',
					'dependents'  => array( 'a', 'b', 'c', 'd', 'e' ),
					'category'    => 'ecommerce',
					'tested'      => '6.0',
					'last_updated' => 1000000 - 2 * DAY_IN_SECONDS,
					'versions_in_range' => 20,
				)
			)
		);
		// Size of the update 5 + 35 + 15 + 10 + 10 = 75, this site 15 + 10 = 25:
		// 100 × (1 − 0.25 × 0.75) = 81 (0.4.0 added them up to 100).
		$this->assertSame( 75, $r['groups']['change'] );
		$this->assertSame( 25, $r['groups']['site'] );
		$this->assertSame( 81, $r['score'] );
	}

	public function test_missing_changelog_lowers_confidence_and_security_sets_urgency() {
		$r = $this->scorer->score( $this->ctx( array( 'changelog_available' => false, 'security' => true ) ) );
		$this->assertSame( 'low', $r['confidence'] );
		$this->assertSame( 'security', $r['urgency'] );
		$this->assertContains( 'no_changelog', $this->ids( $r ) );
	}

	public function test_weights_are_filterable() {
		add_filter(
			'monomi_rule_weights',
			static function ( $w ) {
				$w['version_patch'] = 20;
				return $w;
			}
		);
		$this->assertSame( 25, $this->scorer->score( $this->ctx() )['score'] );
	}

	public function test_version_diff() {
		$this->assertSame( 'major', Rule_Scorer::version_diff( '1.9.9', '2.0' ) );
		$this->assertSame( 'minor', Rule_Scorer::version_diff( '1.2', '1.3.0' ) );
		$this->assertSame( 'patch', Rule_Scorer::version_diff( '1.2.3', '1.2.3.1' ) );
		$this->assertSame( 'unknown', Rule_Scorer::version_diff( 'trunk', '1.0' ) );
	}
	private function templates( array $counts, $status = 'complete' ) {
		return array(
			'templates' => array(
				'status' => $status,
				'counts' => array_merge(
					array(
						'total'                 => 5,
						'outdated_after_update' => 0,
						'already_outdated'      => 0,
						'source_changed'        => 0,
						'source_removed'        => 0,
						'critical'              => 0,
					),
					$counts
				),
			),
		);
	}

	private function points( array $result, $id ) {
		foreach ( $result['signals'] as $signal ) {
			if ( $id === $signal['id'] ) {
				return $signal['points'];
			}
		}
		return null;
	}

	public function test_template_signals() {
		$base = $this->scorer->score( $this->ctx() )['score'];
		$r    = $this->scorer->score( $this->ctx(), $this->templates( array( 'outdated_after_update' => 2, 'already_outdated' => 1, 'source_changed' => 1, 'source_removed' => 1, 'critical' => 1 ) ) );
		$this->assertSame( 12, $this->points( $r, 'template_outdated_after_update' ) );
		$this->assertSame( 5, $this->points( $r, 'template_critical_path' ) );
		$this->assertSame( 2, $this->points( $r, 'template_already_outdated' ) );
		$this->assertSame( 2, $this->points( $r, 'template_source_changed' ) );
		$this->assertSame( 0, $this->points( $r, 'template_source_removed' ) );
		$this->assertSame( self::combined( $base, 21 ), $r['score'] );
		$this->assertSame( 21, $r['groups']['templates'] );
		foreach ( $r['signals'] as $signal ) {
			$this->assertSame( 0 === strpos( $signal['id'], 'template_' ) ? 'templates' : 'update', $signal['source'] );
		}
	}

	public function test_template_signal_limits_and_cap() {
		$r = $this->scorer->score( $this->ctx(), $this->templates( array( 'outdated_after_update' => 10, 'already_outdated' => 10, 'source_changed' => 10, 'critical' => 3 ) ) );
		$this->assertSame( 20, $this->points( $r, 'template_outdated_after_update' ) );
		$this->assertSame( 5, $this->points( $r, 'template_critical_path' ) );
		$this->assertSame( 5, $this->points( $r, 'template_already_outdated' ), 'Capped at 30 for templates in total (20 + 5 + 5).' );
		$this->assertSame( 0, $this->points( $r, 'template_source_changed' ) );

		add_filter(
			'monomi_evidence_caps',
			static function ( $caps ) {
				$caps['templates'] = 10;
				return $caps;
			}
		);
		$r = $this->scorer->score( $this->ctx(), $this->templates( array( 'outdated_after_update' => 10 ) ) );
		$this->assertSame( 10, $this->points( $r, 'template_outdated_after_update' ) );
		remove_all_filters( 'monomi_evidence_caps' );
	}

	public function test_incomplete_template_evidence_adds_nothing() {
		$base = $this->scorer->score( $this->ctx() );
		foreach ( array( 'error', 'pending', 'skipped' ) as $status ) {
			$r = $this->scorer->score( $this->ctx(), $this->templates( array( 'outdated_after_update' => 3 ), $status ) );
			$this->assertSame( $base['score'], $r['score'], $status );
		}
	}

	private function code( array $signals, $status = 'complete', $removed = 0 ) {
		return array(
			'code' => array(
				'status'         => $status,
				'signals'        => $signals,
				'removed_public' => $removed,
			),
		);
	}

	public function test_code_usages_add_points_up_to_the_cap_and_raise_confidence() {
		$base = $this->scorer->score( $this->ctx() );
		$r    = $this->scorer->score( $this->ctx(), $this->code( array( 'removed_used' => 1 ) ) );
		$this->assertSame( self::combined( $base['score'], 25 ), $r['score'] );
		$this->assertSame( 'high', $r['confidence'] );
		$this->assertSame( 'high', $r['confidence_floor'] );
		$this->assertContains( 'code_removed_used', $this->ids( $r ) );

		$r = $this->scorer->score(
			$this->ctx(),
			$this->code( array( 'removed_used' => 3, 'hook_removed_used' => 5, 'signature_used' => 1 ), 'complete', 40 )
		);
		$this->assertSame( self::combined( $base['score'], 60 ), $r['score'], 'Code signals are capped at 60 together.' );
		$this->assertSame( 60, $r['groups']['code'] );
		$this->assertNotContains( 'code_no_usage', $this->ids( $r ) );
	}

	public function test_code_without_usage_lowers_score_and_sets_medium_floor() {
		$base = $this->scorer->score( $this->ctx( array( 'changelog_available' => false ) ) );
		$r    = $this->scorer->score( $this->ctx( array( 'changelog_available' => false ) ), $this->code( array(), 'complete', 25 ) );
		$this->assertSame( self::combined( $base['score'], 5 ) - 5, $r['score'], 'API churn +5 is combined; no usage −5 is taken off after.' );
		$this->assertSame( -5, $r['groups']['negative'] );
		$this->assertSame( 'low', $base['confidence'] );
		$this->assertSame( 'medium', $r['confidence'] );
		$ids = $this->ids( $r );
		$this->assertContains( 'code_no_usage', $ids );
		$this->assertContains( 'code_api_churn', $ids );
	}

	public function test_possible_usage_withholds_the_no_use_discount() {
		$base = $this->scorer->score( $this->ctx( array( 'changelog_available' => false ) ) );
		$r    = $this->scorer->score( $this->ctx( array( 'changelog_available' => false ) ), $this->code( array( 'possible' => 2 ), 'complete', 25 ) );
		$this->assertSame( self::combined( $base['score'], 5 ), $r['score'] );
		$this->assertSame( 0, $r['groups']['negative'] );
		$this->assertNotContains( 'code_no_usage', $this->ids( $r ) );
		$this->assertContains( 'code_possible_usage', $this->ids( $r ) );
		$this->assertSame( 'medium', $r['confidence'] );
	}

	public function test_breaking_upgrade_notice_adds_points() {
		$plain  = $this->scorer->score( $this->ctx() );
		$notice = $this->scorer->score( $this->ctx( array( 'upgrade_breaking' => true ) ) );
		$this->assertSame( 12, $this->points( $notice, 'upgrade_breaking' ) );
		$this->assertNull( $this->points( $plain, 'upgrade_breaking' ) );
		$this->assertGreaterThan( $plain['score'], $notice['score'] );
	}

	public function test_unfinished_code_diff_adds_nothing() {
		$base = $this->scorer->score( $this->ctx() );
		foreach ( array( 'skipped', 'failed', 'partial', 'running' ) as $status ) {
			$r = $this->scorer->score( $this->ctx(), $this->code( array( 'removed_used' => 2 ), $status ) );
			$this->assertSame( $base['score'], $r['score'], $status );
			$this->assertNull( $r['confidence_floor'] );
		}
	}

	public function test_kinds_combine_below_100_and_keep_their_order() {
		$big = $this->ctx(
			array(
				'new_version'       => '10.0.0',
				'category'          => 'ecommerce',
				'versions_in_range' => 20,
			)
		);
		$templates = $this->templates( array( 'outdated_after_update' => 5, 'critical' => 1 ) );
		$code      = $this->code( array( 'removed_used' => 2 ) );

		$change = $this->scorer->score( $big );
		$with_t = $this->scorer->score( $big, $templates );
		$all    = $this->scorer->score( $big, array_merge( $templates, $code ) );

		// 0.4.0 added these up to 5 + 35 + 15 + 10 + 25 + 50 = 140 → 100.
		$this->assertSame( self::combined( 55, 10, 25, 50 ), $all['score'] );
		$this->assertLessThan( 100, $all['score'] );
		$this->assertGreaterThan( $with_t['score'], $all['score'] );
		$this->assertGreaterThan( $change['score'], $with_t['score'] );
	}

	public function test_combine_adds_within_a_kind_and_takes_negatives_off_after() {
		$c = Rule_Scorer::combine(
			array(
				array( 'id' => 'base', 'points' => 5, 'source' => 'update' ),
				array( 'id' => 'version_major', 'points' => 35, 'source' => 'update' ),
				array( 'id' => 'risky_category', 'points' => 10, 'source' => 'update' ),
				array( 'id' => 'code_hook_removed_used', 'points' => 16, 'source' => 'code' ),
				array( 'id' => 'code_api_churn', 'points' => 4, 'source' => 'code' ),
				array( 'id' => 'code_no_usage', 'points' => -5, 'source' => 'code' ),
			)
		);
		$this->assertSame( 40, $c['groups']['change'] );
		$this->assertSame( 10, $c['groups']['site'] );
		$this->assertSame( 20, $c['groups']['code'] );
		$this->assertSame( -5, $c['groups']['negative'] );
		$this->assertSame( self::combined( 40, 10, 20 ) - 5, $c['score'] );

		$this->assertSame( 'site', Rule_Scorer::group( array( 'id' => 'dependents', 'source' => 'update' ) ) );
		$this->assertSame( 'change', Rule_Scorer::group( array( 'id' => 'tested_older' ) ) );
		$this->assertSame( 'forum', Rule_Scorer::group( array( 'id' => 'forum_spike', 'source' => 'forum' ) ) );
		$this->assertSame( 0, Rule_Scorer::combine( array( array( 'id' => 'code_no_usage', 'points' => -5, 'source' => 'code' ) ) )['score'] );
	}

	public function test_rule_score_is_filterable() {
		add_filter(
			'monomi_rule_score',
			static function ( $score, $groups ) {
				return array_sum( array_filter( $groups ) ); // Back to adding up.
			},
			10,
			2
		);
		$r = $this->scorer->score( $this->ctx( array( 'new_version' => '2.0.0' ) ), $this->code( array( 'removed_used' => 1 ) ) );
		remove_all_filters( 'monomi_rule_score' );
		$this->assertSame( 5 + 35 + 25, $r['score'] );
	}

	public function test_finish_rescoring_matches_score() {
		$ctx      = $this->ctx( array( 'new_version' => '2.0.0', 'category' => 'cache' ) );
		$evidence = array_merge( $this->templates( array( 'outdated_after_update' => 2 ) ), $this->code( array( 'hook_removed_used' => 1 ) ) );
		$r        = $this->scorer->score( $ctx, $evidence );
		$base       = array_values(
			array_filter(
				$r['signals'],
				static function ( $s ) {
					return 'update' === $s['source'];
				}
			)
		);
		$again    = $this->scorer->finish( $base, $evidence, true, false, false );
		$this->assertSame( $r['score'], $again['score'] );
		$this->assertSame( $r['signals'], $again['signals'] );
		$this->assertSame( $r['confidence'], $again['confidence'] );
	}

	private function forum( array $over = array() ) {
		return array(
			'forum' => array_merge(
				array(
					'status'         => 'complete',
					'threads'        => 6,
					'days_after'     => 10.0,
					'topics_after'   => 8,
					'bugs_after'     => 4,
					'mentions_after' => 0,
					'per_day_before' => 0.1,
					'comparable'     => true,
					'ratio'          => 1.0,
					'early'          => false,
				),
				$over
			),
		);
	}

	private function forum_signal( array $r, $id ) {
		foreach ( $r['signals'] as $signal ) {
			if ( $id === $signal['id'] ) {
				return $signal;
			}
		}
		return null;
	}

	public function test_forum_reports_are_compared_with_the_forum_volume() {
		// Quiet forum: 6 threads in two months → about 0.3 bug-like topics in 10 days; 4 is more.
		$quiet = $this->scorer->score( $this->ctx(), $this->forum() );
		$this->assertEqualsWithDelta( 0.3, Rule_Scorer::expected_bug_reports( $this->forum()['forum'], 30 ), 0.01 );
		$signal = $this->forum_signal( $quiet, 'forum_regressions' );
		$this->assertNotNull( $signal );
		$this->assertSame( 9, $signal['points'] ); // Counted from the 2nd report: (4 − 2 + 1) × 3.
		$this->assertSame( array( 4, '0.3' ), $signal['args'] );
		$this->assertStringContainsString( 'more than usual', $signal['message'] );

		// Busy forum (WooCommerce-like: 125 threads in two months): 4 is fewer than the usual 6.
		$busy = $this->scorer->score( $this->ctx(), $this->forum( array( 'threads' => 125 ) ) );
		$this->assertNull( $this->forum_signal( $busy, 'forum_regressions' ) );
		$usual = $this->forum_signal( $busy, 'forum_regressions_usual' );
		$this->assertSame( 0, $usual['points'] );
		$this->assertSame( array( 4, '6.1' ), $usual['args'] );
		$this->assertNull( $busy['confidence_cap'] );

		// Busy forum with many more reports than usual: counted from mean + one standard deviation.
		$many = $this->scorer->score( $this->ctx(), $this->forum( array( 'threads' => 125, 'bugs_after' => 12 ) ) );
		$this->assertSame( 3 * ( 12 - 9 + 1 ), $this->forum_signal( $many, 'forum_regressions' )['points'] ); // ceil(6.1 + 2.5) = 9.

		// Topics per day before the release count when higher than the thread count says.
		$this->assertEqualsWithDelta( 3.0, Rule_Scorer::expected_bug_reports( $this->forum( array( 'per_day_before' => 1.0 ) )['forum'], 30 ), 0.01 );
		$this->assertEqualsWithDelta( 0.0, Rule_Scorer::expected_bug_reports( $this->forum( array( 'threads' => null, 'comparable' => false ) )['forum'], 30 ), 0.01 );
	}

	public function test_forum_mentions_count_whatever_the_volume() {
		$r = $this->scorer->score( $this->ctx(), $this->forum( array( 'threads' => 125, 'mentions_after' => 1 ) ) );
		$this->assertSame( 5, $this->forum_signal( $r, 'forum_mentions_installed' )['points'] );
		$this->assertNull( $this->forum_signal( $r, 'forum_regressions' ) );
	}

	public function test_single_report_in_a_quiet_forum_caps_confidence() {
		$r = $this->scorer->score( $this->ctx(), $this->forum( array( 'bugs_after' => 1, 'threads' => 3 ) ) );
		$this->assertNotNull( $this->forum_signal( $r, 'forum_regressions_few' ) );
		$this->assertSame( 'medium', $r['confidence_cap'] );

		$r = $this->scorer->score( $this->ctx(), $this->forum( array( 'bugs_after' => 1, 'threads' => 125 ) ) );
		$this->assertNotNull( $this->forum_signal( $r, 'forum_regressions_usual' ) );
		$this->assertNull( $r['confidence_cap'] );
	}

	public function test_forum_regressions_message_of_older_results() {
		$this->assertStringNotContainsString( 'usual', Rule_Scorer::message( 'forum_regressions', array( 3 ) ) );
	}

	public function test_routine_major_versions_weigh_less() {
		$ctx = $this->ctx( array( 'current_version' => '28.9', 'new_version' => '29.0' ) );
		$this->assertSame( 35, $this->points( $this->scorer->score( $ctx ), 'version_major' ) );

		$r = $this->scorer->score( array_merge( $ctx, array( 'versioning' => 'decimal' ) ) );
		$this->assertNull( $this->points( $r, 'version_major' ) );
		$this->assertSame( 15, $this->points( $r, 'version_major_routine' ) );
		$this->assertSame( 5 + 15, $r['score'] );
		$this->assertStringContainsString( 'x.9', Rule_Scorer::message( 'version_major_routine', array( '28.9', '29.0', 'decimal' ) ) );

		$r = $this->scorer->score( $this->ctx( array( 'current_version' => '2025.12', 'new_version' => '2026.1', 'versioning' => 'calendar' ) ) );
		$this->assertSame( 15, $this->points( $r, 'version_major_routine' ) );
		$this->assertStringContainsString( 'by year', Rule_Scorer::message( 'version_major_routine', array( '2025.12', '2026.1', 'calendar' ) ) );

		// Minor and patch changes are not affected.
		$r = $this->scorer->score( $this->ctx( array( 'new_version' => '1.3.0', 'versioning' => 'decimal' ) ) );
		$this->assertSame( 12, $this->points( $r, 'version_minor' ) );
	}
}
