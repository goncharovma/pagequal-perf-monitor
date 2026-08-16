<?php
/**
 * Read side: aggregation for the admin table and per-request detail.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Normalize list arguments coming from the REST layer.
 *
 * @param array<string, mixed> $args Raw args.
 * @return array<string, mixed>
 */
function ppm_normalize_list_args( array $args ) {
	$hours       = isset( $args['hours'] ) ? (int) $args['hours'] : 24;
	$group       = isset( $args['group'] ) ? (string) $args['group'] : 'url';
	$order       = isset( $args['order'] ) ? (string) $args['order'] : 'worst_ms';
	$context     = isset( $args['context'] ) ? (string) $args['context'] : '';
	$audience    = isset( $args['audience'] ) ? (string) $args['audience'] : '';
	$object_type = isset( $args['object_type'] ) ? (string) $args['object_type'] : '';
	$category_id = isset( $args['category_id'] ) ? (int) $args['category_id'] : 0;

	$orders = array(
		'worst_ms'  => 'worst_ms DESC',
		'avg_ms'    => 'avg_ms DESC',
		'hits'      => 'hits DESC',
		'last_seen' => 'last_seen DESC',
	);

	// Accepts both the raw value and an already normalized one, so passing the
	// result of this function back into it stays safe.
	$group_column = in_array( $group, array( 'path', 'path_key' ), true ) ? 'path_key' : 'url_key';

	return array(
		'hours'       => max( 1, min( 24 * 90, $hours ) ),
		'group'       => $group_column,
		'order'       => isset( $orders[ $order ] ) ? $orders[ $order ] : ( in_array( $order, $orders, true ) ? $order : $orders['worst_ms'] ),
		'context'     => in_array( $context, array( 'frontend', 'admin', 'ajax', 'rest', 'cron', 'cli' ), true ) ? $context : '',
		'audience'    => in_array( $audience, array( 'human', 'bot' ), true ) ? $audience : '',
		'object_type' => ppm_truncate( $object_type, 48 ),
		'category_id' => max( 0, $category_id ),
		'component'   => isset( $args['component'] ) ? ppm_truncate( (string) $args['component'], 191 ) : '',
		'min_ms'      => isset( $args['min_ms'] ) ? max( 0, (int) $args['min_ms'] ) : 0,
		'limit'       => isset( $args['limit'] ) ? max( 1, min( 500, (int) $args['limit'] ) ) : 50,
		'group_key'   => isset( $args['group_key'] ) ? (string) $args['group_key'] : '',
		'from'        => isset( $args['from'] ) ? (string) $args['from'] : '',
		'to'          => isset( $args['to'] ) ? (string) $args['to'] : '',
	);
}

/**
 * Shared WHERE clause for list/summary/request queries.
 *
 * @param array<string, mixed> $args Normalized or raw list args.
 * @param bool                 $with_min_ms Include total_ms threshold (list rows).
 * @return array{0:string,1:array<int,mixed>,2:array<string,mixed>}
 */
function ppm_query_where( array $args, $with_min_ms = true ) {
	$args = ppm_normalize_list_args( $args );

	$from = $args['from'];
	$to   = $args['to'];
	if ( '' !== $from && '' !== $to && preg_match( '/^\d{4}-\d{2}-\d{2} /', $from ) && preg_match( '/^\d{4}-\d{2}-\d{2} /', $to ) ) {
		$where  = 'created_at >= %s AND created_at < %s';
		$params = array( $from, $to );
	} else {
		$where  = 'created_at >= %s';
		$params = array( ppm_window_cutoff( $args['hours'] ) );
	}

	if ( $with_min_ms ) {
		$where   .= ' AND total_ms >= %d';
		$params[] = $args['min_ms'];
	}

	if ( '' !== $args['context'] ) {
		$where   .= ' AND context = %s';
		$params[] = $args['context'];
	}

	if ( 'bot' === $args['audience'] ) {
		$where .= ' AND is_bot = 1';
	} elseif ( 'human' === $args['audience'] ) {
		$where .= ' AND is_bot = 0';
	}

	if ( '' !== $args['object_type'] ) {
		$where   .= ' AND object_type = %s';
		$params[] = $args['object_type'];
	}

	if ( $args['category_id'] > 0 ) {
		$where   .= ' AND (category_id = %d OR (object_type = %s AND object_id = %d))';
		$params[] = $args['category_id'];
		$params[] = 'term:category';
		$params[] = $args['category_id'];
	}

	if ( '' !== $args['component'] ) {
		$attr_table = ppm_table_attr();
		$keys       = ppm_component_match_keys( $args['component'] );
		$in         = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$where     .= " AND (
			id IN (SELECT request_id FROM {$attr_table} WHERE component IN ({$in}))
			OR top_component IN ({$in})
		)";
		$params     = array_merge( $params, $keys, $keys );
	}

	return array( $where, $params, $args );
}

/**
 * UTC cutoff for a rolling window.
 *
 * @param int $hours Window size.
 * @return string MySQL datetime.
 */
function ppm_window_cutoff( $hours ) {
	return gmdate( 'Y-m-d H:i:s', time() - ( max( 1, (int) $hours ) * HOUR_IN_SECONDS ) );
}

/**
 * Aggregated rows: one line per URL (or per path), worst first.
 *
 * @param array<string, mixed> $args List args.
 * @return array<int, array<string, mixed>>
 */
function ppm_query_url_rows( array $args ) {
	global $wpdb;

	list( $where, $params, $args ) = ppm_query_where( $args, true );
	$table = ppm_table_requests();
	$key   = $args['group'];

	$params[] = $args['limit'];

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT {$key} AS group_key,
			MAX(url) AS url,
			MAX(path) AS path,
			COUNT(*) AS hits,
			MAX(total_ms) AS worst_ms,
			ROUND(AVG(total_ms)) AS avg_ms,
			MAX(db_ms) AS db_ms,
			MAX(db_queries) AS db_queries,
			MAX(http_ms) AS http_ms,
			MAX(memory_peak_kb) AS memory_peak_kb,
			MAX(created_at) AS last_seen,
			MAX(context) AS context,
			MAX(is_deep) AS has_deep,
			MAX(is_bot) AS has_bot,
			MIN(is_bot) AS all_bots,
			SUBSTRING_INDEX(GROUP_CONCAT(id ORDER BY total_ms DESC), ',', 1) AS worst_id,
			SUBSTRING_INDEX(GROUP_CONCAT(top_hint ORDER BY total_ms DESC SEPARATOR '|~|'), '|~|', 1) AS top_hint,
			SUBSTRING_INDEX(GROUP_CONCAT(top_component ORDER BY total_ms DESC SEPARATOR '|~|'), '|~|', 1) AS top_component,
			SUBSTRING_INDEX(GROUP_CONCAT(object_type ORDER BY total_ms DESC SEPARATOR '|~|'), '|~|', 1) AS object_type
		FROM {$table}
		WHERE {$where}
		GROUP BY {$key}
		ORDER BY {$args['order']}
		LIMIT %d",
			$params
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

	if ( ! is_array( $rows ) ) {
		return array();
	}

	return array_map( 'ppm_cast_url_row', $rows );
}

/**
 * Cast an aggregated row to numeric types for JSON output.
 *
 * @param array<string, mixed> $row Raw row.
 * @return array<string, mixed>
 */
function ppm_cast_url_row( array $row ) {
	$ints = array( 'hits', 'worst_ms', 'avg_ms', 'db_ms', 'db_queries', 'http_ms', 'memory_peak_kb', 'worst_id', 'has_deep', 'has_bot', 'all_bots' );
	foreach ( $ints as $key ) {
		if ( isset( $row[ $key ] ) ) {
			$row[ $key ] = (int) $row[ $key ];
		}
	}

	return $row;
}

/**
 * Window summary: volume, worst case and percentiles.
 *
 * @param array<string, mixed> $args List args.
 * @return array<string, mixed>
 */
function ppm_query_summary( array $args ) {
	global $wpdb;

	list( $where, $params, $args ) = ppm_query_where( $args, false );
	$table = ppm_table_requests();

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT COUNT(*) AS records,
				COUNT(DISTINCT url_key) AS urls,
				MAX(total_ms) AS worst_ms,
				ROUND(AVG(total_ms)) AS avg_ms,
				ROUND(AVG(db_queries)) AS avg_queries,
				ROUND(AVG(db_ms)) AS avg_db_ms,
				MAX(created_at) AS last_seen
			FROM {$table}
			WHERE {$where}",
			$params
		),
		ARRAY_A
	);

	$durations = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT total_ms FROM {$table} WHERE {$where} ORDER BY total_ms DESC LIMIT 2000",
			$params
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

	$records = is_array( $row ) ? (int) $row['records'] : 0;
	$p95     = 0;
	if ( is_array( $durations ) && ! empty( $durations ) ) {
		$index = (int) floor( $records * 0.05 );
		$index = min( max( 0, $index ), count( $durations ) - 1 );
		$p95   = (int) $durations[ $index ];
	}

	return array(
		'records'     => $records,
		'urls'        => is_array( $row ) ? (int) $row['urls'] : 0,
		'worst_ms'    => is_array( $row ) ? (int) $row['worst_ms'] : 0,
		'avg_ms'      => is_array( $row ) ? (int) $row['avg_ms'] : 0,
		'p95_ms'      => $p95,
		'avg_queries' => is_array( $row ) ? (int) $row['avg_queries'] : 0,
		'avg_db_ms'   => is_array( $row ) ? (int) $row['avg_db_ms'] : 0,
		'last_seen'   => is_array( $row ) ? (string) $row['last_seen'] : '',
		'hours'       => $args['hours'],
	);
}

/**
 * Bucket step (seconds) for the chart based on window length.
 *
 * @param int $hours Window hours.
 * @return int
 */
function ppm_timeseries_step( $hours ) {
	$hours = max( 1, (int) $hours );
	if ( $hours <= 6 ) {
		return 15 * MINUTE_IN_SECONDS;
	}
	if ( $hours <= 72 ) {
		return HOUR_IN_SECONDS;
	}

	return 6 * HOUR_IN_SECONDS;
}

/**
 * Time series for the overview chart: hits + avg/worst/p95 per bucket.
 *
 * @param array<string, mixed> $args List args.
 * @return array{step:int,points:array<int,array<string,mixed>>}
 */
function ppm_query_timeseries( array $args ) {
	global $wpdb;

	list( $where, $params, $args ) = ppm_query_where( $args, false );
	$table = ppm_table_requests();
	$hours = (int) $args['hours'];
	$step  = ppm_timeseries_step( $hours );
	$now   = time();
	$start = $now - ( $hours * HOUR_IN_SECONDS );
	$start = (int) ( floor( $start / $step ) * $step );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT UNIX_TIMESTAMP(created_at) AS ts, total_ms
			FROM {$table}
			WHERE {$where}
			ORDER BY created_at ASC
			LIMIT 20000",
			$params
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

	$buckets = array();
	if ( is_array( $rows ) ) {
		foreach ( $rows as $row ) {
			$ts = (int) $row['ts'];
			if ( $ts <= 0 ) {
				continue;
			}
			$key = (int) ( floor( $ts / $step ) * $step );
			if ( ! isset( $buckets[ $key ] ) ) {
				$buckets[ $key ] = array();
			}
			$buckets[ $key ][] = (int) $row['total_ms'];
		}
	}

	$points = array();
	for ( $t = $start; $t <= $now; $t += $step ) {
		$values = isset( $buckets[ $t ] ) ? $buckets[ $t ] : array();
		$hits   = count( $values );
		$worst  = $hits ? max( $values ) : 0;
		$avg    = $hits ? (int) round( array_sum( $values ) / $hits ) : 0;
		$p95    = 0;
		if ( $hits ) {
			rsort( $values, SORT_NUMERIC );
			$index = (int) floor( $hits * 0.05 );
			$index = min( max( 0, $index ), $hits - 1 );
			$p95   = (int) $values[ $index ];
		}

		$points[] = array(
			't'        => $t,
			'bucket'   => gmdate( 'Y-m-d H:i:s', $t ),
			'hits'     => $hits,
			'avg_ms'   => $avg,
			'worst_ms' => $worst,
			'p95_ms'   => $p95,
		);
	}

	return array(
		'step'   => $step,
		'points' => $points,
	);
}

/**
 * Top culprits by attributed milliseconds (SQL + HTTP + capped hooks).
 *
 * Older rows without attribution fall back to the single top_component heuristic.
 *
 * @param array<string, mixed> $args List args.
 * @return array<string, mixed>
 */
function ppm_query_culprits( array $args ) {
	global $wpdb;

	$args['component'] = '';
	list( $where, $params, $args ) = ppm_query_where( $args, false );
	$requests = ppm_table_requests();
	$attr     = ppm_table_attr();
	$limit    = 20;

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$totals = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT
				COALESCE(SUM(total_ms), 0) AS total_ms,
				COUNT(*) AS hits,
				COALESCE(SUM(attr_known_ms), 0) AS known_ms,
				COALESCE(SUM(attr_unexplained_ms), 0) AS unexplained_ms,
				SUM(CASE WHEN attr_known_ms > 0 OR attr_unexplained_ms > 0 THEN 1 ELSE 0 END) AS attributed_hits
			FROM {$requests}
			WHERE {$where}",
			$params
		),
		ARRAY_A
	);

	$measured = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT
				a.component AS component,
				MAX(a.kind) AS kind,
				COUNT(DISTINCT a.request_id) AS hits,
				SUM(a.ms) AS total_ms,
				SUM(a.http_ms) AS http_ms,
				SUM(a.sql_ms) AS sql_ms,
				SUM(a.hooks_ms) AS hooks_ms,
				SUM(a.php_ms) AS php_ms,
				ROUND(AVG(a.ms)) AS avg_ms,
				MAX(a.ms) AS worst_ms
			FROM {$attr} a
			INNER JOIN {$requests} r ON r.id = a.request_id
			WHERE {$where}
			GROUP BY a.component
			ORDER BY total_ms DESC
			LIMIT %d",
			array_merge( $params, array( 40 ) )
		),
		ARRAY_A
	);

	$legacy = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT
				CASE
					WHEN r.top_component IS NULL OR r.top_component = '' THEN 'unexplained'
					ELSE r.top_component
				END AS component,
				COUNT(*) AS hits,
				SUM(r.total_ms) AS total_ms,
				ROUND(AVG(r.total_ms)) AS avg_ms,
				MAX(r.total_ms) AS worst_ms
			FROM {$requests} r
			LEFT JOIN {$attr} a ON a.request_id = r.id
			WHERE {$where}
				AND a.request_id IS NULL
			GROUP BY component",
			$params
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

	$grand_total = is_array( $totals ) ? (int) $totals['total_ms'] : 0;
	$grand_hits  = is_array( $totals ) ? (int) $totals['hits'] : 0;
	$known_ms    = is_array( $totals ) ? (int) $totals['known_ms'] : 0;
	$unexp_ms    = is_array( $totals ) ? (int) $totals['unexplained_ms'] : 0;
	$attr_hits   = is_array( $totals ) ? (int) $totals['attributed_hits'] : 0;

	$merged = array();

	if ( is_array( $measured ) ) {
		foreach ( $measured as $row ) {
			$key = (string) $row['component'];
			$merged[ $key ] = array(
				'component' => $key,
				'kind'      => ppm_component_kind( $key ),
				'hits'      => (int) $row['hits'],
				'total_ms'  => (int) $row['total_ms'],
				'http_ms'   => (int) $row['http_ms'],
				'sql_ms'    => (int) $row['sql_ms'],
				'hooks_ms'  => (int) $row['hooks_ms'],
				'php_ms'    => (int) $row['php_ms'],
				'avg_ms'    => (int) $row['avg_ms'],
				'worst_ms'  => (int) $row['worst_ms'],
				'source'    => 'measured',
			);
		}
	}

	$legacy_ms = 0;
	if ( is_array( $legacy ) ) {
		foreach ( $legacy as $row ) {
			$key       = ppm_guess_component_key( (string) $row['component'] );
			$legacy_ms += (int) $row['total_ms'];
			if ( isset( $merged[ $key ] ) ) {
				$merged[ $key ]['hits']     += (int) $row['hits'];
				$merged[ $key ]['total_ms'] += (int) $row['total_ms'];
				$merged[ $key ]['worst_ms']  = max( $merged[ $key ]['worst_ms'], (int) $row['worst_ms'] );
				$merged[ $key ]['avg_ms']    = $merged[ $key ]['hits'] > 0
					? (int) round( $merged[ $key ]['total_ms'] / $merged[ $key ]['hits'] )
					: 0;
				$merged[ $key ]['source']    = 'mixed';
				continue;
			}
			$merged[ $key ] = array(
				'component' => $key,
				'kind'      => ppm_component_kind( $key ),
				'hits'      => (int) $row['hits'],
				'total_ms'  => (int) $row['total_ms'],
				'http_ms'   => 0,
				'sql_ms'    => 0,
				'hooks_ms'  => 0,
				'php_ms'    => 0,
				'avg_ms'    => (int) $row['avg_ms'],
				'worst_ms'  => (int) $row['worst_ms'],
				'source'    => 'heuristic',
			);
		}
	}

	usort(
		$merged,
		static function ( $a, $b ) {
			return $b['total_ms'] <=> $a['total_ms'];
		}
	);

	$unexplained_row = null;
	$out             = array();
	foreach ( $merged as $row ) {
		$row['share'] = $grand_total > 0 ? round( ( $row['total_ms'] / $grand_total ) * 100, 1 ) : 0;
		if ( 'unexplained' === $row['component'] ) {
			$unexplained_row = $row;
			continue;
		}
		if ( count( $out ) < $limit ) {
			$out[] = $row;
		}
	}
	if ( null !== $unexplained_row ) {
		$out[] = $unexplained_row;
	}

	$measured_ms = $known_ms + $unexp_ms;

	return array(
		'total_ms'        => $grand_total,
		'hits'            => $grand_hits,
		'known_ms'        => $known_ms,
		'unexplained_ms'  => $unexp_ms,
		'legacy_ms'       => $legacy_ms,
		'measured_ms'     => $measured_ms,
		'attributed_hits' => $attr_hits,
		'rows'            => $out,
	);
}

/**
 * Attribution rows for one request.
 *
 * @param int $request_id Request id.
 * @return array<string, mixed>
 */
function ppm_query_request_attribution( $request_id ) {
	global $wpdb;

	$request_id = (int) $request_id;
	$table      = ppm_table_attr();

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT component, kind, ms, http_ms, sql_ms, hooks_ms, php_ms
			FROM {$table}
			WHERE request_id = %d
			ORDER BY ms DESC",
			$request_id
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

	$out      = array();
	$known    = 0;
	$unexp    = 0;
	if ( is_array( $rows ) ) {
		foreach ( $rows as $row ) {
			$ms   = (int) $row['ms'];
			$item = array(
				'component' => (string) $row['component'],
				'kind'      => (string) $row['kind'] !== '' ? (string) $row['kind'] : ppm_component_kind( (string) $row['component'] ),
				'ms'        => $ms,
				'http_ms'   => (int) $row['http_ms'],
				'sql_ms'    => (int) $row['sql_ms'],
				'hooks_ms'  => (int) $row['hooks_ms'],
				'php_ms'    => (int) $row['php_ms'],
			);
			$out[] = $item;
			if ( 'unexplained' === $item['component'] ) {
				$unexp += $ms;
			} else {
				$known += $ms;
			}
		}
	}

	return array(
		'known_ms'       => $known,
		'unexplained_ms' => $unexp,
		'rows'           => $out,
	);
}

/**
 * Distinct object types / categories for toolbar selects (current window + context/audience only).
 *
 * @param array<string, mixed> $args List args.
 * @return array{object_types:array<int,array{value:string,label:string}>,categories:array<int,array{value:int,label:string}>}
 */
function ppm_query_filter_options( array $args ) {
	global $wpdb;

	// Options ignore object_type / category so the dropdowns stay populated while filtered.
	$base               = ppm_normalize_list_args( $args );
	$base['object_type'] = '';
	$base['category_id'] = 0;

	list( $where, $params ) = ppm_query_where( $base, false );
	$table = ppm_table_requests();

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$types = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT object_type FROM {$table}
			WHERE {$where} AND object_type <> ''
			ORDER BY object_type ASC
			LIMIT 200",
			$params
		)
	);

	$cat_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT category_id FROM {$table}
			WHERE {$where} AND category_id > 0
			ORDER BY category_id ASC
			LIMIT 200",
			$params
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

	$object_types = array();
	if ( is_array( $types ) ) {
		foreach ( $types as $type ) {
			$type = (string) $type;
			if ( '' === $type ) {
				continue;
			}
			$object_types[] = array(
				'value' => $type,
				'label' => ppm_object_type_label( $type ),
			);
		}
	}

	$categories = array();
	if ( is_array( $cat_ids ) ) {
		foreach ( $cat_ids as $cat_id ) {
			$cat_id = (int) $cat_id;
			if ( $cat_id <= 0 ) {
				continue;
			}
			$term = get_term( $cat_id, 'category' );
			$categories[] = array(
				'value' => $cat_id,
				'label' => ( $term && ! is_wp_error( $term ) ) ? (string) $term->name : ( '#' . $cat_id ),
			);
		}
		usort(
			$categories,
			static function ( $a, $b ) {
				return strcasecmp( (string) $a['label'], (string) $b['label'] );
			}
		);
	}

	return array(
		'object_types' => $object_types,
		'categories'   => $categories,
	);
}

/**
 * Human-readable label for a stored object_type key.
 *
 * @param string $type Stored value like post:hotel.
 * @return string
 */
function ppm_object_type_label( $type ) {
	$type = (string) $type;

	if ( 0 === strpos( $type, 'post:' ) ) {
		$pt = substr( $type, 5 );
		$obj = get_post_type_object( $pt );
		$name = ( $obj && ! empty( $obj->labels->singular_name ) ) ? (string) $obj->labels->singular_name : $pt;
		return sprintf(
			/* translators: %s: post type singular name */
			ppm__( 'Post: %s' ),
			$name
		);
	}

	if ( 0 === strpos( $type, 'archive:' ) ) {
		$pt = substr( $type, 8 );
		$obj = get_post_type_object( $pt );
		$name = ( $obj && ! empty( $obj->labels->name ) ) ? (string) $obj->labels->name : $pt;
		return sprintf(
			/* translators: %s: post type name */
			ppm__( 'Archive: %s' ),
			$name
		);
	}

	if ( 0 === strpos( $type, 'term:' ) ) {
		$tax = substr( $type, 5 );
		$obj = get_taxonomy( $tax );
		$name = ( $obj && ! empty( $obj->labels->singular_name ) ) ? (string) $obj->labels->singular_name : $tax;
		return sprintf(
			/* translators: %s: taxonomy singular name */
			ppm__( 'Term: %s' ),
			$name
		);
	}

	$map = array(
		'home'   => ppm__( 'Home' ),
		'search' => ppm__( 'Search' ),
		'404'    => ppm__( '404' ),
		'user'   => ppm__( 'Author' ),
	);

	return isset( $map[ $type ] ) ? $map[ $type ] : $type;
}

/**
 * Individual requests behind one aggregated row.
 *
 * @param array<string, mixed> $args List args including group_key.
 * @return array<int, array<string, mixed>>
 */
function ppm_query_requests( array $args ) {
	global $wpdb;

	list( $where, $params, $args ) = ppm_query_where( $args, false );
	if ( '' === $args['group_key'] ) {
		return array();
	}

	$table = ppm_table_requests();
	$key   = $args['group'];

	$where    = "{$key} = %s AND {$where}";
	$params   = array_merge( array( $args['group_key'] ), $params );
	$params[] = $args['limit'];

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT id, created_at, context, method, status_code, url, total_ms, wp_ms, db_ms, db_queries,
				http_ms, http_calls, memory_peak_kb, is_deep, is_bot, is_logged_in, object_cache, reason,
				template, object_type, object_id, category_id, top_component, top_hint
			FROM {$table}
			WHERE {$where}
			ORDER BY total_ms DESC
			LIMIT %d",
			$params
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

	if ( ! is_array( $rows ) ) {
		return array();
	}

	return array_map( 'ppm_cast_request_row', $rows );
}

/**
 * Cast a request row to numeric types for JSON output.
 *
 * @param array<string, mixed> $row Raw row.
 * @return array<string, mixed>
 */
function ppm_cast_request_row( array $row ) {
	$ints = array(
		'id', 'status_code', 'total_ms', 'wp_ms', 'db_ms', 'db_queries', 'http_ms',
		'http_calls', 'memory_peak_kb', 'is_deep', 'is_bot', 'is_logged_in', 'object_cache',
		'object_id', 'category_id', 'attr_known_ms', 'attr_unexplained_ms',
	);
	foreach ( $ints as $key ) {
		if ( isset( $row[ $key ] ) ) {
			$row[ $key ] = (int) $row[ $key ];
		}
	}

	return $row;
}

/**
 * Full detail for one request.
 *
 * @param int $request_id Request id.
 * @return array<string, mixed>|null
 */
function ppm_query_request_detail( $request_id ) {
	global $wpdb;

	$request_id = (int) $request_id;
	$requests   = ppm_table_requests();
	$details    = ppm_table_details();

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$row = $wpdb->get_row(
		$wpdb->prepare( "SELECT * FROM {$requests} WHERE id = %d", $request_id ),
		ARRAY_A
	);
	if ( ! is_array( $row ) ) {
		return null;
	}

	$detail = $wpdb->get_row(
		$wpdb->prepare( "SELECT * FROM {$details} WHERE request_id = %d", $request_id ),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

	$decode = static function ( $json ) {
		if ( ! is_string( $json ) || '' === $json ) {
			return array();
		}
		$value = json_decode( $json, true );

		return is_array( $value ) ? $value : array();
	};

	$http = $decode( isset( $detail['http_json'] ) ? $detail['http_json'] : '' );
	foreach ( $http as $i => $call ) {
		if ( ! empty( $call['error'] ) && is_string( $call['error'] ) ) {
			$http[ $i ]['error'] = ppm__( $call['error'] );
		}
	}

	return array(
		'request'      => ppm_cast_request_row( $row ),
		'marks'        => $decode( isset( $detail['marks_json'] ) ? $detail['marks_json'] : '' ),
		'queries'      => $decode( isset( $detail['queries_json'] ) ? $detail['queries_json'] : '' ),
		'query_groups' => $decode( isset( $detail['query_groups_json'] ) ? $detail['query_groups_json'] : '' ),
		'hooks'        => $decode( isset( $detail['hooks_json'] ) ? $detail['hooks_json'] : '' ),
		'http'         => $http,
		'meta'         => $decode( isset( $detail['meta_json'] ) ? $detail['meta_json'] : '' ),
		'attribution'  => ppm_query_request_attribution( $request_id ),
	);
}

/**
 * Resolve GROUP BY column for compare/export dimensions.
 *
 * @param string $dimension url|path|object_type.
 * @return string
 */
function ppm_dimension_column( $dimension ) {
	$dimension = (string) $dimension;
	if ( 'path' === $dimension ) {
		return 'path_key';
	}
	if ( 'object_type' === $dimension ) {
		return 'object_type';
	}

	return 'url_key';
}

/**
 * Aggregated rows for an absolute UTC window, grouped by dimension.
 *
 * @param array<string, mixed> $args Must include from, to; dimension optional.
 * @return array<int, array<string, mixed>>
 */
function ppm_query_dimension_rows( array $args ) {
	global $wpdb;

	$dimension = isset( $args['dimension'] ) ? (string) $args['dimension'] : 'url';
	$key       = ppm_dimension_column( $dimension );
	$args      = array_merge(
		$args,
		array(
			'group' => ( 'object_type' === $dimension ) ? 'url' : $dimension,
		)
	);

	list( $where, $params, $args ) = ppm_query_where( $args, true );
	$table = ppm_table_requests();

	if ( 'object_type' === $key ) {
		$where .= " AND object_type <> ''";
	}

	$params[] = $args['limit'];

	$label_sql = 'object_type' === $key
		? 'MAX(object_type) AS label'
		: 'MAX(url) AS url, MAX(path) AS path, SUBSTRING_INDEX(GROUP_CONCAT(object_type ORDER BY total_ms DESC SEPARATOR \'|~|\'), \'|~|\', 1) AS object_type';

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT {$key} AS group_key,
			{$label_sql},
			COUNT(*) AS hits,
			MAX(total_ms) AS worst_ms,
			ROUND(AVG(total_ms)) AS avg_ms,
			MAX(db_ms) AS db_ms,
			MAX(db_queries) AS db_queries,
			MAX(http_ms) AS http_ms,
			MAX(created_at) AS last_seen,
			SUBSTRING_INDEX(GROUP_CONCAT(top_hint ORDER BY total_ms DESC SEPARATOR '|~|'), '|~|', 1) AS top_hint
		FROM {$table}
		WHERE {$where}
		GROUP BY {$key}
		ORDER BY {$args['order']}
		LIMIT %d",
			$params
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

	if ( ! is_array( $rows ) ) {
		return array();
	}

	$out = array();
	foreach ( $rows as $row ) {
		$row = ppm_cast_url_row( $row );
		if ( 'object_type' === $dimension ) {
			$type         = (string) ( $row['group_key'] ?? '' );
			$row['label'] = '' !== $type ? ppm_object_type_label( $type ) : ppm__( '—' );
			$row['url']   = $row['label'];
			$row['path']  = $type;
		}
		$out[] = $row;
	}

	return $out;
}

/**
 * Compare current period vs previous period of the same length.
 *
 * @param array<string, mixed> $args dimension, days (7), plus list filters.
 * @return array<string, mixed>
 */
function ppm_query_compare( array $args ) {
	$days      = isset( $args['days'] ) ? max( 1, min( 30, (int) $args['days'] ) ) : 7;
	$dimension = isset( $args['dimension'] ) ? (string) $args['dimension'] : 'url';
	if ( ! in_array( $dimension, array( 'url', 'path', 'object_type' ), true ) ) {
		$dimension = 'url';
	}

	$now           = time();
	$current_from  = gmdate( 'Y-m-d H:i:s', $now - ( $days * DAY_IN_SECONDS ) );
	$current_to    = gmdate( 'Y-m-d H:i:s', $now );
	$previous_from = gmdate( 'Y-m-d H:i:s', $now - ( 2 * $days * DAY_IN_SECONDS ) );
	$previous_to   = $current_from;

	$base = array_merge(
		$args,
		array(
			'dimension' => $dimension,
			'limit'     => isset( $args['limit'] ) ? (int) $args['limit'] : 50,
			'order'     => isset( $args['order'] ) ? (string) $args['order'] : 'worst_ms',
			'min_ms'    => isset( $args['min_ms'] ) ? (int) $args['min_ms'] : 0,
		)
	);

	$current_rows = ppm_query_dimension_rows(
		array_merge( $base, array( 'from' => $current_from, 'to' => $current_to ) )
	);
	$previous_rows = ppm_query_dimension_rows(
		array_merge( $base, array( 'from' => $previous_from, 'to' => $previous_to, 'limit' => 500 ) )
	);

	$prev_map = array();
	foreach ( $previous_rows as $row ) {
		$prev_map[ (string) $row['group_key'] ] = $row;
	}

	$current_summary  = ppm_query_summary( array_merge( $base, array( 'from' => $current_from, 'to' => $current_to ) ) );
	$previous_summary = ppm_query_summary( array_merge( $base, array( 'from' => $previous_from, 'to' => $previous_to ) ) );

	$merged = array();
	foreach ( $current_rows as $row ) {
		$key  = (string) $row['group_key'];
		$prev = isset( $prev_map[ $key ] ) ? $prev_map[ $key ] : null;
		$cur_avg  = (int) $row['avg_ms'];
		$prev_avg = $prev ? (int) $prev['avg_ms'] : 0;
		$delta_ms = $prev ? ( $cur_avg - $prev_avg ) : null;
		$delta_pct = ( null !== $delta_ms && $prev_avg > 0 )
			? round( ( $delta_ms / $prev_avg ) * 100, 1 )
			: null;

		$merged[] = array(
			'group_key'       => $key,
			'label'           => isset( $row['label'] ) ? (string) $row['label'] : (string) ( $row['url'] ?? $key ),
			'url'             => (string) ( $row['url'] ?? '' ),
			'path'            => (string) ( $row['path'] ?? '' ),
			'object_type'     => (string) ( $row['object_type'] ?? '' ),
			'current_hits'    => (int) $row['hits'],
			'current_avg_ms'  => $cur_avg,
			'current_worst_ms'=> (int) $row['worst_ms'],
			'previous_hits'   => $prev ? (int) $prev['hits'] : 0,
			'previous_avg_ms' => $prev_avg,
			'previous_worst_ms' => $prev ? (int) $prev['worst_ms'] : 0,
			'delta_avg_ms'    => $delta_ms,
			'delta_avg_pct'   => $delta_pct,
			'top_hint'        => (string) ( $row['top_hint'] ?? '' ),
			'is_new'          => null === $prev,
			'is_regression'   => null !== $delta_ms && $delta_ms >= 200 && ( null === $delta_pct || $delta_pct >= 15 ),
		);
	}

	usort(
		$merged,
		static function ( $a, $b ) {
			$ad = null === $a['delta_avg_ms'] ? -1 : (int) $a['delta_avg_ms'];
			$bd = null === $b['delta_avg_ms'] ? -1 : (int) $b['delta_avg_ms'];
			if ( $ad === $bd ) {
				return (int) $b['current_worst_ms'] <=> (int) $a['current_worst_ms'];
			}
			return $bd <=> $ad;
		}
	);

	return array(
		'days'              => $days,
		'dimension'         => $dimension,
		'current_from'      => $current_from,
		'current_to'        => $current_to,
		'previous_from'     => $previous_from,
		'previous_to'       => $previous_to,
		'current_summary'   => $current_summary,
		'previous_summary'  => $previous_summary,
		'rows'              => $merged,
		'retention_days'    => (int) ppm_setting( 'retention_days', 7 ),
		'needs_retention'   => (int) ppm_setting( 'retention_days', 7 ) < ( 2 * $days ),
	);
}
