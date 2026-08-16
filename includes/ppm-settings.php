<?php
/**
 * Plugin settings storage and access.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Default settings.
 *
 * @return array<string, mixed>
 */
function ppm_default_settings() {
	return array(
		'enabled'             => 1,
		// Requests slower than this are always stored.
		'threshold_ms'        => 3000,
		// Percent of all requests stored regardless of duration (0..100), for baselines.
		'sample_rate'         => 0,
		'retention_days'      => 7,
		'max_records_per_min' => 60,
		'track_frontend'      => 1,
		'track_admin'         => 0,
		'track_ajax'          => 1,
		'track_rest'          => 1,
		'track_cron'          => 0,
		// off | timing | trace
		'sql_profiling'       => 'timing',
		'sql_slow_ms'         => 30,
		'sql_max_rows'        => 40,
		'sql_trace_depth'     => 24,
		'http_profiling'      => 1,
		// off | deep | always
		'hooks_profiling'     => 'deep',
		'hooks_max_rows'      => 40,
		// Adaptive stack samples for heaviest hooks (by exclusive ms).
		'hooks_stack_top'     => 3,
		'hooks_stack_min_ms'  => 15,
		'hooks_stack_sigs'    => 6,
		// Optional forced list, comma-separated (usually empty).
		'hooks_stack_watch'   => '',
		'exclude_paths'       => "/wp-cron.php\n/wp-login.php",
		// Alerts (hourly cron). Thresholds are independent of record threshold_ms.
		'alert_enabled'            => 0,
		'alert_window_hours'       => 1,
		'alert_p95_ms'             => 3000,
		'alert_worst_ms'           => 5000,
		'alert_cooldown_minutes'   => 60,
		'alert_audience'           => 'human',
		'alert_email'              => '',
		'alert_slack_webhook'      => '',
		'alert_telegram_bot_token' => '',
		'alert_telegram_chat_id'   => '',
	);
}

/**
 * Read all settings merged with defaults.
 *
 * @param bool $fresh Bypass the in-process cache.
 * @return array<string, mixed>
 */
function ppm_settings( $fresh = false ) {
	static $cache = null;

	if ( null === $cache || $fresh ) {
		$stored = get_option( PPM_OPTION_SETTINGS, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$cache = array_merge( ppm_default_settings(), $stored );
	}

	return $cache;
}

/**
 * Read a single setting.
 *
 * @param string $key     Setting key.
 * @param mixed  $default Fallback when the key is unknown.
 * @return mixed
 */
function ppm_setting( $key, $default = null ) {
	$settings = ppm_settings();
	if ( array_key_exists( $key, $settings ) ) {
		return $settings[ $key ];
	}
	return $default;
}

/**
 * Sanitize an incoming settings patch.
 *
 * @param array<string, mixed> $patch Raw values.
 * @return array<string, mixed>
 */
function ppm_sanitize_settings( array $patch ) {
	$clean    = array();
	$defaults = ppm_default_settings();

	$flags = array( 'enabled', 'track_frontend', 'track_admin', 'track_ajax', 'track_rest', 'track_cron', 'http_profiling', 'alert_enabled' );
	foreach ( $flags as $flag ) {
		if ( array_key_exists( $flag, $patch ) ) {
			$clean[ $flag ] = empty( $patch[ $flag ] ) ? 0 : 1;
		}
	}

	$ints = array(
		'threshold_ms'           => array( 100, 120000 ),
		'sample_rate'            => array( 0, 100 ),
		'retention_days'         => array( 1, 90 ),
		'max_records_per_min'    => array( 0, 5000 ),
		'sql_slow_ms'            => array( 1, 10000 ),
		'sql_max_rows'           => array( 5, 500 ),
		'sql_trace_depth'        => array( 5, 64 ),
		'hooks_max_rows'         => array( 5, 500 ),
		'hooks_stack_top'        => array( 0, 20 ),
		'hooks_stack_min_ms'     => array( 0, 5000 ),
		'hooks_stack_sigs'       => array( 1, 20 ),
		'alert_window_hours'     => array( 1, 24 ),
		'alert_p95_ms'           => array( 100, 120000 ),
		'alert_worst_ms'         => array( 100, 120000 ),
		'alert_cooldown_minutes' => array( 15, 1440 ),
	);
	foreach ( $ints as $key => $range ) {
		if ( ! array_key_exists( $key, $patch ) ) {
			continue;
		}
		$value          = (int) $patch[ $key ];
		$clean[ $key ]  = max( $range[0], min( $range[1], $value ) );
	}

	if ( array_key_exists( 'sql_profiling', $patch ) ) {
		$value                 = (string) $patch['sql_profiling'];
		$clean['sql_profiling'] = in_array( $value, array( 'off', 'timing', 'trace' ), true ) ? $value : $defaults['sql_profiling'];
	}

	if ( array_key_exists( 'hooks_profiling', $patch ) ) {
		$value                    = (string) $patch['hooks_profiling'];
		$clean['hooks_profiling'] = in_array( $value, array( 'off', 'deep', 'always' ), true ) ? $value : $defaults['hooks_profiling'];
	}

	if ( array_key_exists( 'hooks_stack_watch', $patch ) ) {
		$raw   = (string) $patch['hooks_stack_watch'];
		$parts = preg_split( '/[\s,;]+/', $raw );
		$parts = is_array( $parts ) ? $parts : array();
		$keep  = array();
		foreach ( $parts as $part ) {
			$part = sanitize_text_field( trim( (string) $part ) );
			if ( '' !== $part && strlen( $part ) < 120 ) {
				$keep[] = $part;
			}
		}
		$clean['hooks_stack_watch'] = implode( ', ', array_slice( array_values( array_unique( $keep ) ), 0, 30 ) );
	}

	if ( array_key_exists( 'exclude_paths', $patch ) ) {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $patch['exclude_paths'] );
		$lines = array_filter( array_map( 'trim', is_array( $lines ) ? $lines : array() ) );
		$lines = array_map( 'sanitize_text_field', $lines );
		$clean['exclude_paths'] = implode( "\n", array_slice( $lines, 0, 100 ) );
	}

	if ( array_key_exists( 'alert_audience', $patch ) ) {
		$value                   = (string) $patch['alert_audience'];
		$clean['alert_audience'] = in_array( $value, array( '', 'human', 'bot' ), true ) ? $value : 'human';
	}

	if ( array_key_exists( 'alert_email', $patch ) ) {
		$raw   = sanitize_text_field( (string) $patch['alert_email'] );
		$parts = preg_split( '/[\s,;]+/', $raw );
		$keep  = array();
		foreach ( is_array( $parts ) ? $parts : array() as $part ) {
			$email = sanitize_email( (string) $part );
			if ( is_email( $email ) ) {
				$keep[] = $email;
			}
		}
		$clean['alert_email'] = implode( ', ', array_slice( array_values( array_unique( $keep ) ), 0, 10 ) );
	}

	if ( array_key_exists( 'alert_slack_webhook', $patch ) ) {
		$url = esc_url_raw( trim( (string) $patch['alert_slack_webhook'] ) );
		$clean['alert_slack_webhook'] = ( $url && 0 === strpos( $url, 'https://' ) ) ? $url : '';
	}

	if ( array_key_exists( 'alert_telegram_bot_token', $patch ) ) {
		$token = preg_replace( '/[^0-9A-Za-z:_-]/', '', (string) $patch['alert_telegram_bot_token'] );
		$clean['alert_telegram_bot_token'] = is_string( $token ) ? substr( $token, 0, 120 ) : '';
	}

	if ( array_key_exists( 'alert_telegram_chat_id', $patch ) ) {
		$chat = sanitize_text_field( (string) $patch['alert_telegram_chat_id'] );
		$clean['alert_telegram_chat_id'] = preg_match( '/^-?\d+$/', $chat ) ? $chat : '';
	}

	return $clean;
}

/**
 * Persist a sanitized settings patch.
 *
 * @param array<string, mixed> $patch Raw values.
 * @return array<string, mixed> Updated settings.
 */
function ppm_update_settings( array $patch ) {
	$settings = array_merge( ppm_settings(), ppm_sanitize_settings( $patch ) );
	// Autoloaded on purpose: the collector reads it on every single request.
	update_option( PPM_OPTION_SETTINGS, $settings, true );

	return ppm_settings( true );
}

/**
 * Write defaults on activation without overwriting existing values.
 */
function ppm_seed_defaults() {
	$stored = get_option( PPM_OPTION_SETTINGS, null );
	if ( ! is_array( $stored ) ) {
		update_option( PPM_OPTION_SETTINGS, ppm_default_settings(), true );
	}
}

/**
 * Excluded path prefixes.
 *
 * @return string[]
 */
function ppm_excluded_paths() {
	$raw = (string) ppm_setting( 'exclude_paths', '' );
	if ( '' === $raw ) {
		return array();
	}
	$lines = preg_split( '/\r\n|\r|\n/', $raw );
	if ( ! is_array( $lines ) ) {
		return array();
	}

	return array_values( array_filter( array_map( 'trim', $lines ) ) );
}
