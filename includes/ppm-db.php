<?php
/**
 * Database schema and table helpers.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Request summary rows (one per recorded request).
 *
 * @return string
 */
function ppm_table_requests() {
	global $wpdb;
	return esc_sql( $wpdb->prefix . 'ppm_requests' );
}

/**
 * Heavy per-request payloads, kept apart so listings stay fast.
 *
 * @return string
 */
function ppm_table_details() {
	global $wpdb;
	return esc_sql( $wpdb->prefix . 'ppm_request_details' );
}

/**
 * Per-request attributed milliseconds by component.
 *
 * @return string
 */
function ppm_table_attr() {
	global $wpdb;
	return esc_sql( $wpdb->prefix . 'ppm_request_attr' );
}

/**
 * Create/update tables via dbDelta.
 */
function ppm_create_or_update_tables() {
	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset  = $wpdb->get_charset_collate();
	$requests = ppm_table_requests();
	$details  = ppm_table_details();
	$attr     = ppm_table_attr();

	$sql_requests = "CREATE TABLE {$requests} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		context varchar(16) NOT NULL DEFAULT 'frontend',
		method varchar(10) NOT NULL DEFAULT 'GET',
		status_code smallint(5) unsigned NOT NULL DEFAULT 0,
		url varchar(500) NOT NULL DEFAULT '',
		path varchar(255) NOT NULL DEFAULT '',
		url_key char(32) NOT NULL DEFAULT '',
		path_key char(32) NOT NULL DEFAULT '',
		template varchar(191) NOT NULL DEFAULT '',
		object_type varchar(48) NOT NULL DEFAULT '',
		object_id bigint(20) unsigned NOT NULL DEFAULT 0,
		category_id bigint(20) unsigned NOT NULL DEFAULT 0,
		is_bot tinyint(1) NOT NULL DEFAULT 0,
		total_ms int(10) unsigned NOT NULL DEFAULT 0,
		wp_ms int(10) unsigned NOT NULL DEFAULT 0,
		db_ms int(10) unsigned NOT NULL DEFAULT 0,
		db_queries int(10) unsigned NOT NULL DEFAULT 0,
		http_ms int(10) unsigned NOT NULL DEFAULT 0,
		http_calls int(10) unsigned NOT NULL DEFAULT 0,
		memory_peak_kb int(10) unsigned NOT NULL DEFAULT 0,
		is_deep tinyint(1) NOT NULL DEFAULT 0,
		is_logged_in tinyint(1) NOT NULL DEFAULT 0,
		user_id bigint(20) unsigned NOT NULL DEFAULT 0,
		object_cache tinyint(1) NOT NULL DEFAULT 0,
		reason varchar(16) NOT NULL DEFAULT 'slow',
		top_component varchar(191) NOT NULL DEFAULT '',
		top_hint varchar(255) NOT NULL DEFAULT '',
		attr_known_ms int(10) unsigned NOT NULL DEFAULT 0,
		attr_unexplained_ms int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (id),
		KEY created_total (created_at, total_ms),
		KEY url_key_created (url_key, created_at),
		KEY path_key_created (path_key, created_at),
		KEY total_ms (total_ms),
		KEY is_bot_created (is_bot, created_at),
		KEY object_type_created (object_type, created_at),
		KEY category_created (category_id, created_at)
	) {$charset};";

	$sql_details = "CREATE TABLE {$details} (
		request_id bigint(20) unsigned NOT NULL,
		marks_json longtext NULL,
		queries_json longtext NULL,
		query_groups_json longtext NULL,
		hooks_json longtext NULL,
		http_json longtext NULL,
		meta_json longtext NULL,
		PRIMARY KEY  (request_id)
	) {$charset};";

	$sql_attr = "CREATE TABLE {$attr} (
		request_id bigint(20) unsigned NOT NULL,
		component varchar(191) NOT NULL DEFAULT '',
		kind varchar(24) NOT NULL DEFAULT 'code',
		ms int(10) unsigned NOT NULL DEFAULT 0,
		http_ms int(10) unsigned NOT NULL DEFAULT 0,
		sql_ms int(10) unsigned NOT NULL DEFAULT 0,
		hooks_ms int(10) unsigned NOT NULL DEFAULT 0,
		php_ms int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (request_id, component),
		KEY component_ms (component, ms)
	) {$charset};";

	dbDelta( $sql_requests );
	dbDelta( $sql_details );
	dbDelta( $sql_attr );

	$previous = (string) get_option( PPM_OPTION_DB_VERSION, '' );
	update_option( PPM_OPTION_DB_VERSION, PPM_DB_VERSION, false );

	if ( version_compare( $previous ? $previous : '0', '1.1.0', '<' ) ) {
		ppm_backfill_filter_columns();
	}
}

/**
 * One-shot fill for is_bot / category_id after schema upgrade.
 */
function ppm_backfill_filter_columns() {
	global $wpdb;

	$requests = ppm_table_requests();
	$details  = ppm_table_details();

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$wpdb->query(
		"UPDATE {$requests} r
		INNER JOIN {$details} d ON d.request_id = r.id
		SET r.is_bot = 1
		WHERE r.is_bot = 0
			AND d.meta_json LIKE '%\"is_bot\":true%'"
	);

	$wpdb->query(
		"UPDATE {$requests}
		SET category_id = object_id
		WHERE category_id = 0
			AND object_type = 'term:category'
			AND object_id > 0"
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
}

/**
 * Delete records older than the retention window.
 *
 * @param int|null $days Retention in days; falls back to settings.
 * @return int Deleted request rows.
 */
function ppm_purge_old_records( $days = null ) {
	global $wpdb;

	$days = null === $days ? (int) ppm_setting( 'retention_days', 7 ) : (int) $days;
	$days = max( 1, $days );

	$cutoff   = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
	$requests = ppm_table_requests();
	$details  = ppm_table_details();
	$attr     = ppm_table_attr();

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$deleted = (int) $wpdb->query(
		$wpdb->prepare( "DELETE FROM {$requests} WHERE created_at < %s", $cutoff ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	);

	$wpdb->query(
		"DELETE d FROM {$details} d LEFT JOIN {$requests} r ON r.id = d.request_id WHERE r.id IS NULL" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	);
	$wpdb->query(
		"DELETE a FROM {$attr} a LEFT JOIN {$requests} r ON r.id = a.request_id WHERE r.id IS NULL" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter

	return $deleted;
}

/**
 * Remove every collected record.
 *
 * @return int Deleted request rows.
 */
function ppm_purge_all_records() {
	global $wpdb;

	$requests = ppm_table_requests();
	$details  = ppm_table_details();
	$attr     = ppm_table_attr();

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$deleted = (int) $wpdb->query( "DELETE FROM {$requests}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$details}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$attr}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	// phpcs:enable WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter

	return $deleted;
}

/**
 * Drop plugin tables (used by uninstall).
 */
function ppm_drop_tables() {
	global $wpdb;

	$requests = ppm_table_requests();
	$details  = ppm_table_details();
	$attr     = ppm_table_attr();

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$wpdb->query( "DROP TABLE IF EXISTS {$attr}" );
	$wpdb->query( "DROP TABLE IF EXISTS {$details}" );
	$wpdb->query( "DROP TABLE IF EXISTS {$requests}" );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
}
