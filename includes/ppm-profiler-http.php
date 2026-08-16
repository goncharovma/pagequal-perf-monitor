<?php
/**
 * Outbound HTTP profiler.
 *
 * Always-on and cheap: a handful of callbacks per request. External API calls made
 * during page generation are one of the most common causes of multi-second TTFB.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maximum recorded calls per request.
 */
const PPM_HTTP_MAX_ROWS = 60;

/**
 * Attach the HTTP hooks when enabled.
 */
function ppm_http_profiler_init() {
	if ( ! ppm_setting( 'http_profiling' ) ) {
		return;
	}

	add_filter( 'pre_http_request', 'ppm_http_on_start', PHP_INT_MAX, 3 );
	add_action( 'http_api_debug', 'ppm_http_on_finish', PHP_INT_MAX, 5 );
}

/**
 * Open a timing window for an outbound request.
 *
 * @param mixed                $preempt Short-circuit value from other plugins.
 * @param array<string, mixed> $args    Request args.
 * @param string               $url     Target URL.
 * @return mixed Unmodified $preempt.
 */
function ppm_http_on_start( $preempt, $args = array(), $url = '' ) {
	$state = &ppm_state();

	if ( empty( $state['active'] ) || ! empty( $state['finalizing'] ) ) {
		return $preempt;
	}

	$state['http_stack'][] = array(
		'url'    => (string) $url,
		'method' => isset( $args['method'] ) ? (string) $args['method'] : 'GET',
		'start'  => microtime( true ),
		'frames' => ppm_backtrace_frames( 24, 6 ),
	);

	return $preempt;
}

/**
 * Close the timing window and record the call.
 *
 * @param mixed  $response Response or WP_Error.
 * @param string $type     Debug type.
 * @param string $class    Transport class.
 * @param array  $args     Request args.
 * @param string $url      Target URL.
 */
function ppm_http_on_finish( $response, $type = '', $class = '', $args = array(), $url = '' ) {
	$state = &ppm_state();

	if ( empty( $state['active'] ) || ! empty( $state['finalizing'] ) ) {
		return;
	}
	if ( 'response' !== $type ) {
		return;
	}

	$pending = array_pop( $state['http_stack'] );
	$now     = microtime( true );
	$ms      = null === $pending ? 0.0 : ( $now - (float) $pending['start'] ) * 1000;

	$state['http_ms'] += $ms;

	if ( count( $state['http'] ) >= PPM_HTTP_MAX_ROWS ) {
		return;
	}

	$code = 0;
	$error = '';
	if ( is_wp_error( $response ) ) {
		$error = $response->get_error_message();
	} elseif ( is_array( $response ) ) {
		$code = (int) wp_remote_retrieve_response_code( $response );
	}

	$target = '' !== (string) $url ? (string) $url : ( null === $pending ? '' : (string) $pending['url'] );

	$state['http'][] = array(
		'url'    => substr( $target, 0, 500 ),
		'method' => null === $pending ? ( isset( $args['method'] ) ? (string) $args['method'] : 'GET' ) : (string) $pending['method'],
		'ms'     => round( $ms, 2 ),
		'code'   => $code,
		'error'  => substr( $error, 0, 300 ),
		'frames' => null === $pending ? array() : $pending['frames'],
		'open'   => false,
	);
}

/**
 * Record calls that never reached the transport (short-circuited by another plugin)
 * so their durations do not leak into the HTTP total.
 */
function ppm_http_profiler_stop() {
	$state = &ppm_state();

	if ( empty( $state['http_stack'] ) ) {
		return;
	}

	foreach ( $state['http_stack'] as $pending ) {
		if ( count( $state['http'] ) >= PPM_HTTP_MAX_ROWS ) {
			break;
		}
		$state['http'][] = array(
			'url'    => substr( (string) $pending['url'], 0, 500 ),
			'method' => (string) $pending['method'],
			'ms'     => 0,
			'code'   => 0,
			'error'  => 'request did not reach the transport (intercepted by another plugin or aborted)',
			'frames' => $pending['frames'],
			'open'   => true,
		);
	}

	$state['http_stack'] = array();

	usort(
		$state['http'],
		static function ( $a, $b ) {
			return $b['ms'] <=> $a['ms'];
		}
	);
}
