<?php
/**
 * Persists a finished request.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Trim a value to a column width.
 *
 * @param mixed $value  Raw value.
 * @param int   $length Max characters.
 * @return string
 */
function ppm_truncate( $value, $length ) {
	$value = (string) $value;

	return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
}

/**
 * Decide which subsystem to blame and produce a short hint for the list view.
 *
 * @param array<string, mixed> $state    Collector state.
 * @param int                  $total_ms Total wall time.
 * @return array{component: string, hint: string}
 */
function ppm_compute_culprit( array $state, $total_ms ) {
	$http_ms = (float) $state['http_ms'];
	$sql_ms  = (float) $state['sql_ms'];

	$top_http = isset( $state['http'][0] ) ? $state['http'][0] : null;
	if ( $top_http && (float) $top_http['ms'] >= 300 && (float) $top_http['ms'] >= $sql_ms ) {
		$frame = ppm_primary_frame( isset( $top_http['frames'] ) ? $top_http['frames'] : array() );
		$host  = (string) wp_parse_url( (string) $top_http['url'], PHP_URL_HOST );

		return array(
			'component' => $frame ? (string) $frame['component'] : 'http',
			'hint'      => sprintf( 'HTTP %s — %sms', $host, (int) $top_http['ms'] ),
		);
	}

	$top_group = isset( $state['sql_groups'][0] ) ? $state['sql_groups'][0] : null;
	$top_slow  = isset( $state['sql_slow'][0] ) ? $state['sql_slow'][0] : null;

	$sql_candidate = null;
	if ( $top_group && $top_slow ) {
		$sql_candidate = (float) $top_group['ms'] >= (float) $top_slow['ms'] ? $top_group : $top_slow;
	} else {
		$sql_candidate = $top_group ? $top_group : $top_slow;
	}

	if ( $sql_candidate && (float) $sql_candidate['ms'] >= 200 ) {
		$frame = ppm_primary_frame( isset( $sql_candidate['frames'] ) ? $sql_candidate['frames'] : array() );
		$count = isset( $sql_candidate['count'] ) ? (int) $sql_candidate['count'] : 1;
		$label = ppm_frame_label( $frame );
		$hint  = sprintf( 'SQL %sms', (int) $sql_candidate['ms'] );
		if ( $count > 1 ) {
			$hint .= sprintf( ' × %d', $count );
		}
		if ( '' !== $label ) {
			$hint .= ' — ' . $label;
		}

		return array(
			'component' => $frame ? (string) $frame['component'] : 'sql',
			'hint'      => $hint,
		);
	}

	if ( ! empty( $state['hooks'][0]['hook'] ) ) {
		$hook = $state['hooks'][0];

		return array(
			'component' => (string) $hook['components'],
			// Stored in English (source language); admin UI localizes display strings separately.
			'hint'      => sprintf( 'hook %s — %sms', $hook['hook'], (int) $hook['ms'] ),
		);
	}

	$php_ms = max( 0, $total_ms - (int) round( $sql_ms + $http_ms ) );

	return array(
		'component' => 'php',
		'hint'      => sprintf( 'PHP without SQL/HTTP — %dms', $php_ms ),
	);
}

/**
 * Ordered phase marks for storage.
 *
 * @param array<string, mixed> $state Collector state.
 * @return array<int, array<string, mixed>>
 */
function ppm_marks_payload( array $state ) {
	$rows = array();

	foreach ( $state['marks'] as $name => $mark ) {
		$rows[] = array(
			'name'  => (string) $name,
			'start' => null === $mark['s'] ? null : round( (float) $mark['s'], 2 ),
			'end'   => null === $mark['e'] ? null : round( (float) $mark['e'], 2 ),
			'fires' => (int) $mark['n'],
		);
	}

	usort(
		$rows,
		static function ( $a, $b ) {
			return ( null === $a['start'] ? PHP_FLOAT_MAX : $a['start'] ) <=> ( null === $b['start'] ? PHP_FLOAT_MAX : $b['start'] );
		}
	);

	return $rows;
}

/**
 * Environment snapshot stored alongside the measurements.
 *
 * @param array<string, mixed> $state Collector state.
 * @return array<string, mixed>
 */
function ppm_meta_payload( array $state ) {
	$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

	return array(
		'php'          => PHP_VERSION,
		'wp'           => get_bloginfo( 'version' ),
		'memory_limit' => (string) ini_get( 'memory_limit' ),
		'sql_mode'     => ppm_sql_mode(),
		'savequeries'  => ppm_savequeries_active(),
		'hooks_on'     => ! empty( $state['hooks_on'] ),
		'hook_fires'   => (int) $state['hook_fires'],
		'early_start'  => defined( 'PPM_REQUEST_START' ),
		'ua'           => ppm_truncate( $ua, 300 ),
		'referer'      => isset( $_SERVER['HTTP_REFERER'] ) ? ppm_truncate( (string) $_SERVER['HTTP_REFERER'], 300 ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		'is_bot'       => ppm_is_bot_ua( $ua ),
		'plugins'      => count( (array) get_option( 'active_plugins', array() ) ),
	);
}

/**
 * Heuristic bot detection from User-Agent (shared with the stored is_bot column).
 *
 * @param string $ua User-Agent.
 * @return bool
 */
function ppm_is_bot_ua( $ua ) {
	$ua = (string) $ua;
	if ( '' === $ua ) {
		return false;
	}

	$is = (bool) preg_match(
		'/(bot|crawl|spider|slurp|yandex|google|bing|ahrefs|semrush|mediapartners|facebookexternalhit|whatsapp)/i',
		$ua
	);

	return (bool) apply_filters( 'ppm_is_bot_ua', $is, $ua );
}

/**
 * Insert the request summary and its detail payload.
 *
 * @param int                  $total_ms Total wall time.
 * @param string               $reason   Why the record was kept.
 * @param array<string, mixed> $state    Collector state.
 * @return int Inserted request id, 0 on failure.
 */
function ppm_store_request( $total_ms, $reason, array $state ) {
	global $wpdb;

	$uri      = ppm_request_uri();
	$path     = ppm_request_path();
	$marks    = ppm_marks_payload( $state );
	$culprit  = ppm_compute_culprit( $state, $total_ms );
	$shutdown = isset( $state['marks']['shutdown']['s'] ) ? (float) $state['marks']['shutdown']['s'] : null;
	$ua       = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

	// Column => [value, format], so the format list can never drift from the data.
	$columns = array(
		'created_at'     => array( current_time( 'mysql', true ), '%s' ),
		'context'        => array( ppm_truncate( $state['context'], 16 ), '%s' ),
		'method'         => array( ppm_truncate( isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET', 10 ), '%s' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		'status_code'    => array( function_exists( 'http_response_code' ) ? (int) http_response_code() : 0, '%d' ),
		'url'            => array( ppm_truncate( $uri, 500 ), '%s' ),
		'path'           => array( ppm_truncate( $path, 255 ), '%s' ),
		'url_key'        => array( md5( $uri ), '%s' ),
		'path_key'       => array( md5( $path ), '%s' ),
		'template'       => array( ppm_truncate( $state['template'], 191 ), '%s' ),
		'object_type'    => array( ppm_truncate( $state['object_type'], 48 ), '%s' ),
		'object_id'      => array( (int) $state['object_id'], '%d' ),
		'category_id'    => array( (int) ( $state['category_id'] ?? 0 ), '%d' ),
		'is_bot'         => array( ppm_is_bot_ua( $ua ) ? 1 : 0, '%d' ),
		'total_ms'       => array( (int) $total_ms, '%d' ),
		'wp_ms'          => array( (int) round( null === $shutdown ? $total_ms : $shutdown ), '%d' ),
		'db_ms'          => array( (int) round( (float) $state['sql_ms'] ), '%d' ),
		'db_queries'     => array( ppm_sql_query_count(), '%d' ),
		'http_ms'        => array( (int) round( (float) $state['http_ms'] ), '%d' ),
		'http_calls'     => array( count( (array) $state['http'] ), '%d' ),
		'memory_peak_kb' => array( (int) round( memory_get_peak_usage( true ) / 1024 ), '%d' ),
		'is_deep'        => array( empty( $state['deep'] ) ? 0 : 1, '%d' ),
		'is_logged_in'   => array( is_user_logged_in() ? 1 : 0, '%d' ),
		'user_id'        => array( (int) get_current_user_id(), '%d' ),
		'object_cache'   => array( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ? 1 : 0, '%d' ),
		'reason'         => array( ppm_truncate( $reason, 16 ), '%s' ),
		'top_component'  => array( ppm_truncate( $culprit['component'], 191 ), '%s' ),
		'top_hint'       => array( ppm_truncate( $culprit['hint'], 255 ), '%s' ),
		'attr_known_ms'  => array( 0, '%d' ),
		'attr_unexplained_ms' => array( 0, '%d' ),
	);

	$attr = ppm_compute_attribution( $state, $total_ms );
	$columns['attr_known_ms']        = array( (int) $attr['known_ms'], '%d' );
	$columns['attr_unexplained_ms']  = array( (int) $attr['unexplained_ms'], '%d' );

	$row     = array();
	$formats = array();
	foreach ( $columns as $column => $pair ) {
		$row[ $column ] = $pair[0];
		$formats[]      = $pair[1];
	}

	$suppressed = $wpdb->suppress_errors( true );

	$inserted = $wpdb->insert( ppm_table_requests(), $row, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( ! $inserted ) {
		$wpdb->suppress_errors( $suppressed );
		return 0;
	}

	$request_id = (int) $wpdb->insert_id;

	$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		ppm_table_details(),
		array(
			'request_id'        => $request_id,
			'marks_json'        => (string) wp_json_encode( $marks ),
			'queries_json'      => (string) wp_json_encode( array_values( (array) $state['sql_slow'] ) ),
			'query_groups_json' => (string) wp_json_encode( array_values( (array) $state['sql_groups'] ) ),
			'hooks_json'        => (string) wp_json_encode( array_values( (array) $state['hooks'] ) ),
			'http_json'         => (string) wp_json_encode( array_values( (array) $state['http'] ) ),
			'meta_json'         => (string) wp_json_encode( ppm_meta_payload( $state ) ),
		),
		array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
	);

	ppm_store_attribution( $request_id, $attr );

	$wpdb->suppress_errors( $suppressed );

	return $request_id;
}

/**
 * Persist per-component millisecond rows for a request.
 *
 * @param int                                $request_id Request id.
 * @param array<string, mixed>               $attr       From ppm_compute_attribution().
 */
function ppm_store_attribution( $request_id, array $attr ) {
	global $wpdb;

	$request_id = (int) $request_id;
	if ( $request_id <= 0 || empty( $attr['rows'] ) || ! is_array( $attr['rows'] ) ) {
		return;
	}

	$table = ppm_table_attr();
	foreach ( $attr['rows'] as $row ) {
		$ms = (int) ( $row['ms'] ?? 0 );
		if ( $ms <= 0 ) {
			continue;
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'request_id' => $request_id,
				'component'  => ppm_truncate( (string) ( $row['component'] ?? '' ), 191 ),
				'kind'       => ppm_truncate( (string) ( $row['kind'] ?? 'code' ), 24 ),
				'ms'         => $ms,
				'http_ms'    => (int) ( $row['http_ms'] ?? 0 ),
				'sql_ms'     => (int) ( $row['sql_ms'] ?? 0 ),
				'hooks_ms'   => (int) ( $row['hooks_ms'] ?? 0 ),
				'php_ms'     => (int) ( $row['php_ms'] ?? 0 ),
			),
			array( '%d', '%s', '%s', '%d', '%d', '%d', '%d', '%d' )
		);
	}
}
