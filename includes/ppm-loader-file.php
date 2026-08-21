<?php
/**
 * Read-only status of an optional early loader. This plugin never writes to mu-plugins.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bundled sample path (not copied by the plugin).
 *
 * @return string
 */
function ppm_loader_source_path() {
	return PPM_DIR . 'mu-plugin/pagequal-perf-loader.php';
}

/**
 * Path a host may already have deployed into mu-plugins.
 *
 * @return string
 */
function ppm_loader_target_path() {
	$dir = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';

	return rtrim( $dir, '/\\' ) . '/pagequal-perf-loader.php';
}

/**
 * Current loader / early-start state for the admin UI.
 *
 * @return array<string, mixed>
 */
function ppm_loader_status() {
	$source = ppm_loader_source_path();
	$target = ppm_loader_target_path();

	$installed = file_exists( $target );
	$current   = false;
	if ( $installed && file_exists( $source ) ) {
		$current = md5_file( $target ) === md5_file( $source );
	}

	return array(
		'installed'   => $installed,
		'up_to_date'  => $current,
		'early_start' => defined( 'PPM_REQUEST_START' ),
		'savequeries' => defined( 'SAVEQUERIES' ) && SAVEQUERIES,
	);
}
