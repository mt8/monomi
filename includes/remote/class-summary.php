<?php
/**
 * The summary a site gives to a remote management tool: one short row per pending plugin
 * update.
 *
 * Evidence (files, lines, forum topics) stays on the site. The format does not depend on the
 * tool that reads it.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Remote;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the summary.
 */
class Summary {

	/**
	 * Version of the format. Raised only when a reader of the older format would misread it;
	 * added keys do not raise it.
	 */
	const FORMAT = 1;

	const MAX_ITEMS   = 300;
	const MAX_REASONS = 3;

	/**
	 * The summary for rows of Analyzer::list_scores().
	 *
	 * @param array  $rows           Rows.
	 * @param bool   $ai_available   Whether an AI provider is configured on this site.
	 * @param string $monomi_version Monomi's version.
	 * @param int    $now            Current time.
	 * @return array
	 */
	public static function build( array $rows, $ai_available, $monomi_version, $now ) {
		$items = array();
		foreach ( array_slice( $rows, 0, self::MAX_ITEMS ) as $row ) {
			if ( is_array( $row ) && isset( $row['slug'] ) ) {
				$items[] = self::item( $row );
			}
		}
		return array(
			'format'       => self::FORMAT,
			'monomi'       => (string) $monomi_version,
			'ai_available' => (bool) $ai_available,
			'generated_at' => (int) $now,
			'items'        => $items,
		);
	}

	/**
	 * One row.
	 *
	 * @param array $row Row of Analyzer::list_scores().
	 * @return array
	 */
	public static function item( array $row ) {
		$result = isset( $row['result'] ) && is_array( $row['result'] ) ? $row['result'] : null;
		$item   = array(
			'slug'   => (string) $row['slug'],
			'name'   => isset( $row['name'] ) ? (string) $row['name'] : (string) $row['slug'],
			'from'   => isset( $row['current_version'] ) ? (string) $row['current_version'] : '',
			'to'     => isset( $row['new_version'] ) ? (string) $row['new_version'] : '',
			'status' => 'none',
			'stale'  => ! empty( $row['stale'] ),
		);
		if ( ! $result ) {
			return $item;
		}
		$item['status']         = isset( $result['status'] ) && 'partial' === $result['status'] ? 'partial' : 'complete';
		$item['score']          = isset( $result['score'] ) ? (int) $result['score'] : 0;
		$item['level']          = isset( $result['level'] ) ? (string) $result['level'] : '';
		$item['confidence']     = isset( $result['confidence'] ) ? (string) $result['confidence'] : '';
		$item['urgent']         = isset( $result['urgency'] ) && 'normal' !== $result['urgency'];
		$item['recommendation'] = isset( $result['recommendation'] ) ? (string) $result['recommendation'] : '';
		$item['ai_status']      = isset( $result['ai_status'] ) ? (string) $result['ai_status'] : '';
		$item['analyzed_at']    = isset( $result['analyzed_at'] ) ? (int) $result['analyzed_at'] : 0;
		$item['reasons']        = self::reasons( $result );
		return $item;
	}

	/**
	 * The reasons that weigh most: the AI's summary, then the rule signals with the most points.
	 *
	 * @param array $result Result.
	 * @return string[]
	 */
	private static function reasons( array $result ) {
		$signals = array();
		foreach ( isset( $result['rule_signals'] ) && is_array( $result['rule_signals'] ) ? $result['rule_signals'] : array() as $signal ) {
			if ( is_array( $signal ) && ! empty( $signal['message'] ) && isset( $signal['points'] ) && (int) $signal['points'] > 0 ) {
				$signals[] = $signal;
			}
		}
		usort(
			$signals,
			static function ( $a, $b ) {
				return (int) $b['points'] <=> (int) $a['points'];
			}
		);
		$reasons = array();
		foreach ( array_slice( $signals, 0, self::MAX_REASONS ) as $signal ) {
			$reasons[] = sprintf( '%s (+%d)', (string) $signal['message'], (int) $signal['points'] );
		}
		if ( isset( $result['ai']['summary'] ) && is_string( $result['ai']['summary'] ) && '' !== $result['ai']['summary'] ) {
			array_unshift( $reasons, 'AI: ' . $result['ai']['summary'] );
		}
		return $reasons;
	}
}
