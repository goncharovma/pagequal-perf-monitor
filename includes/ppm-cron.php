<?php
/**
 * Retention and alert cron schedules.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Schedule the daily cleanup if it is missing.
 */
function ppm_schedule_cleanup() {
	if ( ! wp_next_scheduled( PPM_CRON_CLEANUP ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', PPM_CRON_CLEANUP );
	}
}

/**
 * Remove the cleanup schedule.
 */
function ppm_unschedule_cleanup() {
	$timestamp = wp_next_scheduled( PPM_CRON_CLEANUP );
	while ( $timestamp ) {
		wp_unschedule_event( $timestamp, PPM_CRON_CLEANUP );
		$timestamp = wp_next_scheduled( PPM_CRON_CLEANUP );
	}
}

/**
 * Cron callback: drop records past the retention window.
 */
function ppm_run_cleanup() {
	ppm_purge_old_records();
}
add_action( PPM_CRON_CLEANUP, 'ppm_run_cleanup' );

/**
 * Keep schedules alive on regular admin visits.
 */
function ppm_ensure_cron_schedules() {
	ppm_schedule_cleanup();
	ppm_schedule_alerts();
}
add_action( 'admin_init', 'ppm_ensure_cron_schedules' );
