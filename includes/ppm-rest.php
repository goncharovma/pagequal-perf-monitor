<?php
/**
 * REST API for the admin UI.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Capability check for every route.
 *
 * @return bool
 */
function ppm_rest_permission() {
	return current_user_can( PPM_CAPABILITY );
}

/**
 * Register routes.
 */
function ppm_register_rest_routes() {
	$list_args = array(
		'hours'       => array(
			'type'    => 'integer',
			'default' => 24,
		),
		'group'       => array(
			'type'    => 'string',
			'default' => 'url',
			'enum'    => array( 'url', 'path' ),
		),
		'order'       => array(
			'type'    => 'string',
			'default' => 'worst_ms',
			'enum'    => array( 'worst_ms', 'avg_ms', 'hits', 'last_seen' ),
		),
		'context'     => array(
			'type'    => 'string',
			'default' => '',
		),
		'audience'    => array(
			'type'    => 'string',
			'default' => '',
			'enum'    => array( '', 'human', 'bot' ),
		),
		'object_type' => array(
			'type'    => 'string',
			'default' => '',
		),
		'category_id' => array(
			'type'    => 'integer',
			'default' => 0,
		),
		'min_ms'      => array(
			'type'    => 'integer',
			'default' => 0,
		),
		'limit'       => array(
			'type'    => 'integer',
			'default' => 50,
		),
		'component'   => array(
			'type'    => 'string',
			'default' => '',
		),
	);

	register_rest_route(
		PPM_REST_NAMESPACE,
		'/overview',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => 'ppm_rest_permission',
			'callback'            => 'ppm_rest_overview',
			'args'                => $list_args,
		)
	);

	register_rest_route(
		PPM_REST_NAMESPACE,
		'/requests',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => 'ppm_rest_permission',
			'callback'            => 'ppm_rest_requests',
			'args'                => array_merge(
				$list_args,
				array(
					'group_key' => array(
						'type'     => 'string',
						'required' => true,
					),
				)
			),
		)
	);

	register_rest_route(
		PPM_REST_NAMESPACE,
		'/request/(?P<id>\d+)',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => 'ppm_rest_permission',
			'callback'            => 'ppm_rest_request_detail',
			'args'                => array(
				'id' => array(
					'type'     => 'integer',
					'required' => true,
				),
			),
		)
	);

	register_rest_route(
		PPM_REST_NAMESPACE,
		'/settings',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'permission_callback' => 'ppm_rest_permission',
			'callback'            => 'ppm_rest_save_settings',
		)
	);

	register_rest_route(
		PPM_REST_NAMESPACE,
		'/deep',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'permission_callback' => 'ppm_rest_permission',
			'callback'            => 'ppm_rest_toggle_deep',
			'args'                => array(
				'enable' => array(
					'type'    => 'boolean',
					'default' => true,
				),
			),
		)
	);

	register_rest_route(
		PPM_REST_NAMESPACE,
		'/loader',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'permission_callback' => 'ppm_rest_permission',
			'callback'            => 'ppm_rest_toggle_loader',
			'args'                => array(
				'install' => array(
					'type'    => 'boolean',
					'default' => true,
				),
			),
		)
	);

	register_rest_route(
		PPM_REST_NAMESPACE,
		'/purge',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'permission_callback' => 'ppm_rest_permission',
			'callback'            => 'ppm_rest_purge',
			'args'                => array(
				'scope' => array(
					'type'    => 'string',
					'default' => 'old',
					'enum'    => array( 'old', 'all' ),
				),
			),
		)
	);

	register_rest_route(
		PPM_REST_NAMESPACE,
		'/compare',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => 'ppm_rest_permission',
			'callback'            => 'ppm_rest_compare',
			'args'                => array_merge(
				$list_args,
				array(
					'days'      => array(
						'type'    => 'integer',
						'default' => 7,
					),
					'dimension' => array(
						'type'    => 'string',
						'default' => 'url',
						'enum'    => array( 'url', 'path', 'object_type' ),
					),
				)
			),
		)
	);

	register_rest_route(
		PPM_REST_NAMESPACE,
		'/export',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => 'ppm_rest_permission',
			'callback'            => 'ppm_rest_export',
			'args'                => array_merge(
				$list_args,
				array(
					'format' => array(
						'type'    => 'string',
						'default' => 'html',
						'enum'    => array( 'csv', 'json', 'html' ),
					),
				)
			),
		)
	);

	register_rest_route(
		PPM_REST_NAMESPACE,
		'/alerts/test',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'permission_callback' => 'ppm_rest_permission',
			'callback'            => 'ppm_rest_alerts_test',
		)
	);
}
add_action( 'rest_api_init', 'ppm_register_rest_routes' );

/**
 * Build list args from a request.
 *
 * @param WP_REST_Request $request Request.
 * @return array<string, mixed>
 */
function ppm_rest_list_args( WP_REST_Request $request ) {
	return array(
		'hours'       => (int) $request->get_param( 'hours' ),
		'group'       => (string) $request->get_param( 'group' ),
		'order'       => (string) $request->get_param( 'order' ),
		'context'     => (string) $request->get_param( 'context' ),
		'audience'    => (string) $request->get_param( 'audience' ),
		'object_type' => (string) $request->get_param( 'object_type' ),
		'category_id' => (int) $request->get_param( 'category_id' ),
		'min_ms'      => (int) $request->get_param( 'min_ms' ),
		'limit'       => (int) $request->get_param( 'limit' ),
		'group_key'   => (string) $request->get_param( 'group_key' ),
		'component'   => (string) $request->get_param( 'component' ),
	);
}

/**
 * Summary + aggregated rows + current configuration.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function ppm_rest_overview( WP_REST_Request $request ) {
	$args = ppm_rest_list_args( $request );

	return rest_ensure_response(
		array(
			'summary'     => ppm_query_summary( $args ),
			'rows'        => ppm_query_url_rows( $args ),
			'timeseries'  => ppm_query_timeseries( $args ),
			'culprits'    => ppm_query_culprits( $args ),
			'filters'     => ppm_query_filter_options( $args ),
			'settings'    => ppm_settings( true ),
			'loader'      => ppm_loader_status(),
			'deep'        => ppm_is_deep_request(),
		)
	);
}

/**
 * Individual requests behind an aggregated row.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function ppm_rest_requests( WP_REST_Request $request ) {
	return rest_ensure_response(
		array( 'rows' => ppm_query_requests( ppm_rest_list_args( $request ) ) )
	);
}

/**
 * Full detail for one request.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function ppm_rest_request_detail( WP_REST_Request $request ) {
	$detail = ppm_query_request_detail( (int) $request->get_param( 'id' ) );

	if ( null === $detail ) {
		return new WP_Error( 'ppm_not_found', ppm__( 'Record not found.' ), array( 'status' => 404 ) );
	}

	return rest_ensure_response( $detail );
}

/**
 * Persist settings.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function ppm_rest_save_settings( WP_REST_Request $request ) {
	$patch = $request->get_param( 'settings' );
	if ( ! is_array( $patch ) ) {
		$patch = (array) $request->get_json_params();
	}

	return rest_ensure_response( array( 'settings' => ppm_update_settings( $patch ) ) );
}

/**
 * Enable or disable deep profiling for the current browser.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function ppm_rest_toggle_deep( WP_REST_Request $request ) {
	$enable = (bool) $request->get_param( 'enable' );
	$expires = $enable ? time() + HOUR_IN_SECONDS : time() - HOUR_IN_SECONDS;

	setcookie(
		PPM_DEEP_COOKIE,
		$enable ? ppm_deep_token() : '',
		array(
			'expires'  => $expires,
			'path'     => '/',
			'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		)
	);

	return rest_ensure_response(
		array(
			'enabled'    => $enable,
			'expires_at' => $enable ? $expires : 0,
			'loader'     => ppm_loader_status(),
		)
	);
}

/**
 * Install or remove the mu-plugin loader.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function ppm_rest_toggle_loader( WP_REST_Request $request ) {
	$install = (bool) $request->get_param( 'install' );
	$result  = $install ? ppm_loader_install() : ppm_loader_uninstall();

	if ( is_wp_error( $result ) ) {
		$result->add_data( array( 'status' => 500 ) );
		return $result;
	}

	return rest_ensure_response( array( 'loader' => ppm_loader_status() ) );
}

/**
 * Delete collected records.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function ppm_rest_purge( WP_REST_Request $request ) {
	$scope   = (string) $request->get_param( 'scope' );
	$deleted = 'all' === $scope ? ppm_purge_all_records() : ppm_purge_old_records();

	return rest_ensure_response(
		array(
			'deleted' => $deleted,
			'scope'   => $scope,
		)
	);
}

/**
 * Period comparison: current window vs previous window of equal length.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function ppm_rest_compare( WP_REST_Request $request ) {
	$args               = ppm_rest_list_args( $request );
	$args['days']       = (int) $request->get_param( 'days' );
	$args['dimension']  = (string) $request->get_param( 'dimension' );

	return rest_ensure_response( ppm_query_compare( $args ) );
}

/**
 * Downloadable report (CSV / JSON / HTML) as JSON envelope for the admin UI.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function ppm_rest_export( WP_REST_Request $request ) {
	$args    = ppm_rest_list_args( $request );
	$format  = (string) $request->get_param( 'format' );
	$payload = ppm_export_payload( $args );
	$stamp   = gmdate( 'Ymd-His' );
	$site    = sanitize_title( wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'site' );

	if ( 'csv' === $format ) {
		return rest_ensure_response(
			array(
				'filename' => "ppm-{$site}-{$stamp}.csv",
				'mime'     => 'text/csv; charset=utf-8',
				'content'  => ppm_export_csv( $payload ),
			)
		);
	}

	if ( 'json' === $format ) {
		return rest_ensure_response(
			array(
				'filename' => "ppm-{$site}-{$stamp}.json",
				'mime'     => 'application/json; charset=utf-8',
				'content'  => wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			)
		);
	}

	return rest_ensure_response(
		array(
			'filename' => "ppm-{$site}-{$stamp}.html",
			'mime'     => 'text/html; charset=utf-8',
			'content'  => ppm_export_html( $payload ),
		)
	);
}

/**
 * Force an alert evaluation (respects channels; skips cooldown).
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function ppm_rest_alerts_test( WP_REST_Request $request ) {
	unset( $request );

	return rest_ensure_response( ppm_alerts_evaluate( true ) );
}
