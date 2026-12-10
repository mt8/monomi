<?php
/**
 * What a remote management tool (MainWP and the like) can ask of this site: the summary of
 * the scores, and an analysis.
 *
 * This class knows no tool and checks no permission. An adapter (Mainwp_Child) or a route
 * (GET monomi/v1/summary) authenticates the caller in its own way, then calls it.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Remote;

use MT8\Monomi\Plugin;
use MT8\Monomi\Rest_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Tool-neutral requests.
 */
class Handler {

	/**
	 * Key under which adapters carry the request flag and the summary.
	 */
	const KEY = 'monomi';

	/**
	 * Seconds a "scores" request may spend on continuing evidence jobs.
	 */
	const ADVANCE_BUDGET = 20;

	/**
	 * Whether this site answers a remote management tool. Adapters ask before they answer; a
	 * site that says no looks to the tool like a site without Monomi. The REST API is not a
	 * tool's own channel and is not affected (it has its capability check).
	 *
	 * @param string $tool The tool, e.g. `mainwp`.
	 * @return bool
	 */
	public static function enabled( $tool ) {
		/**
		 * Filters whether Monomi answers a remote management tool on this site.
		 *
		 * @param bool   $enabled Default true.
		 * @param string $tool    The tool that asks, e.g. `mainwp`.
		 */
		return (bool) apply_filters( 'monomi_remote_enabled', true, (string) $tool );
	}

	/**
	 * The summary of the stored scores, or why there is none. Reads stored results only: no
	 * analysis, no AI call, no request. Never throws, so that it cannot break the caller's
	 * own exchange with its tool.
	 *
	 * @return array Summary (see Summary::build()), or `array( 'error' => 'monomi_failed' )`.
	 */
	public static function summary() {
		try {
			$analyzer = Plugin::analyzer();
			return Summary::build( $analyzer->list_scores(), $analyzer->ai_available(), \MT8\Monomi\VERSION, time() );
		} catch ( \Throwable $e ) {
			return array( 'error' => 'monomi_failed' );
		}
	}

	/**
	 * Runs an action, then returns the summary as it is afterwards.
	 *
	 * Actions:
	 * - `scores`: nothing but the summary; with `advance`, evidence jobs that are still
	 *   running are continued first.
	 * - `analyze`: analyzes the pending update of `slug` (`ai` false for no AI call, `force`
	 *   to analyze again when a result is stored).
	 *
	 * @param string $action Action.
	 * @param array  $args   {
	 *     Arguments, already unslashed.
	 *
	 *     @type string $slug    Plugin slug (analyze).
	 *     @type bool   $ai      Whether to call AI (analyze, default true).
	 *     @type bool   $force   Analyze again (analyze, default false).
	 *     @type bool   $advance Continue running evidence jobs (scores, default false).
	 * }
	 * @return array {
	 *     @type array       $summary The summary.
	 *     @type string|null $error   Why the action failed, as text; null when it did not. Either a
	 *                                message Monomi wrote for its users, or a fixed text: what an
	 *                                exception says (paths, internals) does not leave the site.
	 * }
	 */
	public static function handle( $action, array $args = array() ) {
		$error = null;
		try {
			$analyzer = Plugin::analyzer();
			if ( 'analyze' === $action ) {
				$result = $analyzer->analyze(
					Rest_Controller::sanitize_slug( isset( $args['slug'] ) && is_scalar( $args['slug'] ) ? $args['slug'] : '' ),
					array(
						'use_ai' => ! isset( $args['ai'] ) || ! empty( $args['ai'] ),
						'force'  => ! empty( $args['force'] ),
					)
				);
				if ( is_wp_error( $result ) ) {
					$error = $result->get_error_message();
				}
			} elseif ( 'scores' === $action && ! empty( $args['advance'] ) ) {
				self::advance( $analyzer );
			}
		} catch ( \Throwable $e ) {
			$error = __( 'Analysis failed', 'monomi' );
		}
		return array(
			'summary' => self::summary(),
			'error'   => $error,
		);
	}

	/**
	 * Runs the next slice of the evidence jobs that are still running, the way the Tools >
	 * Monomi screen does while it is open.
	 *
	 * @param \MT8\Monomi\Analyzer $analyzer Analyzer.
	 * @return void
	 */
	private static function advance( $analyzer ) {
		$deadline = microtime( true ) + self::ADVANCE_BUDGET;
		foreach ( $analyzer->list_scores() as $row ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			if ( ! empty( $row['job']['id'] ) ) {
				$analyzer->run_job( (string) $row['job']['id'], max( 1, $deadline - microtime( true ) ) );
			}
		}
	}
}
