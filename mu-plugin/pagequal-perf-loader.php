<?php
/**
 * Plugin Name: PageQual Perf Monitor Loader
 * Description: Optional extra file that marks request start before regular plugins load and enables SAVEQUERIES for a valid deep-profile cookie. This plugin does not install it.
 * Version: 1.0.0
 * Author: PageQual
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'PPM_REQUEST_START' ) ) {
	define(
		'PPM_REQUEST_START',
		isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_TIME_FLOAT'] ) ) : microtime( true )
	);
}

$ppm_given = isset( $_COOKIE['ppm_deep'] ) ? sanitize_text_field( wp_unslash( (string) $_COOKIE['ppm_deep'] ) ) : '';
if ( '' !== $ppm_given ) {
	$ppm_salt = 'ppm-fallback-salt';
	if ( defined( 'AUTH_SALT' ) && AUTH_SALT ) {
		$ppm_salt = AUTH_SALT;
	} elseif ( defined( 'NONCE_SALT' ) && NONCE_SALT ) {
		$ppm_salt = NONCE_SALT;
	}

	$ppm_ok = false;

	// Token rotates daily; yesterday is accepted to survive the UTC boundary.
	foreach ( array( 0, -1 ) as $ppm_offset ) {
		$ppm_day      = gmdate( 'Y-m-d', time() + ( $ppm_offset * 86400 ) );
		$ppm_expected = hash_hmac( 'sha256', 'ppm-deep|' . $ppm_day, $ppm_salt );
		if ( hash_equals( $ppm_expected, $ppm_given ) ) {
			$ppm_ok = true;
			break;
		}
	}

	if ( $ppm_ok ) {
		if ( ! defined( 'PPM_DEEP' ) ) {
			define( 'PPM_DEEP', true );
		}
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
	}

	unset( $ppm_salt, $ppm_given, $ppm_ok, $ppm_offset, $ppm_day, $ppm_expected );
}
