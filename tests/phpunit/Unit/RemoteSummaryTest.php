<?php
/**
 * Unit tests for the summary given to remote management tools.
 *
 * @package MT8\Monomi
 */

use MT8\Monomi\Remote\Summary;
use PHPUnit\Framework\TestCase;

/**
 * Summary: short rows, without evidence.
 */
class RemoteSummaryTest extends TestCase {

	/**
	 * A row of Analyzer::list_scores().
	 *
	 * @param array $result Result overrides, or an empty array for "not analyzed".
	 * @return array
	 */
	private function row( array $result = array() ) {
		return array(
			'slug'            => 'woocommerce',
			'file'            => 'woocommerce/woocommerce.php',
			'name'            => 'WooCommerce',
			'current_version' => '9.0.0',
			'new_version'     => '10.0.0',
			'stale'           => false,
			'job'             => null,
			'result'          => $result ? array_merge(
				array(
					'status'         => 'complete',
					'score'          => 72,
					'level'          => 'high',
					'confidence'     => 'medium',
					'urgency'        => 'security',
					'recommendation' => 'staging',
					'ai_status'      => 'ok',
					'analyzed_at'    => 1700000000,
					'ai'             => array( 'summary' => 'Templates were rewritten.' ),
					'rule_signals'   => array(
						array(
							'id'      => 'a',
							'points'  => 5,
							'message' => 'Small',
						),
						array(
							'id'      => 'b',
							'points'  => 40,
							'message' => 'Removed function is used',
						),
						array(
							'id'      => 'c',
							'points'  => -5,
							'message' => 'Negative',
						),
						array(
							'id'      => 'd',
							'points'  => 20,
							'message' => 'Major version',
						),
						array(
							'id'      => 'e',
							'points'  => 10,
							'message' => 'Outdated template',
						),
					),
					'evidence'       => array( 'code' => array( 'usages' => array( array( 'file' => 'functions.php' ) ) ) ),
				),
				$result
			) : null,
		);
	}

	public function test_item_is_short_and_keeps_evidence_on_the_site() {
		$payload = Summary::build( array( $this->row( array( 'status' => 'complete' ) ) ), true, '1.1.0', 1700000100 );
		$item    = $payload['items'][0];

		$this->assertSame( 1, $payload['format'] );
		$this->assertSame( '1.1.0', $payload['monomi'] );
		$this->assertTrue( $payload['ai_available'] );
		$this->assertSame( 72, $item['score'] );
		$this->assertSame( 'high', $item['level'] );
		$this->assertTrue( $item['urgent'] );
		$this->assertSame( '9.0.0', $item['from'] );
		$this->assertSame( '10.0.0', $item['to'] );
		$this->assertArrayNotHasKey( 'evidence', $item );
		$this->assertArrayNotHasKey( 'rule_signals', $item );
		$this->assertSame(
			array( 'AI: Templates were rewritten.', 'Removed function is used (+40)', 'Major version (+20)', 'Outdated template (+10)' ),
			$item['reasons']
		);
	}

	public function test_unanalyzed_and_partial_rows() {
		$payload = Summary::build( array( $this->row(), $this->row( array( 'status' => 'partial' ) ) ), false, '1.1.0', 1 );

		$this->assertSame( 'none', $payload['items'][0]['status'] );
		$this->assertArrayNotHasKey( 'score', $payload['items'][0] );
		$this->assertSame( 'partial', $payload['items'][1]['status'] );
	}

	public function test_reasons_without_ai_and_urgency() {
		$item = Summary::item(
			$this->row(
				array(
					'urgency'      => 'normal',
					'ai'           => null,
					'rule_signals' => array(
						array(
							'points'  => 0,
							'message' => 'No points',
						),
						array(
							'points' => 8,
						),
						'not a signal',
						array(
							'points'  => 3,
							'message' => 'Only one',
						),
					),
				)
			)
		);

		$this->assertFalse( $item['urgent'] );
		$this->assertSame( array( 'Only one (+3)' ), $item['reasons'] );
	}

	public function test_stale_flag_and_missing_name() {
		$row          = $this->row( array( 'status' => 'complete' ) );
		$row['stale'] = true;
		unset( $row['name'] );
		$item = Summary::item( $row );

		$this->assertTrue( $item['stale'] );
		$this->assertSame( 'woocommerce', $item['name'] );
	}

	public function test_build_skips_what_is_not_a_row_and_caps_the_list() {
		$rows = array( 'not a row', array( 'name' => 'No slug' ) );
		for ( $i = 0; $i < Summary::MAX_ITEMS + 5; $i++ ) {
			$row         = $this->row();
			$row['slug'] = 'plugin-' . $i;
			$rows[]      = $row;
		}
		$payload = Summary::build( $rows, false, '1.2.0', 1 );

		$this->assertFalse( $payload['ai_available'] );
		$this->assertCount( Summary::MAX_ITEMS - 2, $payload['items'], 'The cap counts rows as given, before invalid ones are dropped.' );
		$this->assertSame( 'plugin-0', $payload['items'][0]['slug'] );
	}

	public function test_summary_is_json_safe_and_has_the_documented_keys() {
		$payload = Summary::build( array( $this->row( array( 'status' => 'complete' ) ) ), true, '1.2.0', 1 );
		$decoded = json_decode( (string) json_encode( $payload ), true );

		$this->assertSame( $payload, $decoded );
		$this->assertSame( array( 'format', 'monomi', 'ai_available', 'generated_at', 'items' ), array_keys( $payload ) );
		$this->assertSame(
			array( 'slug', 'name', 'from', 'to', 'status', 'stale', 'score', 'level', 'confidence', 'urgent', 'recommendation', 'ai_status', 'analyzed_at', 'reasons' ),
			array_keys( $payload['items'][0] )
		);
	}
}
