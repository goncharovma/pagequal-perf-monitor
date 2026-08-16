<?php
/**
 * Maps files and call stacks to a responsible component (plugin, theme, core).
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Known code roots, longest path first so nested roots win.
 *
 * @return array<int, array{path: string, type: string}>
 */
function ppm_code_roots() {
	static $roots = null;

	if ( null !== $roots ) {
		return $roots;
	}

	$roots = array();

	if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
		$roots[] = array(
			'path' => ppm_normalize_path( WPMU_PLUGIN_DIR ),
			'type' => 'mu-plugin',
		);
	}
	if ( defined( 'WP_PLUGIN_DIR' ) ) {
		$roots[] = array(
			'path' => ppm_normalize_path( WP_PLUGIN_DIR ),
			'type' => 'plugin',
		);
	}
	if ( function_exists( 'get_theme_root' ) ) {
		$roots[] = array(
			'path' => ppm_normalize_path( get_theme_root() ),
			'type' => 'theme',
		);
	}
	if ( defined( 'WP_CONTENT_DIR' ) ) {
		$roots[] = array(
			'path' => ppm_normalize_path( WP_CONTENT_DIR ),
			'type' => 'content',
		);
	}
	$roots[] = array(
		'path' => ppm_normalize_path( ABSPATH . 'wp-includes' ),
		'type' => 'core',
	);
	$roots[] = array(
		'path' => ppm_normalize_path( ABSPATH . 'wp-admin' ),
		'type' => 'core',
	);

	usort(
		$roots,
		static function ( $a, $b ) {
			return strlen( $b['path'] ) <=> strlen( $a['path'] );
		}
	);

	return $roots;
}

/**
 * Slash-normalized path without a trailing slash.
 *
 * @param string $path Filesystem path.
 * @return string
 */
function ppm_normalize_path( $path ) {
	$path = str_replace( '\\', '/', (string) $path );
	$path = preg_replace( '#/+#', '/', $path );

	return rtrim( (string) $path, '/' );
}

/**
 * Resolve a file to its owning component.
 *
 * @param string $file Absolute file path.
 * @return array{type: string, name: string, rel: string}
 */
function ppm_component_for_file( $file ) {
	$file = ppm_normalize_path( $file );
	if ( '' === $file ) {
		return array(
			'type' => 'unknown',
			'name' => 'unknown',
			'rel'  => '',
		);
	}

	foreach ( ppm_code_roots() as $root ) {
		if ( '' === $root['path'] || 0 !== strpos( $file, $root['path'] . '/' ) ) {
			continue;
		}

		$rel  = substr( $file, strlen( $root['path'] ) + 1 );
		$name = $root['type'];

		if ( in_array( $root['type'], array( 'plugin', 'mu-plugin', 'theme', 'content' ), true ) ) {
			$parts = explode( '/', $rel );
			$name  = count( $parts ) > 1 ? $parts[0] : $root['type'];
		}

		return array(
			'type' => $root['type'],
			'name' => $name,
			'rel'  => $rel,
		);
	}

	$abs = ppm_normalize_path( ABSPATH );
	if ( '' !== $abs && 0 === strpos( $file, $abs . '/' ) ) {
		return array(
			'type' => 'core',
			'name' => 'core',
			'rel'  => substr( $file, strlen( $abs ) + 1 ),
		);
	}

	return array(
		'type' => 'unknown',
		'name' => 'unknown',
		'rel'  => basename( $file ),
	);
}

/**
 * Files whose frames carry no attribution value: the hook dispatcher and wpdb
 * itself always sit between our callback and the code that issued the call.
 *
 * Matched by full path, because plugins are free to ship their own plugin.php.
 *
 * @return array<int, string>
 */
function ppm_ignored_frame_files() {
	static $files = null;

	if ( null !== $files ) {
		return $files;
	}

	$inc   = ppm_normalize_path( ABSPATH . WPINC );
	$files = array(
		$inc . '/plugin.php',
		$inc . '/class-wp-hook.php',
		$inc . '/class-wpdb.php',
		$inc . '/wp-db.php',
		$inc . '/http.php',
		$inc . '/class-wp-http.php',
	);

	return $files;
}

/**
 * Compact call stack: component, file, line and function per frame.
 *
 * Frames belonging to this plugin, to wpdb and to the hook dispatcher are dropped
 * so the first frame points at the code that actually issued the call.
 *
 * @param int $depth Maximum raw backtrace depth to inspect.
 * @param int $keep  Maximum frames to return.
 * @return array<int, array{component: string, type: string, file: string, line: int, function: string}>
 */
function ppm_backtrace_frames( $depth = 24, $keep = 8 ) {
	$raw    = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, max( 5, (int) $depth ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
	$self   = ppm_normalize_path( PPM_DIR );
	$frames = array();

	foreach ( $raw as $frame ) {
		$file = isset( $frame['file'] ) ? ppm_normalize_path( $frame['file'] ) : '';
		if ( '' === $file ) {
			continue;
		}
		if ( '' !== $self && 0 === strpos( $file, $self . '/' ) ) {
			continue;
		}

		if ( in_array( $file, ppm_ignored_frame_files(), true ) ) {
			continue;
		}

		$component = ppm_component_for_file( $file );
		$function  = isset( $frame['function'] ) ? (string) $frame['function'] : '';
		if ( ! empty( $frame['class'] ) ) {
			$function = $frame['class'] . ( isset( $frame['type'] ) ? $frame['type'] : '::' ) . $function;
		}

		$frames[] = array(
			'component' => $component['name'],
			'type'      => $component['type'],
			'file'      => $component['rel'],
			'line'      => isset( $frame['line'] ) ? (int) $frame['line'] : 0,
			'function'  => $function,
		);

		if ( count( $frames ) >= max( 1, (int) $keep ) ) {
			break;
		}
	}

	return $frames;
}

/**
 * Pick the frame most likely to be the culprit: first non-core frame, else first frame.
 *
 * @param array<int, array<string, mixed>> $frames Frames from ppm_backtrace_frames().
 * @return array<string, mixed>|null
 */
function ppm_primary_frame( array $frames ) {
	foreach ( $frames as $frame ) {
		$type = isset( $frame['type'] ) ? (string) $frame['type'] : '';
		if ( ! in_array( $type, array( 'core', 'unknown' ), true ) ) {
			return $frame;
		}
	}

	return isset( $frames[0] ) ? $frames[0] : null;
}

/**
 * Human readable "component: file:line (function)" label for a frame.
 *
 * @param array<string, mixed>|null $frame Frame data.
 * @return string
 */
function ppm_frame_label( $frame ) {
	if ( ! is_array( $frame ) || empty( $frame['file'] ) ) {
		return '';
	}

	$label = (string) $frame['file'];
	if ( ! empty( $frame['line'] ) ) {
		$label .= ':' . (int) $frame['line'];
	}
	if ( ! empty( $frame['function'] ) ) {
		$label .= ' (' . $frame['function'] . ')';
	}

	return $label;
}

/**
 * Guess the component behind a hook callback name registered as a string.
 *
 * @param string $hook Hook name.
 * @return string
 */
function ppm_hook_component_hint( $hook ) {
	global $wp_filter;

	if ( ! isset( $wp_filter[ $hook ] ) || ! ( $wp_filter[ $hook ] instanceof WP_Hook ) ) {
		return '';
	}

	$counts = array();
	foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$file = ppm_callback_file( isset( $callback['function'] ) ? $callback['function'] : null );
			if ( '' === $file ) {
				continue;
			}
			$component = ppm_component_for_file( $file );
			$key       = $component['name'];
			$counts[ $key ] = isset( $counts[ $key ] ) ? $counts[ $key ] + 1 : 1;
		}
	}

	if ( empty( $counts ) ) {
		return '';
	}

	arsort( $counts );
	$names = array_slice( array_keys( $counts ), 0, 3 );

	return implode( ', ', $names );
}

/**
 * Resolve the file that defines a callback.
 *
 * @param mixed $callback Callable in any WP-supported shape.
 * @return string
 */
function ppm_callback_file( $callback ) {
	try {
		if ( is_string( $callback ) && function_exists( $callback ) ) {
			$ref = new ReflectionFunction( $callback );
		} elseif ( $callback instanceof Closure ) {
			$ref = new ReflectionFunction( $callback );
		} elseif ( is_array( $callback ) && count( $callback ) === 2 ) {
			$ref = new ReflectionMethod( $callback[0], (string) $callback[1] );
		} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
			$ref = new ReflectionMethod( $callback, '__invoke' );
		} else {
			return '';
		}
	} catch ( Throwable $e ) {
		return '';
	}

	$file = $ref->getFileName();

	return is_string( $file ) ? $file : '';
}

/**
 * This plugin's component keys — measurement overhead, not a site culprit.
 *
 * @return array<int, string>
 */
function ppm_self_component_keys() {
	$slug = dirname( plugin_basename( PPM_PLUGIN_FILE ) );

	return array( $slug, 'plugin:' . $slug );
}

/**
 * Stable storage/display key: plugin:slug, theme:slug, http, sql, core, unexplained.
 *
 * @param string $type Root type from ppm_component_for_file().
 * @param string $name Folder name or special bucket.
 * @return string
 */
function ppm_component_key( $type, $name ) {
	$name = trim( (string) $name );
	$type = (string) $type;

	if ( '' === $name ) {
		return 'unexplained';
	}

	$lower = strtolower( $name );
	if ( in_array( $lower, array( 'http', 'sql', 'core', 'unknown', 'unexplained', 'php' ), true ) ) {
		if ( 'php' === $lower || 'unknown' === $lower ) {
			return 'unexplained';
		}

		return $lower;
	}

	if ( false !== strpos( $name, ':' ) ) {
		return $name;
	}

	if ( in_array( $type, array( 'plugin', 'mu-plugin', 'theme' ), true ) ) {
		return $type . ':' . $name;
	}

	if ( 'content' === $type ) {
		return 'content:' . $name;
	}

	if ( 'core' === $type ) {
		return 'core';
	}

	return ppm_guess_component_key( $name );
}

/**
 * Prefix a bare slug using plugin/theme directories on disk.
 *
 * @param string $name Component name or already-prefixed key.
 * @return string
 */
function ppm_guess_component_key( $name ) {
	static $cache = array();

	$name = trim( (string) $name );
	if ( '' === $name ) {
		return 'unexplained';
	}
	if ( isset( $cache[ $name ] ) ) {
		return $cache[ $name ];
	}

	$lower = strtolower( $name );
	if ( in_array( $lower, array( 'http', 'sql', 'core', 'unexplained' ), true ) ) {
		$cache[ $name ] = $lower;
		return $lower;
	}
	if ( in_array( $lower, array( 'php', 'unknown' ), true ) ) {
		$cache[ $name ] = 'unexplained';
		return 'unexplained';
	}
	if ( false !== strpos( $name, ':' ) ) {
		$cache[ $name ] = $name;
		return $name;
	}

	$key = $name;
	if ( defined( 'WP_PLUGIN_DIR' ) && is_dir( WP_PLUGIN_DIR . '/' . $name ) ) {
		$key = 'plugin:' . $name;
	} elseif ( defined( 'WPMU_PLUGIN_DIR' ) && ( is_dir( WPMU_PLUGIN_DIR . '/' . $name ) || is_file( WPMU_PLUGIN_DIR . '/' . $name ) || is_file( WPMU_PLUGIN_DIR . '/' . $name . '.php' ) ) ) {
		$key = 'mu-plugin:' . $name;
	} elseif ( function_exists( 'get_theme_root' ) && is_dir( get_theme_root() . '/' . $name ) ) {
		$key = 'theme:' . $name;
	}

	$cache[ $name ] = $key;

	return $key;
}

/**
 * Keys that should match a UI filter (prefixed + bare + legacy aliases).
 *
 * @param string $component Filter value.
 * @return array<int, string>
 */
function ppm_component_match_keys( $component ) {
	$component = (string) $component;
	$keys      = array( $component );

	if ( false !== strpos( $component, ':' ) ) {
		$keys[] = substr( $component, strpos( $component, ':' ) + 1 );
	} else {
		foreach ( array( 'plugin', 'theme', 'mu-plugin', 'content' ) as $prefix ) {
			$keys[] = $prefix . ':' . $component;
		}
	}

	if ( in_array( $component, array( 'unexplained', 'php', 'unknown', '' ), true ) ) {
		$keys = array_merge( $keys, array( 'unexplained', 'php', 'unknown', '' ) );
	}

	return array_values( array_unique( $keys ) );
}

/**
 * Classify a stored component key for UI badges.
 *
 * @param string $component Component key.
 * @return string
 */
function ppm_component_kind( $component ) {
	$component = trim( (string) $component );
	if ( '' === $component || 'unknown' === $component || 'unexplained' === $component || 'php' === $component ) {
		return 'unexplained';
	}

	$lower = strtolower( $component );
	if ( in_array( $lower, array( 'http', 'sql', 'core' ), true ) ) {
		return $lower;
	}
	if ( 'other' === $lower ) {
		return 'other';
	}
	if ( 0 === strpos( $lower, 'plugin:' ) ) {
		return 'plugin';
	}
	if ( 0 === strpos( $lower, 'theme:' ) ) {
		return 'theme';
	}
	if ( 0 === strpos( $lower, 'mu-plugin:' ) || 0 === strpos( $lower, 'mu-plugin' ) ) {
		return 'mu-plugin';
	}
	if ( 0 === strpos( $lower, 'content:' ) ) {
		return 'code';
	}
	if ( false !== strpos( $component, ', ' ) ) {
		return 'mixed';
	}

	return 'code';
}

/**
 * Key from a backtrace frame.
 *
 * @param array<string, mixed>|null $frame Frame.
 * @param string                    $fallback http|sql|unexplained.
 * @return string
 */
function ppm_component_key_from_frame( $frame, $fallback = 'unexplained' ) {
	if ( ! is_array( $frame ) || empty( $frame['component'] ) ) {
		return $fallback;
	}

	$key = ppm_component_key(
		isset( $frame['type'] ) ? (string) $frame['type'] : '',
		(string) $frame['component']
	);

	if ( in_array( $key, ppm_self_component_keys(), true ) ) {
		return $fallback;
	}

	return $key;
}

/**
 * Add milliseconds into an attribution bucket.
 *
 * @param array<string, array{http:int,sql:int,hooks:int}> $buckets Buckets by key.
 * @param string                                           $key     Component key.
 * @param string                                           $field   http|sql|hooks|php.
 * @param float                                            $ms      Duration.
 */
function ppm_attr_add( array &$buckets, $key, $field, $ms ) {
	$ms = (int) round( (float) $ms );
	if ( $ms <= 0 ) {
		return;
	}

	$key = (string) $key;
	if ( '' === $key || in_array( $key, ppm_self_component_keys(), true ) ) {
		$key = 'unexplained';
	}
	if ( ! isset( $buckets[ $key ] ) ) {
		$buckets[ $key ] = array(
			'http'  => 0,
			'sql'   => 0,
			'hooks' => 0,
			'php'   => 0,
		);
	}
	if ( ! isset( $buckets[ $key ][ $field ] ) ) {
		$buckets[ $key ][ $field ] = 0;
	}

	$buckets[ $key ][ $field ] += $ms;
}

/**
 * Split request wall time into non-overlapping component buckets.
 *
 * HTTP + SQL are attributed from stacks. Hook exclusive time may only fill the
 * leftover PHP remainder (scaled down so it cannot double-count SQL/HTTP).
 *
 * @param array<string, mixed> $state    Collector state.
 * @param int                  $total_ms Total wall time.
 * @return array{known_ms:int,unexplained_ms:int,http_ms:int,sql_ms:int,php_ms:int,hooks_ms:int,rows:array<int,array<string,mixed>>}
 */
function ppm_compute_attribution( array $state, $total_ms ) {
	$total_ms = max( 0, (int) $total_ms );
	$sql_ms   = (int) round( (float) ( $state['sql_ms'] ?? 0 ) );
	$http_ms  = (int) round( (float) ( $state['http_ms'] ?? 0 ) );
	$sql_ms   = min( $sql_ms, $total_ms );
	$http_ms  = min( $http_ms, max( 0, $total_ms - $sql_ms ) );
	$php_ms   = max( 0, $total_ms - $sql_ms - $http_ms );

	$buckets = array();

	$http_sum = 0.0;
	foreach ( (array) ( $state['http'] ?? array() ) as $call ) {
		$ms        = (float) ( $call['ms'] ?? 0 );
		$http_sum += $ms;
		$frame     = ppm_primary_frame( isset( $call['frames'] ) && is_array( $call['frames'] ) ? $call['frames'] : array() );
		ppm_attr_add( $buckets, ppm_component_key_from_frame( $frame, 'http' ), 'http', $ms );
	}
	$http_gap = max( 0, $http_ms - (int) round( $http_sum ) );
	ppm_attr_add( $buckets, 'http', 'http', $http_gap );

	$sql_sum = 0.0;
	foreach ( (array) ( $state['sql_groups'] ?? array() ) as $group ) {
		$ms       = (float) ( $group['ms'] ?? 0 );
		$sql_sum += $ms;
		$frame    = ppm_primary_frame( isset( $group['frames'] ) && is_array( $group['frames'] ) ? $group['frames'] : array() );
		ppm_attr_add( $buckets, ppm_component_key_from_frame( $frame, 'sql' ), 'sql', $ms );
	}
	$sql_gap = max( 0, $sql_ms - (int) round( $sql_sum ) );
	ppm_attr_add( $buckets, 'sql', 'sql', $sql_gap );

	$hooks_applied = 0;
	if ( ! empty( $state['hooks_on'] ) && ! empty( $state['hooks'] ) && is_array( $state['hooks'] ) ) {
		$hook_shares = array();
		$hooks_raw   = 0.0;
		foreach ( $state['hooks'] as $hook ) {
			$ms         = (float) ( $hook['ms'] ?? 0 );
			$hooks_raw += $ms;
			$names      = array_filter( array_map( 'trim', explode( ',', (string) ( $hook['components'] ?? '' ) ) ) );
			if ( empty( $names ) ) {
				$hook_shares['unexplained'] = ( $hook_shares['unexplained'] ?? 0 ) + $ms;
				continue;
			}
			$each = $ms / count( $names );
			foreach ( $names as $name ) {
				$key                    = ppm_guess_component_key( $name );
				$hook_shares[ $key ]    = ( $hook_shares[ $key ] ?? 0 ) + $each;
			}
		}

		$scale = ( $hooks_raw > $php_ms && $hooks_raw > 0 ) ? ( $php_ms / $hooks_raw ) : 1.0;
		foreach ( $hook_shares as $key => $ms ) {
			$part = (int) round( $ms * $scale );
			ppm_attr_add( $buckets, $key, 'hooks', $part );
			$hooks_applied += $part;
		}
		if ( $hooks_applied > $php_ms ) {
			$hooks_applied = $php_ms;
		}
	}

	$fields = array( 'http', 'sql', 'hooks', 'php' );
	$known  = 0;
	foreach ( $buckets as $parts ) {
		foreach ( $fields as $field ) {
			$known += (int) ( $parts[ $field ] ?? 0 );
		}
	}

	if ( $known > $total_ms && $known > 0 ) {
		$scale = $total_ms / $known;
		$known = 0;
		foreach ( $buckets as $key => $parts ) {
			foreach ( $fields as $field ) {
				$buckets[ $key ][ $field ] = (int) round( ( $parts[ $field ] ?? 0 ) * $scale );
				$known                    += $buckets[ $key ][ $field ];
			}
		}
	}

	$remainder = max( 0, $total_ms - $known );
	if ( $remainder > 0 ) {
		ppm_attr_add( $buckets, 'unexplained', 'php', $remainder );
	}

	$rows = array();
	foreach ( $buckets as $key => $parts ) {
		$ms = (int) ( $parts['http'] ?? 0 ) + (int) ( $parts['sql'] ?? 0 ) + (int) ( $parts['hooks'] ?? 0 ) + (int) ( $parts['php'] ?? 0 );
		if ( $ms <= 0 ) {
			continue;
		}
		$rows[] = array(
			'component' => (string) $key,
			'kind'      => ppm_component_kind( (string) $key ),
			'http_ms'   => (int) ( $parts['http'] ?? 0 ),
			'sql_ms'    => (int) ( $parts['sql'] ?? 0 ),
			'hooks_ms'  => (int) ( $parts['hooks'] ?? 0 ),
			'php_ms'    => (int) ( $parts['php'] ?? 0 ),
			'ms'        => $ms,
		);
	}

	usort(
		$rows,
		static function ( $a, $b ) {
			return $b['ms'] <=> $a['ms'];
		}
	);

	$keep            = 20;
	$unexplained_row = null;
	$trimmed         = array();
	$other           = array(
		'component' => 'other',
		'kind'      => 'other',
		'http_ms'   => 0,
		'sql_ms'    => 0,
		'hooks_ms'  => 0,
		'php_ms'    => 0,
		'ms'        => 0,
	);
	foreach ( $rows as $row ) {
		if ( 'unexplained' === $row['component'] ) {
			$unexplained_row = $row;
			continue;
		}
		if ( count( $trimmed ) < $keep ) {
			$trimmed[] = $row;
			continue;
		}
		foreach ( array( 'http_ms', 'sql_ms', 'hooks_ms', 'php_ms', 'ms' ) as $field ) {
			$other[ $field ] += (int) $row[ $field ];
		}
	}
	if ( $other['ms'] > 0 ) {
		$trimmed[] = $other;
	}
	if ( null !== $unexplained_row ) {
		$trimmed[] = $unexplained_row;
	}

	$unexplained_ms = 0;
	$known_ms       = 0;
	foreach ( $trimmed as $row ) {
		if ( 'unexplained' === $row['component'] ) {
			$unexplained_ms += (int) $row['ms'];
		} else {
			$known_ms += (int) $row['ms'];
		}
	}

	return array(
		'known_ms'        => $known_ms,
		'unexplained_ms'  => $unexplained_ms,
		'http_ms'         => $http_ms,
		'sql_ms'          => $sql_ms,
		'php_ms'          => $php_ms,
		'hooks_ms'        => $hooks_applied,
		'rows'            => $trimmed,
	);
}
