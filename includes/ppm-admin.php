<?php
/**
 * Admin menu, page shell and asset loading.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register the admin menu entry.
 */
function ppm_admin_menu() {
	add_menu_page(
		ppm__( 'PageQual Performance' ),
		ppm__( 'PageQual Perf' ),
		PPM_CAPABILITY,
		PPM_MENU_SLUG,
		'ppm_admin_render_page',
		'dashicons-performance',
		59
	);
}
add_action( 'admin_menu', 'ppm_admin_menu' );

/**
 * Configuration handed to the admin script.
 *
 * @return array<string, mixed>
 */
function ppm_admin_config() {
	return array(
		'restUrl'   => esc_url_raw( trailingslashit( rest_url( PPM_REST_NAMESPACE ) ) ),
		'nonce'     => wp_create_nonce( 'wp_rest' ),
		'siteUrl'   => esc_url_raw( home_url( '/' ) ),
		'settings'  => ppm_settings(),
		'loader'    => ppm_loader_status(),
		'deep'      => ppm_is_deep_request(),
		'gmtOffset' => (float) get_option( 'gmt_offset', 0 ),
		'i18n'      => ppm_js_i18n(),
		'locale'    => ppm_resolve_locale(),
	);
}

/**
 * Enqueue assets on the monitor page only.
 *
 * @param string $hook_suffix Current admin page hook.
 */
function ppm_admin_enqueue( $hook_suffix ) {
	if ( 'toplevel_page_' . PPM_MENU_SLUG !== $hook_suffix ) {
		return;
	}

	$css = PPM_DIR . 'assets/css/admin.css';
	if ( file_exists( $css ) ) {
		wp_enqueue_style( 'pagequal-perf-monitor-admin', PPM_URL . 'assets/css/admin.css', array(), (string) filemtime( $css ) );
	}

	$js = PPM_DIR . 'assets/js/admin.js';
	if ( file_exists( $js ) ) {
		wp_enqueue_script( 'pagequal-perf-monitor-admin', PPM_URL . 'assets/js/admin.js', array(), (string) filemtime( $js ), true );
		wp_add_inline_script( 'pagequal-perf-monitor-admin', 'window.PPM_CONFIG = ' . wp_json_encode( ppm_admin_config() ) . ';', 'before' );
	}
}
add_action( 'admin_enqueue_scripts', 'ppm_admin_enqueue' );

/**
 * Render the page shell; the table itself is built by admin.js from the REST API.
 */
function ppm_admin_render_page() {
	if ( ! current_user_can( PPM_CAPABILITY ) ) {
		wp_die( esc_html( ppm__( 'Insufficient permissions.' ) ) );
	}

	echo '<div class="wrap ppm-wrap"><h1>' . esc_html( ppm__( 'PageQual Performance Monitor' ) ) . '</h1><div id="ppm-root"><p class="ppm-loading">' . esc_html( ppm__( 'Loading…' ) ) . '</p></div></div>';
}
