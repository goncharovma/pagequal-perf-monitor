<?php
/**
 * Hook profiler.
 *
 * The `all` hook only reports hook starts, so the time between two consecutive
 * fires is charged to the hook that opened last. That yields exclusive ("self")
 * time per hook, which is what points at the plugin doing the work.
 *
 * Stack samples are taken adaptively for the current heaviest hooks (by exclusive
 * ms), not for a hardcoded name list. Once a hook enters the sample set it stays
 * sticky for the rest of the request so early fires of a late-rising hotspot are
 * still attributed after it qualifies.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Attach the `all` hook when the mode allows it.
 */
function ppm_hooks_profiler_init() {
	$state = &ppm_state();
	$mode  = (string) ppm_setting( 'hooks_profiling', 'deep' );

	$enabled = 'always' === $mode || ( 'deep' === $mode && ! empty( $state['deep'] ) );
	if ( ! $enabled ) {
		return;
	}

	$state['hooks_on']       = true;
	$state['hooks_stack_on'] = array(); // sticky: hook name => true.
	$state['hooks_stack_cfg'] = array(
		'top'      => max( 0, (int) ppm_setting( 'hooks_stack_top', 3 ) ),
		'min_ms'   => max( 0.0, (float) ppm_setting( 'hooks_stack_min_ms', 15 ) ),
		'sigs'     => max( 1, min( 20, (int) ppm_setting( 'hooks_stack_sigs', 6 ) ) ),
		'refresh'  => 80,
		'watch'    => ppm_hooks_stack_watch_list(),
	);

	foreach ( $state['hooks_stack_cfg']['watch'] as $name ) {
		$state['hooks_stack_on'][ $name ] = true;
	}

	add_action( 'all', 'ppm_hooks_tick' );
}

/**
 * Forced stack-watch hook names from settings.
 *
 * @return string[]
 */
function ppm_hooks_stack_watch_list() {
	$raw = (string) ppm_setting( 'hooks_stack_watch', '' );
	if ( '' === trim( $raw ) ) {
		return array();
	}
	$parts = preg_split( '/[\s,;]+/', $raw );
	if ( ! is_array( $parts ) ) {
		return array();
	}
	$out = array();
	foreach ( $parts as $part ) {
		$part = trim( (string) $part );
		if ( '' !== $part && strlen( $part ) < 120 ) {
			$out[] = $part;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Recompute which hooks should collect caller stacks (top-N by exclusive ms).
 */
function ppm_hooks_refresh_stack_targets() {
	$state = &ppm_state();
	$cfg   = isset( $state['hooks_stack_cfg'] ) ? $state['hooks_stack_cfg'] : array();
	$top_n = isset( $cfg['top'] ) ? (int) $cfg['top'] : 3;
	$min   = isset( $cfg['min_ms'] ) ? (float) $cfg['min_ms'] : 15.0;
	$watch = isset( $cfg['watch'] ) && is_array( $cfg['watch'] ) ? $cfg['watch'] : array();

	if ( $top_n <= 0 ) {
		$state['hooks_stack_on'] = array();
		foreach ( $watch as $name ) {
			$state['hooks_stack_on'][ $name ] = true;
		}
		return;
	}

	if ( empty( $state['hooks'] ) || ! is_array( $state['hooks'] ) ) {
		return;
	}

	$ranked = array();
	foreach ( $state['hooks'] as $name => $data ) {
		$ms = isset( $data['ms'] ) ? (float) $data['ms'] : 0.0;
		if ( $ms < $min ) {
			continue;
		}
		$ranked[ $name ] = $ms;
	}
	arsort( $ranked );

	$desired = array();
	foreach ( $watch as $name ) {
		$desired[ $name ] = true;
	}
	$i = 0;
	foreach ( $ranked as $name => $ms ) {
		$desired[ $name ] = true;
		if ( ++$i >= $top_n ) {
			break;
		}
	}

	// Sticky: keep previously sampled hot hooks so mid-request leaders stay covered,
	// but cap growth (watch + top-N + 2).
	$cap = count( $watch ) + $top_n + 2;
	if ( ! isset( $state['hooks_stack_on'] ) || ! is_array( $state['hooks_stack_on'] ) ) {
		$state['hooks_stack_on'] = array();
	}
	foreach ( $desired as $name => $yes ) {
		$state['hooks_stack_on'][ $name ] = true;
	}

	if ( count( $state['hooks_stack_on'] ) > $cap ) {
		$scores = array();
		foreach ( $state['hooks_stack_on'] as $name => $yes ) {
			if ( in_array( $name, $watch, true ) ) {
				continue; // never prune watchlist.
			}
			$scores[ $name ] = isset( $state['hooks'][ $name ]['ms'] ) ? (float) $state['hooks'][ $name ]['ms'] : 0.0;
		}
		asort( $scores );
		foreach ( $scores as $name => $ms ) {
			if ( count( $state['hooks_stack_on'] ) <= $cap ) {
				break;
			}
			unset( $state['hooks_stack_on'][ $name ] );
		}
	}
}

/**
 * Capture a caller-stack sample for a hot hook (counted by signature).
 *
 * @param string $hook Hook name.
 */
function ppm_hooks_sample_stack( $hook ) {
	$state = &ppm_state();
	$cfg   = isset( $state['hooks_stack_cfg'] ) ? $state['hooks_stack_cfg'] : array();
	$max   = isset( $cfg['sigs'] ) ? (int) $cfg['sigs'] : 6;

	if ( ! isset( $state['hooks'][ $hook ] ) || ! is_array( $state['hooks'][ $hook ] ) ) {
		return;
	}

	if ( ! isset( $state['hooks'][ $hook ]['_sigs'] ) || ! is_array( $state['hooks'][ $hook ]['_sigs'] ) ) {
		$state['hooks'][ $hook ]['_sigs'] = array();
	}
	if ( ! isset( $state['hooks'][ $hook ]['_sig_n'] ) || ! is_array( $state['hooks'][ $hook ]['_sig_n'] ) ) {
		$state['hooks'][ $hook ]['_sig_n'] = array();
	}

	$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 22 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
	$bits   = array();
	$fn_sig = array();
	foreach ( $frames as $frame ) {
		$file = isset( $frame['file'] ) ? (string) $frame['file'] : '';
		$fn   = isset( $frame['function'] ) ? (string) $frame['function'] : '';
		if ( in_array( $fn, array( 'ppm_hooks_tick', 'ppm_hooks_sample_stack', 'apply_filters', 'apply_filters_ref_array', 'do_action', 'do_action_ref_array', '_wp_call_all_hook' ), true ) ) {
			continue;
		}
		if ( ! empty( $frame['class'] ) && ( 'WP_Hook' === $frame['class'] ) ) {
			continue;
		}
		if ( ! empty( $frame['class'] ) ) {
			$fn = $frame['class'] . ( isset( $frame['type'] ) ? $frame['type'] : '::' ) . $fn;
		}
		$rel = $file;
		if ( $file && defined( 'ABSPATH' ) && 0 === strpos( $file, ABSPATH ) ) {
			$rel = substr( $file, strlen( ABSPATH ) );
		}
		$line     = isset( $frame['line'] ) ? (int) $frame['line'] : 0;
		$bits[]   = $fn . ( $rel ? ' @ ' . $rel . ':' . $line : '' );
		$fn_sig[] = $fn;
		if ( count( $bits ) >= 12 ) {
			break;
		}
	}

	$sig_key = implode( '←', array_slice( $fn_sig, 0, 8 ) );
	if ( ! $sig_key ) {
		$sig_key = '(unknown)';
	}

	// Cap distinct signatures; still count known ones.
	if ( ! isset( $state['hooks'][ $hook ]['_sig_n'][ $sig_key ] ) ) {
		if ( count( $state['hooks'][ $hook ]['_sig_n'] ) >= $max ) {
			return;
		}
		$state['hooks'][ $hook ]['_sig_n'][ $sig_key ] = 0;
		$state['hooks'][ $hook ]['_sigs'][ $sig_key ]  = implode( ' ← ', $bits );
	}
	++$state['hooks'][ $hook ]['_sig_n'][ $sig_key ];

	$counts = $state['hooks'][ $hook ]['_sig_n'];
	arsort( $counts );
	$lines = array();
	$i     = 0;
	foreach ( $counts as $key => $cnt ) {
		$stack   = isset( $state['hooks'][ $hook ]['_sigs'][ $key ] ) ? $state['hooks'][ $hook ]['_sigs'][ $key ] : $key;
		$lines[] = '×' . (int) $cnt . ': ' . $stack;
		if ( ++$i >= $max ) {
			break;
		}
	}
	$state['hooks'][ $hook ]['sample'] = implode( "\n", $lines );
}

/**
 * Charge elapsed time to the previously opened hook, then open the current one.
 */
function ppm_hooks_tick() {
	$state = &ppm_state();

	if ( empty( $state['active'] ) || ! empty( $state['finalizing'] ) ) {
		return;
	}

	$now = microtime( true );
	++$state['hook_fires'];

	if ( null !== $state['hook_open'] ) {
		$previous = $state['hook_open']['h'];
		$delta    = ( $now - $state['hook_open']['t'] ) * 1000;
		if ( ! isset( $state['hooks'][ $previous ] ) ) {
			$state['hooks'][ $previous ] = array(
				'ms'     => 0.0,
				'n'      => 0,
				'sample' => '',
			);
		}
		$state['hooks'][ $previous ]['ms'] += $delta;
	}

	$hook = current_filter();
	if ( ! isset( $state['hooks'][ $hook ] ) ) {
		$state['hooks'][ $hook ] = array(
			'ms'     => 0.0,
			'n'      => 0,
			'sample' => '',
		);
	}
	++$state['hooks'][ $hook ]['n'];

	$cfg     = isset( $state['hooks_stack_cfg'] ) ? $state['hooks_stack_cfg'] : array();
	$refresh = isset( $cfg['refresh'] ) ? (int) $cfg['refresh'] : 80;
	if ( $refresh > 0 && 0 === ( $state['hook_fires'] % $refresh ) ) {
		ppm_hooks_refresh_stack_targets();
	}

	// Also promote immediately when this hook is already hot enough.
	$min = isset( $cfg['min_ms'] ) ? (float) $cfg['min_ms'] : 15.0;
	$top = isset( $cfg['top'] ) ? (int) $cfg['top'] : 3;
	if ( $top > 0 && (float) $state['hooks'][ $hook ]['ms'] >= $min ) {
		if ( empty( $state['hooks_stack_on'][ $hook ] ) ) {
			// Cheap check: only refresh when a new candidate appears.
			ppm_hooks_refresh_stack_targets();
		}
	}

	if ( ! empty( $state['hooks_stack_on'][ $hook ] ) ) {
		ppm_hooks_sample_stack( $hook );
	}

	$state['hook_open'] = array(
		'h' => $hook,
		't' => $now,
	);
}

/**
 * Detach the profiler and reduce the raw totals to a sorted top list.
 */
function ppm_hooks_profiler_stop() {
	$state = &ppm_state();

	if ( empty( $state['hooks_on'] ) ) {
		$state['hooks'] = array();
		return;
	}

	if ( null !== $state['hook_open'] ) {
		$previous = $state['hook_open']['h'];
		$delta    = ( microtime( true ) - $state['hook_open']['t'] ) * 1000;
		if ( isset( $state['hooks'][ $previous ] ) ) {
			$state['hooks'][ $previous ]['ms'] += $delta;
		}
		$state['hook_open'] = null;
	}

	remove_action( 'all', 'ppm_hooks_tick' );

	// Final refresh so a late spike still gets a chance if we already sampled it.
	ppm_hooks_refresh_stack_targets();

	$rows = array();
	foreach ( $state['hooks'] as $hook => $data ) {
		$row = array(
			'hook'  => (string) $hook,
			'ms'    => round( (float) $data['ms'], 2 ),
			'fires' => (int) $data['n'],
		);
		if ( ! empty( $data['sample'] ) ) {
			$row['sample'] = (string) $data['sample'];
		}
		$rows[] = $row;
	}

	usort(
		$rows,
		static function ( $a, $b ) {
			return $b['ms'] <=> $a['ms'];
		}
	);

	$rows = array_slice( $rows, 0, (int) ppm_setting( 'hooks_max_rows', 40 ) );

	foreach ( $rows as $i => $row ) {
		$rows[ $i ]['components'] = ppm_hook_component_hint( $row['hook'] );
	}

	$state['hooks'] = $rows;
}
