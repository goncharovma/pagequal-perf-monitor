<?php
/**
 * Report export: CSV, JSON, HTML.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Build export payload from list args.
 *
 * @param array<string, mixed> $args List args.
 * @return array<string, mixed>
 */
function ppm_export_payload( array $args ) {
	$summary = ppm_query_summary( $args );
	$rows    = ppm_query_url_rows( $args );

	return array(
		'generated_at' => gmdate( 'c' ),
		'site'         => home_url( '/' ),
		'site_name'    => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		'filters'      => array(
			'hours'       => (int) ( $args['hours'] ?? 24 ),
			'group'       => (string) ( $args['group'] ?? 'url' ),
			'audience'    => (string) ( $args['audience'] ?? '' ),
			'context'     => (string) ( $args['context'] ?? '' ),
			'object_type' => (string) ( $args['object_type'] ?? '' ),
			'order'       => (string) ( $args['order'] ?? 'worst_ms' ),
		),
		'summary'      => $summary,
		'rows'         => $rows,
	);
}

/**
 * One CSV row (RFC 4180 quoting).
 *
 * @param array<int, mixed> $fields Cells.
 * @return string
 */
function ppm_csv_line( array $fields ) {
	$out = array();
	foreach ( $fields as $field ) {
		$field = (string) $field;
		if ( strpbrk( $field, "\",\n\r" ) !== false ) {
			$field = '"' . str_replace( '"', '""', $field ) . '"';
		}
		$out[] = $field;
	}

	return implode( ',', $out ) . "\n";
}

/**
 * Render CSV string.
 *
 * @param array<string, mixed> $payload Export payload.
 * @return string
 */
function ppm_export_csv( array $payload ) {
	$csv = ppm_csv_line(
		array( 'group_key', 'url', 'path', 'object_type', 'hits', 'worst_ms', 'avg_ms', 'db_ms', 'db_queries', 'http_ms', 'memory_peak_kb', 'last_seen', 'top_hint', 'top_component' )
	);

	foreach ( $payload['rows'] as $row ) {
		$csv .= ppm_csv_line(
			array(
				$row['group_key'] ?? '',
				$row['url'] ?? '',
				$row['path'] ?? '',
				$row['object_type'] ?? '',
				$row['hits'] ?? 0,
				$row['worst_ms'] ?? 0,
				$row['avg_ms'] ?? 0,
				$row['db_ms'] ?? 0,
				$row['db_queries'] ?? 0,
				$row['http_ms'] ?? 0,
				$row['memory_peak_kb'] ?? 0,
				$row['last_seen'] ?? '',
				$row['top_hint'] ?? '',
				$row['top_component'] ?? '',
			)
		);
	}

	return $csv;
}

/**
 * Self-contained HTML report.
 *
 * @param array<string, mixed> $payload Export payload.
 * @return string
 */
function ppm_export_html( array $payload ) {
	$summary = $payload['summary'];
	$filters = $payload['filters'];
	$title   = sprintf( '%s — performance report', (string) $payload['site_name'] );

	ob_start();
	?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $title ); ?></title>
<style>
body{font:14px/1.45 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;margin:24px;color:#1d2327;background:#f6f7f7}
h1{font-size:22px;margin:0 0 8px}
.meta,.cards{color:#50575e;margin-bottom:16px}
.cards{display:flex;flex-wrap:wrap;gap:10px}
.card{background:#fff;border:1px solid #dcdcde;border-radius:4px;padding:10px 12px;min-width:120px}
.card strong{display:block;font-size:18px;color:#1d2327}
table{width:100%;border-collapse:collapse;background:#fff}
th,td{border:1px solid #dcdcde;padding:8px 10px;text-align:left;vertical-align:top}
th{background:#f0f0f1;font-size:12px}
.hint{color:#646970;font-size:12px;word-break:break-word}
.bad{color:#b32d2e;font-weight:600}
</style>
</head>
<body>
<h1><?php echo esc_html( $title ); ?></h1>
<p class="meta">
	<?php echo esc_html( (string) $payload['site'] ); ?> ·
	<?php echo esc_html( (string) $payload['generated_at'] ); ?> ·
	window <?php echo (int) $filters['hours']; ?>h ·
	audience <?php echo esc_html( $filters['audience'] !== '' ? (string) $filters['audience'] : 'all' ); ?> ·
	context <?php echo esc_html( $filters['context'] !== '' ? (string) $filters['context'] : 'all' ); ?>
</p>
<div class="cards">
	<div class="card"><span>Records</span><strong><?php echo (int) $summary['records']; ?></strong></div>
	<div class="card"><span>URLs</span><strong><?php echo (int) $summary['urls']; ?></strong></div>
	<div class="card"><span>Worst</span><strong><?php echo (int) $summary['worst_ms']; ?> ms</strong></div>
	<div class="card"><span>p95</span><strong><?php echo (int) $summary['p95_ms']; ?> ms</strong></div>
	<div class="card"><span>Average</span><strong><?php echo (int) $summary['avg_ms']; ?> ms</strong></div>
</div>
<table>
	<thead>
		<tr>
			<th>Page</th>
			<th>Worst</th>
			<th>Avg</th>
			<th>Hits</th>
			<th>DB</th>
			<th>HTTP</th>
			<th>Likely cause</th>
		</tr>
	</thead>
	<tbody>
	<?php foreach ( $payload['rows'] as $row ) : ?>
		<tr>
			<td>
				<div><?php echo esc_html( (string) ( $row['url'] ?? '' ) ); ?></div>
				<?php if ( ! empty( $row['object_type'] ) ) : ?>
					<div class="hint"><?php echo esc_html( (string) $row['object_type'] ); ?></div>
				<?php endif; ?>
			</td>
			<td class="<?php echo (int) $row['worst_ms'] >= 3000 ? 'bad' : ''; ?>"><?php echo (int) $row['worst_ms']; ?> ms</td>
			<td><?php echo (int) $row['avg_ms']; ?> ms</td>
			<td><?php echo (int) $row['hits']; ?></td>
			<td><?php echo (int) $row['db_ms']; ?> ms / <?php echo (int) $row['db_queries']; ?></td>
			<td><?php echo ! empty( $row['http_ms'] ) ? (int) $row['http_ms'] . ' ms' : '—'; ?></td>
			<td class="hint"><?php echo esc_html( (string) ( $row['top_hint'] ?? '—' ) ); ?></td>
		</tr>
	<?php endforeach; ?>
	<?php if ( empty( $payload['rows'] ) ) : ?>
		<tr><td colspan="7">No slow requests in this window.</td></tr>
	<?php endif; ?>
	</tbody>
</table>
</body>
</html>
	<?php
	$html = ob_get_clean();

	return is_string( $html ) ? $html : '';
}
