<?php
/**
 * Internationalization: textdomain, PHP string map, JS string bag.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'PPM_TEXT_DOMAIN' ) ) {
	define( 'PPM_TEXT_DOMAIN', 'pagequal-perf-monitor' );
}

/**
 * Register JSON catalog filters. WordPress.org loads .mo files automatically.
 */
function ppm_boot_translations() {
	ppm_register_php_translations();
}
add_action( 'init', 'ppm_boot_translations', 1 );

/**
 * Hook gettext filters for the plugin domain.
 */
function ppm_register_php_translations() {
	add_filter( 'gettext', 'ppm_filter_gettext', 10, 3 );
	add_filter( 'ngettext', 'ppm_filter_ngettext', 10, 5 );
}

/**
 * Active UI locale (user preference, then site).
 *
 * @return string
 */
function ppm_resolve_locale() {
	if ( function_exists( 'get_user_locale' ) ) {
		$locale = get_user_locale();
		if ( is_string( $locale ) && '' !== $locale ) {
			return $locale;
		}
	}

	if ( function_exists( 'determine_locale' ) ) {
		return determine_locale();
	}

	return get_locale();
}

/**
 * Locales that have a JSON catalog under languages/.
 *
 * @return array<int, string>
 */
function ppm_available_translation_locales() {
	static $locales = null;

	if ( null !== $locales ) {
		return $locales;
	}

	$locales = array();
	$dir     = PPM_DIR . 'languages';
	if ( ! is_dir( $dir ) ) {
		return $locales;
	}

	foreach ( glob( $dir . '/*.json' ) as $file ) {
		$base = basename( (string) $file, '.json' );
		if ( '' !== $base && 0 !== strpos( $base, '_' ) ) {
			$locales[] = $base;
		}
	}

	return $locales;
}

/**
 * Load msgid => msgstr map for one locale (cached).
 *
 * @param string $locale Locale code, e.g. ru_RU.
 * @return array<string, string>
 */
function ppm_load_locale_strings( $locale ) {
	static $cache = array();

	$locale = (string) $locale;
	if ( isset( $cache[ $locale ] ) ) {
		return $cache[ $locale ];
	}

	$cache[ $locale ] = array();
	$file             = PPM_DIR . 'languages/' . $locale . '.json';
	if ( ! is_readable( $file ) ) {
		return $cache[ $locale ];
	}

	$raw = file_get_contents( $file );
	if ( false === $raw || '' === $raw ) {
		return $cache[ $locale ];
	}

	$data = json_decode( $raw, true );
	if ( is_array( $data ) ) {
		$cache[ $locale ] = $data;
	}

	return $cache[ $locale ];
}

/**
 * Candidate catalog locales for the active admin/user locale.
 *
 * @param string $locale User locale.
 * @return array<int, string>
 */
function ppm_translation_locale_candidates( $locale ) {
	$locale = str_replace( '-', '_', (string) $locale );
	$out    = array();

	if ( '' !== $locale ) {
		$out[] = $locale;
	}

	$lang = strtolower( $locale );
	if ( false !== strpos( $lang, '_' ) ) {
		$lang = strtok( $lang, '_' );
	}

	if ( '' !== $lang ) {
		foreach ( ppm_available_translation_locales() as $key ) {
			$key_lang = strtolower( (string) $key );
			if ( false !== strpos( $key_lang, '_' ) ) {
				$key_lang = strtok( $key_lang, '_' );
			}
			if ( $key_lang === $lang && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
		}
	}

	return $out;
}

/**
 * Look up a msgid in the JSON catalog for the current locale.
 *
 * @param string $msgid English source string.
 * @return string|null
 */
function ppm_lookup_translation( $msgid ) {
	foreach ( ppm_translation_locale_candidates( ppm_resolve_locale() ) as $candidate ) {
		$map = ppm_load_locale_strings( $candidate );
		if ( isset( $map[ $msgid ] ) ) {
			return $map[ $msgid ];
		}
	}

	return null;
}

/**
 * @param string $translation Translated text.
 * @param string $text        Original text.
 * @param string $domain      Text domain.
 * @return string
 */
function ppm_filter_gettext( $translation, $text, $domain ) {
	if ( PPM_TEXT_DOMAIN !== $domain ) {
		return $translation;
	}

	$found = ppm_lookup_translation( $text );

	return null !== $found ? $found : $translation;
}

/**
 * @param string $translation Translated text.
 * @param string $single      Singular form.
 * @param string $plural      Plural form.
 * @param int    $number      Number.
 * @param string $domain      Text domain.
 * @return string
 */
function ppm_filter_ngettext( $translation, $single, $plural, $number, $domain ) {
	if ( PPM_TEXT_DOMAIN !== $domain ) {
		return $translation;
	}

	$text  = ( 1 === (int) $number ) ? $single : $plural;
	$found = ppm_lookup_translation( $text );

	return null !== $found ? $found : $translation;
}

/**
 * Active locale string map (first matching catalog).
 *
 * @return array<string, string>
 */
function ppm_php_translations_map() {
	$candidates = ppm_translation_locale_candidates( ppm_resolve_locale() );
	if ( empty( $candidates ) ) {
		return array();
	}

	return ppm_load_locale_strings( $candidates[0] );
}

/**
 * Translate a string with the plugin domain.
 *
 * @param string $text English msgid.
 * @return string
 */
function ppm__( $text ) {
	// Msgids are English literals at call sites (and in languages/*.pot). This wrapper exists so admin.js and PHP share one lookup.
	return __( $text, 'pagequal-perf-monitor' ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
}

/**
 * Stable key => translated string bag for admin.js.
 *
 * @return array<string, string>
 */
function ppm_js_i18n() {
	return array(
		'unitS'              => ppm__( 's' ),
		'unitMs'             => ppm__( 'ms' ),
		'unitMB'             => ppm__( 'MB' ),
		'unitKB'             => ppm__( 'KB' ),
		'emDash'             => ppm__( '—' ),

		'requestError'       => ppm__( 'Request error' ),
		'deepEnabled'        => ppm__( 'Deep profile enabled for one hour in this browser (cookie). Open the slow URL yourself in a new tab on the same site — older records and bot hits will not get a stack. Then refresh the table and look for a record tagged “deep”.' ),
		'deepDisabled'       => ppm__( 'Deep profile disabled.' ),
		'loaderInstalled'    => ppm__( 'Loader installed.' ),
		'loaderRemoved'      => ppm__( 'Loader removed.' ),
		'purgeAllConfirm'    => ppm__( 'Delete all collected records?' ),
		'purgeOldConfirm'    => ppm__( 'Delete records older than the retention period?' ),
		'purgedRecords'      => ppm__( 'Deleted records: %d' ),
		'settingsSaved'      => ppm__( 'Settings saved.' ),

		'window'             => ppm__( 'Window' ),
		'audience'           => ppm__( 'Audience' ),
		'objectType'         => ppm__( 'Object type' ),
		'category'           => ppm__( 'Category' ),
		'grouping'           => ppm__( 'Grouping' ),
		'requestType'        => ppm__( 'Request type' ),
		'sorting'            => ppm__( 'Sorting' ),

		'hour1'              => ppm__( '1 hour' ),
		'hours6'             => ppm__( '6 hours' ),
		'hours24'            => ppm__( '24 hours' ),
		'days3'              => ppm__( '3 days' ),
		'days7'              => ppm__( '7 days' ),

		'humans'             => ppm__( 'Humans' ),
		'bots'               => ppm__( 'Bots' ),
		'all'                => ppm__( 'All' ),
		'allTypes'           => ppm__( 'All types' ),
		'allCategories'      => ppm__( 'All categories' ),

		'groupByUrl'         => ppm__( 'by URL with parameters' ),
		'groupByPath'        => ppm__( 'by path without parameters' ),

		'frontend'           => ppm__( 'Frontend' ),
		'admin'              => ppm__( 'Admin' ),
		'ajax'               => ppm__( 'AJAX' ),
		'rest'               => ppm__( 'REST' ),
		'cron'               => ppm__( 'Cron' ),

		'sortWorst'          => ppm__( 'slowest first' ),
		'sortAvg'            => ppm__( 'by average time' ),
		'sortHits'           => ppm__( 'by hit count' ),
		'sortFresh'          => ppm__( 'by recency' ),

		'refresh'            => ppm__( 'Refresh' ),
		'refreshing'         => ppm__( 'Refreshing…' ),
		'enableDeep'         => ppm__( 'Enable deep profile' ),
		'disableDeep'        => ppm__( 'Disable deep profile' ),
		'settings'           => ppm__( 'Settings' ),
		'hideSettings'       => ppm__( 'Hide settings' ),

		'tabMonitor'         => ppm__( 'Main' ),
		'tabCompare'         => ppm__( 'Period comparison' ),
		'tabSettings'        => ppm__( 'Settings' ),

		'recordsWindow'      => ppm__( 'Records in window' ),
		'uniqueUrls'         => ppm__( 'Unique URLs' ),
		'worstTime'          => ppm__( 'Worst time' ),
		'p95'                => ppm__( '95th percentile' ),
		'avgTime'            => ppm__( 'Average time' ),
		'avgDbQueries'       => ppm__( 'Avg DB queries' ),
		'avgDbTime'          => ppm__( 'Avg DB time' ),

		'thresholdLabel'     => ppm__( 'Record threshold:' ),
		'retentionLabel'     => ppm__( 'Retention:' ),
		'retentionDays'      => ppm__( '%s days' ),
		'sqlProfile'         => ppm__( 'SQL profile:' ),
		'hooksProfile'       => ppm__( 'Hooks profile:' ),
		'sampling'           => ppm__( 'Sampling:' ),

		'loaderMissing'      => ppm__( 'mu-plugin loader not installed' ),
		'installLoader'      => ppm__( 'Install loader' ),
		'loaderActive'       => ppm__( 'mu-plugin loader active' ),
		'loaderStale'        => ppm__( 'Loader outdated' ),
		'updateLoader'       => ppm__( 'Update loader' ),
		'removeLoader'       => ppm__( 'Remove loader' ),

		'settingsTitle'      => ppm__( 'Collection settings' ),
		'collectEnabled'     => ppm__( 'Collection enabled' ),
		'thresholdMs'        => ppm__( 'Record threshold, ms' ),
		'thresholdHint'      => ppm__( 'requests slower than this are always saved' ),
		'sampleRate'         => ppm__( 'Sampling, %' ),
		'sampleHint'         => ppm__( 'share of fast requests for baseline' ),
		'retainDays'         => ppm__( 'Keep for, days' ),
		'maxPerMin'          => ppm__( 'Records per minute limit' ),
		'maxPerMinHint'      => ppm__( '0 — no limit' ),

		'sqlProfiling'       => ppm__( 'SQL profiling' ),
		'sqlOff'             => ppm__( 'off' ),
		'sqlTiming'          => ppm__( 'timings (cheap)' ),
		'sqlTrace'           => ppm__( 'timings + stack always (expensive)' ),
		'sqlProfilingHint'   => ppm__( 'in timing mode, stack is captured for repeats of already noticed slow queries' ),
		'slowQueryFrom'      => ppm__( 'Slow query from, ms' ),
		'sqlMaxRows'         => ppm__( 'How many queries to store' ),
		'stackDepth'         => ppm__( 'Stack depth' ),

		'hooksProfiling'     => ppm__( 'Hooks profiling' ),
		'hooksOff'           => ppm__( 'off' ),
		'hooksDeep'          => ppm__( 'deep profile only' ),
		'hooksAlways'        => ppm__( 'always (noticeable overhead)' ),
		'hooksMaxRows'       => ppm__( 'How many hooks to store' ),
		'hooksStackTop'      => ppm__( 'Stacks for top-N hooks' ),
		'hooksStackTopHint'  => ppm__( '0 — off; capture caller stacks for the N heaviest by exclusive ms' ),
		'hooksStackMinMs'    => ppm__( 'Min hook ms for stack' ),
		'hooksStackMinHint'  => ppm__( 'do not sample until the hook has accumulated this many exclusive ms' ),
		'hooksStackSigs'     => ppm__( 'Stack signatures per hook' ),
		'hooksStackSigsHint' => ppm__( 'how many different caller paths to store (×N)' ),
		'hooksWatch'         => ppm__( 'Always capture stack for hooks' ),
		'hooksWatchHint'     => ppm__( 'optional, comma-separated; usually empty — top-N is chosen automatically' ),

		'httpProfiling'      => ppm__( 'Profile external HTTP requests' ),
		'trackFrontend'      => ppm__( 'Track frontend' ),
		'trackAdmin'         => ppm__( 'Track admin' ),
		'trackAjax'          => ppm__( 'Track AJAX' ),
		'trackRest'          => ppm__( 'Track REST' ),
		'trackCron'          => ppm__( 'Track cron' ),
		'excludePaths'       => ppm__( 'Excluded paths (one per line)' ),

		'save'               => ppm__( 'Save' ),
		'deleteOld'          => ppm__( 'Delete old records' ),
		'deleteAll'          => ppm__( 'Delete all records' ),

		'colPage'            => ppm__( 'Page' ),
		'colWorst'           => ppm__( 'Worst' ),
		'colAvg'             => ppm__( 'Average' ),
		'colHits'            => ppm__( 'Hits' ),
		'colDb'              => ppm__( 'DB' ),
		'colQueries'         => ppm__( 'Queries' ),
		'colHttp'            => ppm__( 'HTTP' ),
		'colMemory'          => ppm__( 'Memory' ),
		'colCulprit'         => ppm__( 'Likely cause' ),
		'colLast'            => ppm__( 'Last seen' ),

		'emptyTitle'         => ppm__( 'No slow requests recorded for the selected window.' ),
		'emptyHint'          => ppm__( 'If the site is still slow: lower the record threshold, enable sampling, or enable deep profile and open the problem page.' ),
		'hasBots'            => ppm__( 'has bots' ),
		'open'               => ppm__( 'open' ),

		'loadingRequests'    => ppm__( 'Loading requests…' ),
		'noRequests'         => ppm__( 'No individual records for this window.' ),
		'dbQueriesLine'      => ppm__( 'DB %1$s / %2$s queries' ),
		'bot'                => ppm__( 'bot' ),
		'human'              => ppm__( 'human' ),
		'loggedIn'           => ppm__( 'logged in' ),
		'loadingDetail'      => ppm__( 'Loading details…' ),
		'pickRequest'        => ppm__( 'Select a request to see the breakdown by phases, SQL, hooks, and external calls.' ),

		'stackEmptyDeep'     => ppm__( 'Stack empty: the request was in deep mode, but no frame was saved for this SQL.' ),
		'stackEmptyNormal'   => ppm__( 'Stack was not captured for this record. Deep profile is a cookie of the current browser: open the URL yourself (not a bot), wait for a new record tagged “deep”, and inspect that one. Older records do not get a stack retroactively.' ),

		'phaseStart'         => ppm__( 'start' ),
		'phaseEnd'           => ppm__( 'end' ),
		'phasePhpStart'      => ppm__( 'PHP start' ),
		'phaseEndRequest'    => ppm__( 'end of request' ),
		'phasesNone'         => ppm__( 'Phases not recorded.' ),

		'total'              => ppm__( 'Total' ),
		'genToShutdown'      => ppm__( 'Generation until shutdown' ),
		'phpNoSqlHttp'       => ppm__( 'PHP without SQL and HTTP' ),
		'sql'                => ppm__( 'SQL' ),
		'externalHttp'       => ppm__( 'External HTTP' ),
		'memory'             => ppm__( 'Memory' ),
		'template'           => ppm__( 'Template' ),
		'object'             => ppm__( 'Object' ),

		'reasonPrefix'       => ppm__( 'record reason:' ),
		'withObjectCache'    => ppm__( 'external object cache' ),
		'noObjectCache'      => ppm__( 'no object cache' ),
		'deepProfile'        => ppm__( 'deep profile' ),
		'normalMode'         => ppm__( 'normal mode' ),
		'sqlExact'           => ppm__( 'exact SQL timings' ),
		'sqlApprox'          => ppm__( 'approximate SQL timings' ),
		'hooksInflated'      => ppm__( 'hooks measured, time inflated' ),

		'sectionPhases'      => ppm__( 'Load phases' ),
		'sectionPhasesSub'   => ppm__( 'The bar shows when the phase ran and how long it took.' ),
		'sectionSlowSql'     => ppm__( 'Slow SQL queries' ),
		'sectionSlowSqlSub'  => ppm__( 'Individual queries above the threshold. Stack reads bottom-up: the first line is the code that issued the query.' ),
		'sectionGroups'      => ppm__( 'Repeated queries' ),
		'sectionGroupsSub'   => ppm__( 'Structurally identical queries that cost the most in total. A high count suggests N+1 and a candidate for caching or one shared query.' ),
		'sectionHttp'        => ppm__( 'External HTTP requests' ),
		'sectionHttpSub'     => ppm__( 'Each call runs synchronously and fully counts toward TTFB. Top candidates to move to AJAX or a background job.' ),
		'sectionHooks'       => ppm__( 'Heavy hooks' ),
		'sectionHooksSub'    => ppm__( 'Exclusive hook time: how long its callbacks took, excluding nested hooks. The “plugins” column shows who is subscribed to this hook.' ),
		'hooksNotMeasured'   => ppm__( 'Hooks were not measured. Enable deep profile, open the URL yourself in this browser, and inspect the new record tagged “deep”.' ),

		'maxMs'              => ppm__( 'max' ),
		'unfinished'         => ppm__( 'unfinished' ),
		'codePrefix'         => ppm__( 'code' ),
		'stackLabel'         => ppm__( 'stack:' ),

		'colHook'            => ppm__( 'Hook' ),
		'colTime'            => ppm__( 'Time' ),
		'colFires'           => ppm__( 'Fires' ),
		'colPlugins'         => ppm__( 'Plugins' ),

		'environment'        => ppm__( 'Environment' ),
		'memoryLimit'        => ppm__( 'memory limit' ),
		'activePlugins'      => ppm__( 'active plugins' ),
		'hookFires'          => ppm__( 'hook fires' ),

		'deepBanner'         => ppm__( 'Deep profile is active in this browser. Open the problem URL yourself (cookie does not go to bots), then look in the table for a record tagged “deep” — older rows will not get a stack.' ),

		'loading'            => ppm__( 'Loading…' ),

		'retainHint'         => ppm__( 'use 14+ days for week-over-week compare' ),
		'compare'            => ppm__( 'Compare periods' ),
		'hideCompare'        => ppm__( 'Hide compare' ),
		'compareTitle'       => ppm__( 'Period comparison' ),
		'comparePeriod'      => ppm__( 'Period length' ),
		'compareWeek'        => ppm__( '7 days vs previous 7' ),
		'compare3days'       => ppm__( '3 days vs previous 3' ),
		'compareDay'         => ppm__( '24 hours vs previous 24' ),
		'compareDimension'   => ppm__( 'Compare by' ),
		'compareWindows'     => ppm__( 'Current: %1$s → %2$s · Previous: %3$s → %4$s' ),
		'compareRetentionWarn' => ppm__( 'Retention is %1$d days; need at least %2$d days of data for a full previous window.' ),
		'compareCurrentP95'  => ppm__( 'Current p95' ),
		'comparePreviousP95' => ppm__( 'Previous p95' ),
		'compareCurrentWorst'=> ppm__( 'Current worst' ),
		'comparePreviousWorst' => ppm__( 'Previous worst' ),
		'compareColCurrentAvg' => ppm__( 'Current avg' ),
		'compareColPreviousAvg' => ppm__( 'Previous avg' ),
		'compareColDelta'    => ppm__( 'Δ avg' ),
		'compareNew'         => ppm__( 'new' ),
		'compareRegression'  => ppm__( 'regression' ),
		'compareEmpty'       => ppm__( 'No overlapping groups to compare in these windows.' ),

		'exportHtml'         => ppm__( 'Export HTML' ),
		'exportCsv'          => ppm__( 'Export CSV' ),
		'exportJson'         => ppm__( 'Export JSON' ),
		'exportReady'        => ppm__( 'Report downloaded.' ),

		'alertsTitle'        => ppm__( 'Alerts' ),
		'alertsHint'         => ppm__( 'Hourly check of the last window. Sends email, Slack and/or Telegram when p95 or the worst URL exceeds the thresholds.' ),
		'alertEnabled'       => ppm__( 'Alerts enabled' ),
		'alertWindowHours'   => ppm__( 'Alert window, hours' ),
		'alertP95Ms'         => ppm__( 'Alert if p95 ≥, ms' ),
		'alertWorstMs'       => ppm__( 'Alert if worst URL ≥, ms' ),
		'alertCooldown'      => ppm__( 'Cooldown between identical alerts, minutes' ),
		'alertAudience'      => ppm__( 'Alert audience' ),
		'alertEmail'         => ppm__( 'Alert email(s)' ),
		'alertEmailHint'     => ppm__( 'comma-separated; empty = WordPress admin email' ),
		'alertSlack'         => ppm__( 'Slack webhook URL' ),
		'alertSlackHint'     => ppm__( 'Incoming Webhook https://hooks.slack.com/…' ),
		'alertTelegramToken' => ppm__( 'Telegram bot token' ),
		'alertTelegramChat'  => ppm__( 'Telegram chat id' ),
		'alertTest'          => ppm__( 'Test alert now' ),
		'alertTestBelow'     => ppm__( 'Alert test: thresholds not exceeded in the window.' ),
		'alertTestNoChannels'=> ppm__( 'Alert test: triggered, but no delivery channel is configured.' ),
		'alertTestSent'      => ppm__( 'Alert test: notification sent.' ),
		'alertTestDone'      => ppm__( 'Alert test finished.' ),

		'chartTitle'         => ppm__( 'Response time trend' ),
		'chartAutoRefresh'   => ppm__( 'Auto-refresh every 45s' ),
		'chartEmpty'         => ppm__( 'No data points in this window yet.' ),
		'chartHits'          => ppm__( 'Hits' ),
		'chartHitsAxis'      => ppm__( 'hits' ),
		'chartWorst'         => ppm__( 'Worst' ),
		'chartP95'           => ppm__( 'p95' ),
		'chartAvg'           => ppm__( 'Average' ),

		'culpritsTitle'      => ppm__( 'Culprits summary' ),
		'culpritsHint'       => ppm__( 'Attributed request time: SQL + HTTP by caller, hooks filling leftover PHP. Click a row to filter the URL table.' ),
		'culpritsEmpty'      => ppm__( 'No culprits in this window yet.' ),
		'culpritsTotal'      => ppm__( 'Total time' ),
		'culpritsFilter'     => ppm__( 'Component filter: %s' ),
		'culpritsClear'      => ppm__( 'Clear' ),
		'culpritsKnown'      => ppm__( 'Known' ),
		'culpritsUnexplained'=> ppm__( 'Unexplained' ),
		'culpritsLegacy'     => ppm__( 'Older records use a single likely-cause label until new traffic arrives.' ),
		'culpritsCoverage'   => ppm__( 'Known %1$s · unexplained %2$s' ),
		'culpritsHooks'      => ppm__( 'Hooks' ),
		'attrTitle'          => ppm__( 'Time by component' ),
		'attrSub'            => ppm__( 'Non-overlapping split: HTTP and SQL by call stack, hooks only within leftover PHP.' ),
		'attrEmpty'          => ppm__( 'No attribution for this record (collected before this feature).' ),
		'kindHttp'           => ppm__( 'HTTP' ),
		'kindSql'            => ppm__( 'SQL' ),
		'kindPhp'            => ppm__( 'PHP' ),
		'kindCore'           => ppm__( 'Core' ),
		'kindUnknown'        => ppm__( 'Unknown' ),
		'kindMixed'          => ppm__( 'Mixed' ),
		'kindMuPlugin'       => ppm__( 'MU-plugin' ),
		'kindPlugin'         => ppm__( 'Plugin' ),
		'kindTheme'          => ppm__( 'Theme' ),
		'kindCode'           => ppm__( 'Plugin / theme' ),
		'kindUnexplained'    => ppm__( 'Unexplained' ),
		'kindOther'          => ppm__( 'Other' ),
	);
}
