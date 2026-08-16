<?php
/**
 * SQL profiler.
 *
 * Timing strategy: the `query` filter fires right before execution, so each query is
 * closed when the next one opens (and the last one at shutdown). That approximation
 * costs one callback per query. When SAVEQUERIES is on — the mu-plugin loader enables
 * it for deep-profiling requests — exact durations from $wpdb->queries replace it.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hard caps so a page with thousands of queries cannot exhaust memory.
 */
const PPM_SQL_MAX_GROUPS = 300;
const PPM_SQL_MAX_TRACES = 5000;

/**
 * Register the query hook when profiling is enabled.
 */
function ppm_sql_profiler_init() {
	if ( 'off' === ppm_sql_mode() ) {
		return;
	}

	add_filter( 'query', 'ppm_sql_on_query', PHP_INT_MAX );
}

/**
 * Effective SQL profiling mode for this request.
 *
 * @return string off|timing|trace
 */
function ppm_sql_mode() {
	static $mode = null;

	if ( null !== $mode ) {
		return $mode;
	}

	$mode  = (string) ppm_setting( 'sql_profiling', 'timing' );
	$state = &ppm_state();

	if ( ! empty( $state['deep'] ) && 'off' !== $mode ) {
		$mode = 'trace';
	}

	return $mode;
}

/**
 * True when exact per-query timings are available from core.
 *
 * @return bool
 */
function ppm_savequeries_active() {
	return defined( 'SAVEQUERIES' ) && SAVEQUERIES;
}

/**
 * Normalize a query into a shape that groups equivalent statements together.
 *
 * @param string $sql Raw SQL.
 * @return string
 */
function ppm_sql_fingerprint( $sql ) {
	$normalized = preg_replace(
		array( '/\s+/', "/'(?:[^'\\\\]|\\\\.)*'/", '/\b\d+\b/' ),
		array( ' ', "'?'", '?' ),
		(string) $sql
	);
	$normalized = preg_replace( '/IN \((?:\?(?:, )?)+\)/i', 'IN (?)', (string) $normalized );

	return substr( trim( (string) $normalized ), 0, 500 );
}

/**
 * Open a timing window for the query about to run.
 *
 * @param string $query SQL statement.
 * @return string
 */
function ppm_sql_on_query( $query ) {
	static $inside = false;

	$state = &ppm_state();

	if ( empty( $state['active'] ) || ! empty( $state['finalizing'] ) ) {
		return $query;
	}

	// A query issued from within this callback (through a filter we trigger) must not
	// corrupt the pending window.
	if ( $inside ) {
		return $query;
	}
	$inside = true;

	$now = microtime( true );
	ppm_sql_close_pending( $now );

	$fingerprint = ppm_sql_fingerprint( $query );
	$mode        = ppm_sql_mode();
	$frames      = array();

	// Deep mode traces every query. In timing mode we still take a stack on the
	// first sighting of each fingerprint (and again once a shape has proven
	// slow): otherwise a one-shot killer like `SHOW FULL COLUMNS` finishes,
	// gets marked slow, and leaves an empty stack because there is no second
	// occurrence to attribute.
	$want_stack = ( 'trace' === $mode )
		|| isset( $state['sql_trace_fp'][ $fingerprint ] )
		|| ! isset( $state['sql_groups'][ $fingerprint ] );

	if ( $want_stack ) {
		$frames = ppm_backtrace_frames( (int) ppm_setting( 'sql_trace_depth', 24 ) );
	}

	$state['sql_pending'] = array(
		'sql'    => (string) $query,
		'fp'     => $fingerprint,
		'start'  => $now,
		'frames' => $frames,
	);

	if ( ppm_savequeries_active() && count( $state['sql'] ) < PPM_SQL_MAX_TRACES ) {
		$state['sql'][] = $frames;
	}

	$inside = false;

	return $query;
}

/**
 * Close the open query window and fold it into the aggregates.
 *
 * @param float $now Current timestamp.
 */
function ppm_sql_close_pending( $now ) {
	$state = &ppm_state();

	if ( null === $state['sql_pending'] ) {
		return;
	}

	$pending              = $state['sql_pending'];
	$state['sql_pending'] = null;

	$ms = ( (float) $now - (float) $pending['start'] ) * 1000;

	++$state['sql_count'];
	$state['sql_ms'] += $ms;

	ppm_sql_record( $pending['sql'], $pending['fp'], $ms, $pending['frames'] );
}

/**
 * Fold one measured query into the slow list and the fingerprint groups.
 *
 * @param string                           $sql         Raw SQL.
 * @param string                           $fingerprint Normalized SQL.
 * @param float                            $ms          Duration.
 * @param array<int, array<string, mixed>> $frames      Call stack, may be empty.
 */
function ppm_sql_record( $sql, $fingerprint, $ms, array $frames ) {
	$state   = &ppm_state();
	$slow_ms = (float) ppm_setting( 'sql_slow_ms', 30 );

	if ( isset( $state['sql_groups'][ $fingerprint ] ) ) {
		$group           = &$state['sql_groups'][ $fingerprint ];
		++$group['count'];
		$group['ms']     += $ms;
		$group['max_ms']  = max( $group['max_ms'], $ms );
		if ( empty( $group['frames'] ) && ! empty( $frames ) ) {
			$group['frames'] = $frames;
		}
		unset( $group );
	} elseif ( count( $state['sql_groups'] ) < PPM_SQL_MAX_GROUPS ) {
		$state['sql_groups'][ $fingerprint ] = array(
			'sql'    => substr( $fingerprint, 0, 500 ),
			'count'  => 1,
			'ms'     => $ms,
			'max_ms' => $ms,
			'frames' => $frames,
		);
	}

	if ( $ms < $slow_ms ) {
		return;
	}

	$state['sql_trace_fp'][ $fingerprint ] = true;

	$limit = (int) ppm_setting( 'sql_max_rows', 40 );
	if ( count( $state['sql_slow'] ) < $limit * 4 ) {
		$state['sql_slow'][] = array(
			'sql'    => substr( (string) $sql, 0, 2000 ),
			'ms'     => round( $ms, 2 ),
			'frames' => $frames,
		);
	}
}

/**
 * Replace approximated timings with exact ones from $wpdb->queries.
 *
 * Our list can start later than core's (queries run before plugins load), so the
 * two are aligned from the end.
 */
function ppm_sql_apply_savequeries() {
	global $wpdb;

	if ( empty( $wpdb->queries ) || ! is_array( $wpdb->queries ) ) {
		return;
	}

	$state = &ppm_state();

	$core_count  = count( $wpdb->queries );
	$trace_count = count( $state['sql'] );
	$offset      = $core_count - $trace_count;

	$state['sql_groups']   = array();
	$state['sql_slow']     = array();
	$state['sql_trace_fp'] = array();
	$state['sql_count']    = 0;
	$state['sql_ms']       = 0.0;

	$index = 0;
	foreach ( $wpdb->queries as $entry ) {
		$sql     = isset( $entry[0] ) ? (string) $entry[0] : '';
		$ms      = isset( $entry[1] ) ? (float) $entry[1] * 1000 : 0.0;
		$summary = isset( $entry[2] ) ? (string) $entry[2] : '';

		$frames = array();
		$slot   = $index - $offset;
		if ( $slot >= 0 && isset( $state['sql'][ $slot ] ) ) {
			$frames = $state['sql'][ $slot ];
		}
		if ( empty( $frames ) && '' !== $summary ) {
			$frames = array(
				array(
					'component' => '',
					'type'      => 'trace',
					'file'      => '',
					'line'      => 0,
					'function'  => substr( $summary, 0, 500 ),
				),
			);
		}

		++$state['sql_count'];
		$state['sql_ms'] += $ms;
		ppm_sql_record( $sql, ppm_sql_fingerprint( $sql ), $ms, $frames );

		++$index;
	}
}

/**
 * Stop profiling and produce the final, trimmed result sets.
 */
function ppm_sql_profiler_stop() {
	$state = &ppm_state();

	if ( 'off' === ppm_sql_mode() ) {
		return;
	}

	ppm_sql_close_pending( microtime( true ) );
	remove_filter( 'query', 'ppm_sql_on_query', PHP_INT_MAX );

	if ( ppm_savequeries_active() ) {
		ppm_sql_apply_savequeries();
	}

	$limit = (int) ppm_setting( 'sql_max_rows', 40 );

	usort(
		$state['sql_slow'],
		static function ( $a, $b ) {
			return $b['ms'] <=> $a['ms'];
		}
	);
	$state['sql_slow'] = array_slice( $state['sql_slow'], 0, $limit );

	$groups = array_values( $state['sql_groups'] );
	usort(
		$groups,
		static function ( $a, $b ) {
			return $b['ms'] <=> $a['ms'];
		}
	);
	foreach ( $groups as $i => $group ) {
		$groups[ $i ]['ms']     = round( $group['ms'], 2 );
		$groups[ $i ]['max_ms'] = round( $group['max_ms'], 2 );
	}
	$state['sql_groups'] = array_slice( $groups, 0, $limit );

	// Traces were only needed to build the result sets.
	$state['sql'] = array();
}

/**
 * Query count for the record, preferring wpdb's own counter.
 *
 * @return int
 */
function ppm_sql_query_count() {
	global $wpdb;

	$state = &ppm_state();
	$wpdb_count = isset( $wpdb->num_queries ) ? (int) $wpdb->num_queries : 0;

	return max( $wpdb_count, (int) $state['sql_count'] );
}
