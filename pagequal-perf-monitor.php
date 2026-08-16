<?php
/**
 * Plugin Name:       PageQual Perf Monitor
 * Plugin URI:        https://wordpress.org/plugins/pagequal-perf-monitor/
 * Description:       Backend page-generation timing: WP load phases, slow SQL with file/line, external HTTP calls, heavy hooks. Admin table of slow pages over the last 24 hours.
 * Version:           1.3.4
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            Goncharov Mikhail
 * Author URI:        https://profiles.wordpress.org/mikhailgoncharov/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       pagequal-perf-monitor
 * Domain Path:       /languages
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

define( 'PPM_VERSION', '1.3.4' );
define( 'PPM_DB_VERSION', '1.3.0' );
define( 'PPM_PLUGIN_FILE', __FILE__ );
define( 'PPM_DIR', plugin_dir_path( __FILE__ ) );
define( 'PPM_URL', plugin_dir_url( __FILE__ ) );
define( 'PPM_CAPABILITY', 'manage_options' );
define( 'PPM_MENU_SLUG', 'pagequal-perf-monitor' );
define( 'PPM_REST_NAMESPACE', 'pagequal-perf/v1' );
define( 'PPM_OPTION_SETTINGS', 'ppm_settings' );
define( 'PPM_OPTION_DB_VERSION', 'ppm_db_version' );
define( 'PPM_DEEP_COOKIE', 'ppm_deep' );
define( 'PPM_CRON_CLEANUP', 'ppm_cleanup_event' );
define( 'PPM_CRON_ALERTS', 'ppm_alerts_event' );

require_once PPM_DIR . 'includes/ppm-settings.php';
require_once PPM_DIR . 'includes/ppm-db.php';
require_once PPM_DIR . 'includes/ppm-i18n.php';
require_once PPM_DIR . 'includes/ppm-attribution.php';
require_once PPM_DIR . 'includes/ppm-collector.php';
require_once PPM_DIR . 'includes/ppm-profiler-sql.php';
require_once PPM_DIR . 'includes/ppm-profiler-http.php';
require_once PPM_DIR . 'includes/ppm-profiler-hooks.php';
require_once PPM_DIR . 'includes/ppm-store.php';
require_once PPM_DIR . 'includes/ppm-query.php';
require_once PPM_DIR . 'includes/ppm-export.php';
require_once PPM_DIR . 'includes/ppm-alerts.php';
require_once PPM_DIR . 'includes/ppm-loader-file.php';
require_once PPM_DIR . 'includes/ppm-rest.php';
require_once PPM_DIR . 'includes/ppm-admin.php';
require_once PPM_DIR . 'includes/ppm-cron.php';

/**
 * Activation: schema + defaults + schedules.
 */
function ppm_activate() {
	ppm_create_or_update_tables();
	ppm_seed_defaults();
	ppm_schedule_cleanup();
	ppm_schedule_alerts();
}
register_activation_hook( __FILE__, 'ppm_activate' );

/**
 * Deactivation: stop cron only (keep data).
 */
function ppm_deactivate() {
	ppm_unschedule_cleanup();
	ppm_unschedule_alerts();
}
register_deactivation_hook( __FILE__, 'ppm_deactivate' );

/**
 * Lazy DB upgrades for existing installs.
 */
function ppm_maybe_upgrade_db() {
	if ( get_option( PPM_OPTION_DB_VERSION ) === PPM_DB_VERSION ) {
		return;
	}
	ppm_create_or_update_tables();
	ppm_schedule_cleanup();
	ppm_schedule_alerts();
}
add_action( 'init', 'ppm_maybe_upgrade_db', 5 );

ppm_collector_boot();
