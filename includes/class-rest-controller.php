<?php
/**
 * REST API: monomi/v1/scores (GET), monomi/v1/summary (GET), monomi/v1/analyze (POST), monomi/v1/jobs/{id} (GET),
 * monomi/v1/jobs/{id}/run (POST), monomi/v1/templates (GET), monomi/v1/suggest/preview (POST),
 * monomi/v1/suggest (POST).
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

/**
 * REST routes.
 */
class Rest_Controller {

	const NAMESPACE_V1 = 'monomi/v1';

	/**
	 * Registers routes.
	 *
	 * @return void
	 */
	public static function register() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/scores',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_scores' ),
				'permission_callback' => array( self::class, 'permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/summary',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_summary' ),
				'permission_callback' => array( self::class, 'permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/analyze',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'analyze' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => array(
					'slug'  => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => array( self::class, 'sanitize_slug' ),
					),
					'force' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'ai'    => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'deep'  => array(
						'type'        => 'boolean',
						'default'     => true,
						'description' => 'Collect evidence (template overrides, code diff and usages, reports in the WordPress.org support forum).',
					),
					'skip'  => array(
						'type'        => 'array',
						'items'       => array(
							'type' => 'string',
							'enum' => array( 'templates', 'code', 'forum' ),
						),
						'default'     => array(),
						'description' => 'Evidence kinds not to collect.',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/jobs/(?P<id>[a-z0-9]+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_job' ),
				'permission_callback' => array( self::class, 'permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/jobs/(?P<id>[a-z0-9]+)/run',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'run_job' ),
				'permission_callback' => array( self::class, 'permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/templates',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_templates' ),
				'permission_callback' => array( self::class, 'permission' ),
			)
		);
		$usage_args = array(
			'slug'  => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => array( self::class, 'sanitize_slug' ),
			),
			'usage' => array(
				'type'        => 'integer',
				'required'    => true,
				'description' => 'Index of the usage in evidence.code.usages of the latest result.',
			),
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/suggest/preview',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'suggest_preview' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => $usage_args,
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/suggest',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'suggest' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => $usage_args + array(
					'token'           => array(
						'type'        => 'string',
						'description' => 'Optional: the token of a preview. When given, nothing is sent unless the lines are still the ones of that preview.',
					),
					'confirm_secrets' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Send lines that look like they hold a password or key (the request is refused with monomi_fix_secrets otherwise).',
					),
				),
			)
		);
	}

	/**
	 * Permission callback. Cookie-authenticated requests are nonce-checked by core (X-WP-Nonce).
	 *
	 * @return bool|\WP_Error
	 */
	public static function permission() {
		if ( Plugin::current_user_can_use() ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'monomi' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Sanitizes a plugin slug (allows dots and underscores used by some plugins).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function sanitize_slug( $value ) {
		return preg_replace( '/[^A-Za-z0-9_\-.]/', '', (string) $value );
	}

	/**
	 * GET /scores.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_scores() {
		$analyzer = Plugin::analyzer();
		return rest_ensure_response(
			array(
				'ai_available' => $analyzer->ai_available(),
				'items'        => $analyzer->list_scores(),
			)
		);
	}

	/**
	 * GET /summary: one short row per pending update, without evidence, in the format remote
	 * management tools read (Remote\Summary).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_summary() {
		$summary = Remote\Handler::summary();
		if ( isset( $summary['error'] ) ) {
			return new \WP_Error( 'monomi_summary_failed', __( 'The scores could not be read.', 'monomi' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( $summary );
	}

	/**
	 * POST /analyze.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function analyze( \WP_REST_Request $request ) {
		$result = Plugin::analyzer()->analyze(
			(string) $request['slug'],
			array(
				'force'  => (bool) $request['force'],
				'use_ai' => (bool) $request['ai'],
				'deep'   => (bool) $request['deep'],
				'skip'   => (array) $request['skip'],
			)
		);
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * GET /jobs/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_job( \WP_REST_Request $request ) {
		$analyzer = Plugin::analyzer();
		$job      = $analyzer->jobs()->get( (string) $request['id'] );
		if ( ! $job ) {
			return new \WP_Error( 'monomi_job_not_found', __( 'The job was not found. It may have finished or expired.', 'monomi' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( $analyzer->job_status( $job ) );
	}

	/**
	 * POST /jobs/{id}/run: runs one slice.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function run_job( \WP_REST_Request $request ) {
		$analyzer = Plugin::analyzer();
		$job      = $analyzer->run_job( (string) $request['id'] );
		return is_wp_error( $job ) ? $job : rest_ensure_response( $analyzer->job_status( $job ) );
	}

	/**
	 * GET /templates: template overrides of the active theme (local comparison only).
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_templates() {
		return rest_ensure_response(
			array(
				'theme'   => get_stylesheet(),
				'plugins' => Plugin::analyzer()->template_overrides(),
			)
		);
	}

	/**
	 * Builds the payload for a usage, after the checks every suggestion request needs.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	private static function suggest_request( \WP_REST_Request $request ) {
		$analyzer = Plugin::analyzer();
		$settings = $analyzer->store()->settings();
		if ( empty( $settings['ai_fix_suggestions'] ) ) {
			return new \WP_Error( 'monomi_fix_off', __( 'AI fix suggestions are turned off in the settings.', 'monomi' ), array( 'status' => 403 ) );
		}
		$result = $analyzer->store()->get( (string) $request['slug'] );
		if ( ! $result ) {
			return new \WP_Error( 'monomi_fix_not_found', __( 'This usage was not found. Analyze the plugin again.', 'monomi' ), array( 'status' => 404 ) );
		}
		// The capability for this kind of file is checked before anything is read or fetched.
		$index = (int) $request['usage'];
		$type  = isset( $result['evidence']['code']['usages'][ $index ]['component_type'] ) ? (string) $result['evidence']['code']['usages'][ $index ]['component_type'] : '';
		if ( '' !== $type && ! Fix_Suggester::allowed( $type ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to see the code of this file.', 'monomi' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return Fix_Suggester::request( $result, $index );
	}

	/**
	 * POST /suggest/preview: the exact lines that would be sent to the AI provider. Sends nothing.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function suggest_preview( \WP_REST_Request $request ) {
		$payload = self::suggest_request( $request );
		return is_wp_error( $payload ) ? $payload : rest_ensure_response( Fix_Suggester::preview( $payload ) );
	}

	/**
	 * POST /suggest: sends the lines around a usage to the AI provider and returns the suggestion
	 * with what was sent.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function suggest( \WP_REST_Request $request ) {
		$payload = self::suggest_request( $request );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		// With the token of a preview, what is sent must be what that preview showed.
		if ( null !== $request['token'] && ! hash_equals( $payload['token'], (string) $request['token'] ) ) {
			return new \WP_Error( 'monomi_fix_stale', __( 'The file has changed since you were shown these lines. Check them again.', 'monomi' ), array( 'status' => 409 ) );
		}
		// Lines that may hold a password or key are not sent until the user has seen them and agreed.
		if ( $payload['secrets'] && ! $request['confirm_secrets'] ) {
			return new \WP_Error(
				'monomi_fix_secrets',
				__( 'Nothing was sent: some of the lines around this usage look like they contain a password or key.', 'monomi' ),
				array(
					'status' => 409,
					'lines'  => $payload['secrets'],
				)
			);
		}
		$result = Plugin::suggester()->suggest( $payload, $payload['code'], get_user_locale() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// What was sent is returned with the answer, so it can be shown.
		$result['sent'] = $payload['sent'];
		return rest_ensure_response( Fix_Suggester::with_diff( $result ) );
	}
}
