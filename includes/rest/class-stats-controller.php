<?php
/**
 * REST: vbfc/v1/stats.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare\Rest;

use VideoBlockForCloudflare\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * Stats controller.
 */
final class Stats_Controller {

	const NAMESPACE = 'vbfc/v1';

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/stats',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_stats' ),
					'permission_callback' => array( $this, 'permissions_check' ),
					'args'                => array(
						'period'  => array(
							'type'              => 'integer',
							'enum'              => Stats::PERIODS,
							'default'           => 7,
							'sanitize_callback' => 'absint',
						),
						'uid'     => array(
							'type'    => 'string',
							'pattern' => '^([a-fA-F0-9]{32})?$',
							'default' => '',
						),
						'refresh' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
	}

	/**
	 * Permission check.
	 *
	 * @return bool|\WP_Error
	 */
	public function permissions_check() {
		if ( current_user_can( 'upload_files' ) ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to view video stats.', 'video-block-for-cloudflare' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * GET /stats.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_stats( \WP_REST_Request $request ) {
		$refresh = (bool) $request->get_param( 'refresh' ) && current_user_can( 'manage_options' );
		$stats   = Stats::get( (int) $request->get_param( 'period' ), strtolower( (string) $request->get_param( 'uid' ) ), $refresh );
		return rest_ensure_response( $stats );
	}
}
