<?php
/**
 * Removes tables, options and the mu-plugin loader.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/ppm-db.php';

ppm_drop_tables();

delete_option( 'ppm_settings' );
delete_option( 'ppm_db_version' );
delete_option( 'ppm_alert_state' );

$ppm_mu = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
foreach ( array( 'pagequal-perf-loader.php', 'provodniq-perf-loader.php' ) as $ppm_loader_name ) {
	$ppm_loader = rtrim( $ppm_mu, '/\\' ) . '/' . $ppm_loader_name;
	if ( file_exists( $ppm_loader ) ) {
		wp_delete_file( $ppm_loader );
	}
}

foreach ( array( 'ppm_cleanup_event', 'ppm_alerts_event' ) as $ppm_hook ) {
	$ppm_cron = wp_next_scheduled( $ppm_hook );
	while ( $ppm_cron ) {
		wp_unschedule_event( $ppm_cron, $ppm_hook );
		$ppm_cron = wp_next_scheduled( $ppm_hook );
	}
}
