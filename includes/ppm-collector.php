<?php
/**
 * Per-request collector: phase marks, request context, persistence decision.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sanitized HTTP request method.
 *
 * @return string
 */
function ppm_request_method() {
	$raw = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'get';
	$raw = strtoupper( $raw );
	$allowed = array( 'GET', 'POST', 'HEAD', 'PUT', 'PATCH', 'DELETE', 'OPTIONS' );

	return in_array( $raw, $allowed, true ) ? $raw : 'GET';
}

/**
 * Sanitized User-Agent header.
 *
 * @return string
 */
function ppm_user_agent() {
	if ( ! isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
		return '';
	}

	return sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) );
}

/**
 * Sanitized Referer header.
 *
 * @return string
 */
function ppm_http_referer() {
	if ( empty( $_SERVER['HTTP_REFERER'] ) ) {
		return '';
	}

	return esc_url_raw( wp_unslash( (string) $_SERVER['HTTP_REFERER'] ) );
}

/**
 * Request start timestamp from the server, when available.
 *
 * @return float|null
 */
function ppm_server_request_time_float() {
	if ( ! isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
		return null;
	}

	$raw = sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_TIME_FLOAT'] ) );

	return is_numeric( $raw ) ? (float) $raw : null;
}

/**
 * Signed deep-profile cookie value, or empty string.
 *
 * @return string
 */
function ppm_deep_cookie_value() {
	if ( empty( $_COOKIE[ PPM_DEEP_COOKIE ] ) ) {
		return '';
	}

	return sanitize_text_field( wp_unslash( (string) $_COOKIE[ PPM_DEEP_COOKIE ] ) );
}

/**
 * Shared mutable state for the current request.
 *
 * Callers must bind by reference: `$state = &ppm_state();`
 *
 * @return array<string, mixed>
 */
function &ppm_state() {
	static $state = null;

	if ( null === $state ) {
		$state = array(
			'active'       => false,
			'finalizing'   => false,
			'deep'         => false,
			'context'      => '',
			'marks'        => array(),
			'sql'          => array(),
			'sql_pending'  => null,
			'sql_slow'     => array(),
			'sql_groups'   => array(),
			'sql_count'    => 0,
			'sql_ms'       => 0.0,
			'sql_trace_fp' => array(),
			'http'         => array(),
			'http_stack'   => array(),
			'http_ms'      => 0.0,
			'hooks'        => array(),
			'hooks_on'     => false,
			'hook_open'    => null,
			'hook_fires'   => 0,
			'template'     => '',
			'object_type'  => '',
			'object_id'    => 0,
			'category_id'  => 0,
		);
	}

	return $state;
}

/**
 * Wall-clock start of the request, as early as PHP can report it.
 *
 * @return float
 */
function ppm_request_start() {
	static $start = null;

	if ( null !== $start ) {
		return $start;
	}

	if ( defined( 'PPM_REQUEST_START' ) ) {
		$start = (float) PPM_REQUEST_START;
	} else {
		$from_server = ppm_server_request_time_float();
		if ( null !== $from_server ) {
			$start = $from_server;
		} elseif ( isset( $GLOBALS['timestart'] ) ) {
			$start = (float) $GLOBALS['timestart'];
		} else {
			$start = microtime( true );
		}
	}

	return $start;
}

/**
 * Milliseconds elapsed since the request started.
 *
 * @param float|null $now Timestamp to measure against.
 * @return float
 */
function ppm_elapsed_ms( $now = null ) {
	$now = null === $now ? microtime( true ) : (float) $now;

	return ( $now - ppm_request_start() ) * 1000;
}

/**
 * Request path without query string.
 *
 * @return string
 */
function ppm_request_path() {
	static $path = null;

	if ( null !== $path ) {
		return $path;
	}

	$uri  = ppm_request_uri();
	$path = (string) wp_parse_url( $uri, PHP_URL_PATH );

	return $path;
}

/**
 * Full request URI (path + query).
 *
 * @return string
 */
function ppm_request_uri() {
	if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
		return '';
	}

	return sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) );
}

/**
 * True when the request targets the REST API.
 *
 * @return bool
 */
function ppm_is_rest_request() {
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		return true;
	}

	$prefix = function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json';
	$path   = ppm_request_path();

	return '' !== $path && false !== strpos( $path, '/' . $prefix . '/' );
}

/**
 * Classify the request.
 *
 * @return string One of cron|ajax|rest|admin|cli|frontend.
 */
function ppm_context() {
	if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
		return 'cron';
	}
	if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
		return 'ajax';
	}
	if ( ppm_is_rest_request() ) {
		return 'rest';
	}
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		return 'cli';
	}
	if ( is_admin() ) {
		return 'admin';
	}

	return 'frontend';
}

/**
 * Whether the given context is enabled in settings.
 *
 * @param string $context Request context.
 * @return bool
 */
function ppm_context_tracked( $context ) {
	switch ( $context ) {
		case 'frontend':
			return (bool) ppm_setting( 'track_frontend' );
		case 'admin':
			return (bool) ppm_setting( 'track_admin' );
		case 'ajax':
			return (bool) ppm_setting( 'track_ajax' );
		case 'rest':
			return (bool) ppm_setting( 'track_rest' );
		case 'cron':
			return (bool) ppm_setting( 'track_cron' );
	}

	return false;
}

/**
 * Whether the path matches an exclusion prefix.
 *
 * @param string $path Request path.
 * @return bool
 */
function ppm_path_excluded( $path ) {
	if ( '' === $path ) {
		return false;
	}

	foreach ( ppm_excluded_paths() as $prefix ) {
		if ( '' !== $prefix && 0 === strpos( $path, $prefix ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Rotating token that authorizes deep profiling for a single browser.
 *
 * Derived from a WP salt so the mu-plugin loader can validate it before
 * WordPress is available. Kept in sync with mu-plugin/pagequal-perf-loader.php.
 *
 * @param int $day_offset 0 for today, -1 for yesterday (UTC boundary tolerance).
 * @return string
 */
function ppm_deep_token( $day_offset = 0 ) {
	$salt = 'ppm-fallback-salt';
	if ( defined( 'AUTH_SALT' ) && AUTH_SALT ) {
		$salt = AUTH_SALT;
	} elseif ( defined( 'NONCE_SALT' ) && NONCE_SALT ) {
		$salt = NONCE_SALT;
	}

	$day = gmdate( 'Y-m-d', time() + ( (int) $day_offset * DAY_IN_SECONDS ) );

	return hash_hmac( 'sha256', 'ppm-deep|' . $day, $salt );
}

/**
 * True when this request asked for deep profiling with a valid token.
 *
 * @return bool
 */
function ppm_is_deep_request() {
	if ( defined( 'PPM_DEEP' ) && PPM_DEEP ) {
		return true;
	}
	$given = ppm_deep_cookie_value();
	if ( '' === $given ) {
		return false;
	}

	return hash_equals( ppm_deep_token( 0 ), $given ) || hash_equals( ppm_deep_token( -1 ), $given );
}

/**
 * Hooks used as phase boundaries. Cheap: two timestamps each.
 *
 * @return string[]
 */
function ppm_mark_hooks() {
	return array(
		'muplugins_loaded',
		'plugins_loaded',
		'setup_theme',
		'after_setup_theme',
		'init',
		'wp_loaded',
		'parse_request',
		'wp',
		'template_redirect',
		'wp_head',
		'loop_start',
		'loop_end',
		'wp_footer',
		'shutdown',
	);
}

/**
 * Record a named timestamp. First start and last end win for repeating hooks.
 *
 * @param string $name Mark name.
 * @param string $edge 'start' or 'end'.
 */
function ppm_mark( $name, $edge = 'start' ) {
	$state = &ppm_state();
	if ( empty( $state['active'] ) ) {
		return;
	}

	$ms = ppm_elapsed_ms();

	if ( ! isset( $state['marks'][ $name ] ) ) {
		$state['marks'][ $name ] = array(
			's' => null,
			'e' => null,
			'n' => 0,
		);
	}

	if ( 'start' === $edge ) {
		++$state['marks'][ $name ]['n'];
		if ( null === $state['marks'][ $name ]['s'] ) {
			$state['marks'][ $name ]['s'] = $ms;
		}
		return;
	}

	$state['marks'][ $name ]['e'] = $ms;
}

/**
 * Attach mark callbacks to the boundary hooks.
 */
function ppm_register_marks() {
	foreach ( ppm_mark_hooks() as $hook ) {
		add_action(
			$hook,
			static function () use ( $hook ) {
				ppm_mark( $hook, 'start' );
			},
			-PHP_INT_MAX
		);
		add_action(
			$hook,
			static function () use ( $hook ) {
				ppm_mark( $hook, 'end' );
			},
			PHP_INT_MAX - 1
		);
	}

	add_filter( 'template_include', 'ppm_capture_template', PHP_INT_MAX );
	add_action( 'template_redirect', 'ppm_capture_queried_object', PHP_INT_MAX );
}

/**
 * Remember which template file rendered the page.
 *
 * @param string $template Template path.
 * @return string
 */
function ppm_capture_template( $template ) {
	$state = &ppm_state();
	if ( ! empty( $state['active'] ) && is_string( $template ) && '' !== $template ) {
		$component         = ppm_component_for_file( $template );
		$state['template'] = $component['rel'];
	}

	return $template;
}

/**
 * Remember what WordPress resolved the request to.
 */
function ppm_capture_queried_object() {
	$state = &ppm_state();
	if ( empty( $state['active'] ) ) {
		return;
	}

	$object = get_queried_object();
	if ( $object instanceof WP_Post ) {
		$state['object_type'] = 'post:' . $object->post_type;
		$state['object_id']   = (int) $object->ID;
		$state['category_id'] = ppm_primary_category_id( (int) $object->ID );
	} elseif ( $object instanceof WP_Term ) {
		$state['object_type'] = 'term:' . $object->taxonomy;
		$state['object_id']   = (int) $object->term_id;
		if ( 'category' === $object->taxonomy ) {
			$state['category_id'] = (int) $object->term_id;
		}
	} elseif ( $object instanceof WP_User ) {
		$state['object_type'] = 'user';
		$state['object_id']   = (int) $object->ID;
	} elseif ( $object instanceof WP_Post_Type ) {
		$state['object_type'] = 'archive:' . $object->name;
	} elseif ( is_search() ) {
		$state['object_type'] = 'search';
	} elseif ( is_home() || is_front_page() ) {
		$state['object_type'] = 'home';
	} elseif ( is_404() ) {
		$state['object_type'] = '404';
	}
}

/**
 * First category term for a post (0 when none).
 *
 * @param int $post_id Post ID.
 * @return int
 */
function ppm_primary_category_id( $post_id ) {
	$post_id = (int) $post_id;
	if ( $post_id <= 0 || ! function_exists( 'get_the_category' ) ) {
		return 0;
	}

	$terms = get_the_category( $post_id );
	if ( empty( $terms ) || ! is_array( $terms ) ) {
		return 0;
	}

	$first = $terms[0];
	return ( $first instanceof WP_Term ) ? (int) $first->term_id : 0;
}

/**
 * Start collecting for this request. Called while plugins load.
 */
function ppm_collector_boot() {
	if ( ! ppm_setting( 'enabled' ) ) {
		return;
	}

	$state            = &ppm_state();
	$context          = ppm_context();
	$state['context'] = $context;

	if ( ! ppm_context_tracked( $context ) ) {
		return;
	}
	$path = ppm_request_path();
	if ( ppm_path_excluded( $path ) ) {
		return;
	}
	// Never profile the monitor's own admin traffic.
	if ( '' !== $path && false !== strpos( $path, PPM_REST_NAMESPACE ) ) {
		return;
	}

	$state['active'] = true;
	$state['deep']   = ppm_is_deep_request();

	if ( $state['deep'] && ! defined( 'SAVEQUERIES' ) ) {
		define( 'SAVEQUERIES', true );
	}

	ppm_mark( 'boot', 'start' );
	// Warm the path map now: resolving it later would run inside the query filter,
	// where the `theme_root` filter it applies could re-enter the profiler.
	ppm_code_roots();
	ppm_register_marks();
	ppm_sql_profiler_init();
	ppm_http_profiler_init();
	ppm_hooks_profiler_init();

	add_action( 'shutdown', 'ppm_collector_finish', PHP_INT_MAX );
}

/**
 * Decide whether the finished request deserves a record.
 *
 * @param int  $total_ms Total wall time.
 * @param bool $deep     Whether deep profiling was requested.
 * @return string Empty string when the request should be dropped.
 */
function ppm_record_reason( $total_ms, $deep ) {
	if ( $deep ) {
		return 'deep';
	}

	$threshold = (int) ppm_setting( 'threshold_ms', 3000 );
	if ( $total_ms >= $threshold ) {
		return 'slow';
	}

	$rate = (int) ppm_setting( 'sample_rate', 0 );
	if ( $rate > 0 && mt_rand( 1, 100 ) <= $rate ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
		return 'sample';
	}

	return '';
}

/**
 * Cheap guard against write storms during an incident.
 *
 * @return bool
 */
function ppm_rate_limit_ok() {
	$max = (int) ppm_setting( 'max_records_per_min', 60 );
	if ( $max <= 0 ) {
		return true;
	}

	$key   = 'ppm_rl_' . gmdate( 'YmdHi' );
	$count = (int) get_transient( $key );
	if ( $count >= $max ) {
		return false;
	}

	set_transient( $key, $count + 1, 2 * MINUTE_IN_SECONDS );

	return true;
}

/**
 * Finalize measurements and store the record when it qualifies.
 */
function ppm_collector_finish() {
	$state = &ppm_state();

	if ( empty( $state['active'] ) || ! empty( $state['finalizing'] ) ) {
		return;
	}
	$state['finalizing'] = true;

	ppm_hooks_profiler_stop();
	ppm_http_profiler_stop();
	ppm_sql_profiler_stop();

	$total_ms = (int) round( ppm_elapsed_ms() );
	$reason   = ppm_record_reason( $total_ms, ! empty( $state['deep'] ) );

	if ( '' === $reason ) {
		return;
	}
	if ( 'deep' !== $reason && ! ppm_rate_limit_ok() ) {
		return;
	}

	// Flush the response first so profiling never adds to the user's wait.
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		fastcgi_finish_request();
	}

	// A monitoring plugin must never be the reason a request fails.
	try {
		ppm_store_request( $total_ms, $reason, $state );
	} catch ( Throwable $e ) {
		return;
	}
}
