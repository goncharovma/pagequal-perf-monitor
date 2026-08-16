<?php
/**
 * Hourly performance alerts: email, Slack, Telegram.
 *
 * @package PageQual_Performance_Monitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Schedule hourly alert checks.
 */
function ppm_schedule_alerts() {
	if ( ! wp_next_scheduled( PPM_CRON_ALERTS ) ) {
		wp_schedule_event( time() + ( 5 * MINUTE_IN_SECONDS ), 'hourly', PPM_CRON_ALERTS );
	}
}

/**
 * Remove alert schedule.
 */
function ppm_unschedule_alerts() {
	$timestamp = wp_next_scheduled( PPM_CRON_ALERTS );
	while ( $timestamp ) {
		wp_unschedule_event( $timestamp, PPM_CRON_ALERTS );
		$timestamp = wp_next_scheduled( PPM_CRON_ALERTS );
	}
}

/**
 * Cron callback.
 */
function ppm_run_alerts() {
	ppm_alerts_evaluate( false );
}
add_action( PPM_CRON_ALERTS, 'ppm_run_alerts' );

/**
 * Evaluate thresholds and optionally send notifications.
 *
 * @param bool $force Skip cooldown (manual test).
 * @return array<string, mixed>
 */
function ppm_alerts_evaluate( $force = false ) {
	$settings = ppm_settings( true );
	$result   = array(
		'triggered' => false,
		'sent'      => array(),
		'skipped'   => '',
		'summary'   => null,
		'worst'     => null,
		'reasons'   => array(),
	);

	if ( empty( $settings['alert_enabled'] ) && ! $force ) {
		$result['skipped'] = 'disabled';
		return $result;
	}

	$hours    = max( 1, (int) $settings['alert_window_hours'] );
	$audience = (string) $settings['alert_audience'];
	$args     = array(
		'hours'    => $hours,
		'audience' => $audience,
		'context'  => 'frontend',
		'order'    => 'worst_ms',
		'limit'    => 5,
		'min_ms'   => 0,
		'group'    => 'url',
	);

	$summary = ppm_query_summary( $args );
	$rows    = ppm_query_url_rows( $args );
	$worst   = isset( $rows[0] ) ? $rows[0] : null;

	$result['summary'] = $summary;
	$result['worst']   = $worst;

	$p95_limit   = (int) $settings['alert_p95_ms'];
	$worst_limit = (int) $settings['alert_worst_ms'];
	$reasons     = array();

	if ( (int) $summary['p95_ms'] >= $p95_limit && (int) $summary['records'] > 0 ) {
		$reasons[] = sprintf(
			/* translators: 1: measured p95 ms, 2: threshold ms */
			ppm__( 'p95 %1$sms ≥ threshold %2$sms' ),
			(int) $summary['p95_ms'],
			$p95_limit
		);
	}

	if ( $worst && (int) $worst['worst_ms'] >= $worst_limit ) {
		$reasons[] = sprintf(
			/* translators: 1: URL, 2: worst ms, 3: threshold ms */
			ppm__( 'worst URL %1$s — %2$sms ≥ threshold %3$sms' ),
			(string) $worst['url'],
			(int) $worst['worst_ms'],
			$worst_limit
		);
	}

	$result['reasons'] = $reasons;

	if ( empty( $reasons ) ) {
		$result['skipped'] = 'below_threshold';
		return $result;
	}

	$result['triggered'] = true;

	$fingerprint = md5(
		wp_json_encode(
			array(
				(int) $summary['p95_ms'],
				$worst ? (string) $worst['group_key'] : '',
				$worst ? (int) $worst['worst_ms'] : 0,
				implode( '|', $reasons ),
			)
		)
	);

	$state     = get_option( 'ppm_alert_state', array() );
	$state     = is_array( $state ) ? $state : array();
	$cooldown  = max( 15, (int) $settings['alert_cooldown_minutes'] ) * MINUTE_IN_SECONDS;
	$last_sent = isset( $state['last_sent_at'] ) ? (int) $state['last_sent_at'] : 0;
	$last_fp   = isset( $state['fingerprint'] ) ? (string) $state['fingerprint'] : '';

	if ( ! $force && $last_fp === $fingerprint && ( time() - $last_sent ) < $cooldown ) {
		$result['skipped'] = 'cooldown';
		return $result;
	}

	$message = ppm_alerts_format_message( $summary, $worst, $reasons, $hours );
	$sent    = array();

	$email = ppm_alerts_send_email( $settings, $message );
	if ( null !== $email ) {
		$sent['email'] = $email;
	}

	$slack = ppm_alerts_send_slack( $settings, $message );
	if ( null !== $slack ) {
		$sent['slack'] = $slack;
	}

	$telegram = ppm_alerts_send_telegram( $settings, $message );
	if ( null !== $telegram ) {
		$sent['telegram'] = $telegram;
	}

	$result['sent'] = $sent;

	if ( ! empty( $sent ) ) {
		update_option(
			'ppm_alert_state',
			array(
				'last_sent_at' => time(),
				'fingerprint'  => $fingerprint,
				'last_reasons' => $reasons,
			),
			false
		);
	} else {
		$result['skipped'] = 'no_channels';
	}

	return $result;
}

/**
 * Build plain-text alert body.
 *
 * @param array<string, mixed>      $summary Summary.
 * @param array<string, mixed>|null $worst   Worst URL row.
 * @param array<int, string>        $reasons Trigger reasons.
 * @param int                       $hours   Window hours.
 * @return array{subject:string,text:string}
 */
function ppm_alerts_format_message( array $summary, $worst, array $reasons, $hours ) {
	$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$subject = sprintf(
		/* translators: 1: site name, 2: hours */
		ppm__( '[%1$s] Performance alert (last %2$d h)' ),
		$site,
		(int) $hours
	);

	$lines   = array();
	$lines[] = $subject;
	$lines[] = '';
	$lines[] = implode( "\n", $reasons );
	$lines[] = '';
	$lines[] = sprintf( ppm__( 'Records: %d' ), (int) $summary['records'] );
	$lines[] = sprintf( ppm__( 'p95: %sms' ), (int) $summary['p95_ms'] );
	$lines[] = sprintf( ppm__( 'Worst: %sms' ), (int) $summary['worst_ms'] );
	$lines[] = sprintf( ppm__( 'Average: %sms' ), (int) $summary['avg_ms'] );

	if ( is_array( $worst ) ) {
		$lines[] = '';
		$lines[] = sprintf( ppm__( 'Slowest URL: %s' ), (string) $worst['url'] );
		$lines[] = sprintf( ppm__( 'Hits: %d · avg %sms · hint: %s' ), (int) $worst['hits'], (int) $worst['avg_ms'], (string) ( $worst['top_hint'] ?? '—' ) );
	}

	$admin = admin_url( 'admin.php?page=' . PPM_MENU_SLUG );
	$lines[] = '';
	$lines[] = sprintf( ppm__( 'Open monitor: %s' ), $admin );

	return array(
		'subject' => $subject,
		'text'    => implode( "\n", $lines ),
	);
}

/**
 * @param array<string, mixed>     $settings Settings.
 * @param array{subject:string,text:string} $message Message.
 * @return bool|null Null when channel unused.
 */
function ppm_alerts_send_email( array $settings, array $message ) {
	$raw = trim( (string) $settings['alert_email'] );
	if ( '' === $raw ) {
		$raw = (string) get_option( 'admin_email' );
	}
	if ( '' === $raw ) {
		return null;
	}

	$to = array_filter( array_map( 'trim', preg_split( '/[\s,;]+/', $raw ) ?: array() ) );
	if ( empty( $to ) ) {
		return null;
	}

	$ok = wp_mail( $to, $message['subject'], $message['text'] );

	return (bool) $ok;
}

/**
 * @param array<string, mixed>     $settings Settings.
 * @param array{subject:string,text:string} $message Message.
 * @return bool|null
 */
function ppm_alerts_send_slack( array $settings, array $message ) {
	$url = trim( (string) $settings['alert_slack_webhook'] );
	if ( '' === $url ) {
		return null;
	}

	$response = wp_remote_post(
		$url,
		array(
			'timeout' => 8,
			'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
			'body'    => wp_json_encode(
				array(
					'text' => $message['text'],
				)
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		return false;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );

	return $code >= 200 && $code < 300;
}

/**
 * @param array<string, mixed>     $settings Settings.
 * @param array{subject:string,text:string} $message Message.
 * @return bool|null
 */
function ppm_alerts_send_telegram( array $settings, array $message ) {
	$token = trim( (string) $settings['alert_telegram_bot_token'] );
	$chat  = trim( (string) $settings['alert_telegram_chat_id'] );
	if ( '' === $token || '' === $chat ) {
		return null;
	}

	$response = wp_remote_post(
		'https://api.telegram.org/bot' . rawurlencode( $token ) . '/sendMessage',
		array(
			'timeout' => 8,
			'body'    => array(
				'chat_id' => $chat,
				'text'    => $message['text'],
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		return false;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );

	return $code >= 200 && $code < 300;
}
