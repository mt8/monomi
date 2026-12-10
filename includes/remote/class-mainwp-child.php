<?php
/**
 * Adapter for MainWP: answers the MainWP Dashboard through the MainWP Child plugin.
 *
 * Only the two filter names are MainWP's. MainWP Child checks the Dashboard's signature
 * before it fires them, so they need no authentication of their own; on a site without
 * MainWP Child they never fire. The request and the answer are the tool-neutral ones of
 * Handler.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Remote;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks into MainWP Child.
 */
class Mainwp_Child {

	/**
	 * Name of the tool, as given to the `monomi_remote_enabled` filter.
	 */
	const TOOL = 'mainwp';

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'mainwp_site_sync_others_data', array( self::class, 'sync' ), 10, 2 );
		add_filter( 'mainwp_child_extra_execution', array( self::class, 'execute' ), 10, 2 );
	}

	/**
	 * Regular sync: adds the summary when the Dashboard asked for it (`monomi` in the extra
	 * data of the sync).
	 *
	 * @param mixed $information Data returned to the Dashboard.
	 * @param mixed $data        Extra data of the sync request.
	 * @return mixed
	 */
	public static function sync( $information, $data ) {
		if ( is_array( $information ) && is_array( $data ) && ! empty( $data[ Handler::KEY ] ) && Handler::enabled( self::TOOL ) ) {
			$information[ Handler::KEY ] = Handler::summary();
		}
		return $information;
	}

	/**
	 * Requests the Dashboard sends on its own (`extra_execution`):
	 * - `monomi_action=scores` (`advance=1` also continues running evidence jobs),
	 * - `monomi_action=analyze` with `slug`, and optionally `ai=0` and `force=1`.
	 *
	 * The answer has the summary in `monomi` and, when the action failed, the reason in
	 * `monomi_error`.
	 *
	 * @param mixed $information Data returned to the Dashboard.
	 * @param mixed $post        The request ($_POST, slashed).
	 * @return mixed
	 */
	public static function execute( $information, $post ) {
		if ( ! is_array( $information ) || ! is_array( $post ) || empty( $post['monomi_action'] ) || ! is_string( $post['monomi_action'] ) ) {
			return $information;
		}
		if ( ! Handler::enabled( self::TOOL ) ) {
			return $information;
		}
		$answer = Handler::handle(
			sanitize_key( wp_unslash( $post['monomi_action'] ) ),
			array(
				'slug'    => isset( $post['slug'] ) && is_string( $post['slug'] ) ? wp_unslash( $post['slug'] ) : '',
				'ai'      => ! isset( $post['ai'] ) || '0' !== (string) $post['ai'],
				'force'   => ! empty( $post['force'] ),
				'advance' => ! empty( $post['advance'] ),
			)
		);
		if ( null !== $answer['error'] ) {
			$information['monomi_error'] = $answer['error'];
		}
		$information[ Handler::KEY ] = $answer['summary'];
		return $information;
	}
}
