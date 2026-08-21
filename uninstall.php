<?php
/**
 * Removes tables, options and scheduled events.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/ppm-db.php';

ppm_drop_tables();

delete_option( 'ppm_settings' );
delete_option( 'ppm_db_version' );
delete_option( 'ppm_alert_state' );

foreach ( array( 'ppm_cleanup_event', 'ppm_alerts_event' ) as $ppm_hook ) {
	$ppm_cron = wp_next_scheduled( $ppm_hook );
	while ( $ppm_cron ) {
		wp_unschedule_event( $ppm_cron, $ppm_hook );
		$ppm_cron = wp_next_scheduled( $ppm_hook );
	}
}
