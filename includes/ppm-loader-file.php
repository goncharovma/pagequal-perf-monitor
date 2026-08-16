<?php
/**
 * Installs and removes the mu-plugin loader that starts measuring before plugins load.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bundled loader source.
 *
 * @return string
 */
function ppm_loader_source_path() {
	return PPM_DIR . 'mu-plugin/pagequal-perf-loader.php';
}

/**
 * Destination inside the mu-plugins directory.
 *
 * @return string
 */
function ppm_loader_target_path() {
	$dir = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';

	return rtrim( $dir, '/\\' ) . '/pagequal-perf-loader.php';
}

/**
 * Legacy loader path from the previous plugin slug.
 *
 * @return string
 */
function ppm_loader_legacy_target_path() {
	$dir = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';

	return rtrim( $dir, '/\\' ) . '/provodniq-perf-loader.php';
}

/**
 * Current state of the loader for the admin UI.
 *
 * @return array<string, mixed>
 */
function ppm_loader_status() {
	$source = ppm_loader_source_path();
	$target = ppm_loader_target_path();
	$dir    = dirname( $target );

	$installed = file_exists( $target );
	$current   = false;
	if ( $installed && file_exists( $source ) ) {
		$current = md5_file( $target ) === md5_file( $source );
	}

	return array(
		'installed'   => $installed,
		'up_to_date'  => $current,
		'target'      => $target,
		'writable'    => $installed ? wp_is_writable( $target ) : ( is_dir( $dir ) ? wp_is_writable( $dir ) : wp_is_writable( dirname( $dir ) ) ),
		'early_start' => defined( 'PPM_REQUEST_START' ),
		'savequeries' => defined( 'SAVEQUERIES' ) && SAVEQUERIES,
	);
}

/**
 * Copy the loader into mu-plugins and remove the legacy filename if present.
 *
 * @return true|WP_Error
 */
function ppm_loader_install() {
	$source = ppm_loader_source_path();
	$target = ppm_loader_target_path();
	$dir    = dirname( $target );

	if ( ! file_exists( $source ) ) {
		return new WP_Error( 'ppm_loader_source_missing', ppm__( 'Loader file not found in the plugin.' ) );
	}

	if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
		return new WP_Error(
			'ppm_loader_mkdir_failed',
			sprintf(
				/* translators: %s: directory path */
				ppm__( 'Could not create directory %s. Copy the loader manually.' ),
				$dir
			)
		);
	}

	if ( ! copy( $source, $target ) ) {
		return new WP_Error(
			'ppm_loader_copy_failed',
			sprintf(
				/* translators: %s: file path */
				ppm__( 'Could not write %s. Copy mu-plugin/pagequal-perf-loader.php there manually.' ),
				$target
			)
		);
	}

	$legacy = ppm_loader_legacy_target_path();
	if ( file_exists( $legacy ) && $legacy !== $target ) {
		wp_delete_file( $legacy );
	}

	return true;
}

/**
 * Remove the loader from mu-plugins (current and legacy names).
 *
 * @return true|WP_Error
 */
function ppm_loader_uninstall() {
	$targets = array_unique(
		array(
			ppm_loader_target_path(),
			ppm_loader_legacy_target_path(),
		)
	);

	foreach ( $targets as $target ) {
		if ( ! file_exists( $target ) ) {
			continue;
		}
		wp_delete_file( $target );
		if ( file_exists( $target ) ) {
			return new WP_Error(
				'ppm_loader_delete_failed',
				sprintf(
					/* translators: %s: file path */
					ppm__( 'Could not delete %s. Delete the file manually.' ),
					$target
				)
			);
		}
	}

	return true;
}
