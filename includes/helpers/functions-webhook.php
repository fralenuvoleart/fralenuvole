<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks if an operation is a duplicate using an atomic lock (wp_cache_add or add_option).
 *
 * @param string $key      Unique identifier for the operation.
 * @param int    $interval Lock duration in seconds (default 60).
 * @return bool True if it's a duplicate (locked), false otherwise.
 */
function frl_is_duplicate_operation( string $key, int $interval = 60 ): bool {
	if ( empty( $key ) || $interval <= 0 ) {
		return false;
	}

	$hash = md5( $key );

	if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_add' ) ) {
		return ! wp_cache_add( 'dedup_' . $hash, time(), 'frl_webhook_dedup', $interval );
	}

	$option_name = '_frl_wh_dedup_' . $hash;
	$expires_at  = time() + $interval;

	if ( add_option( $option_name, $expires_at, '', false ) ) {
		return false;
	}

	$existing = (int) get_option( $option_name, 0 );
	if ( $existing > time() ) {
		return true;
	}

	// Expired lock row: replace atomically.
	delete_option( $option_name );
	return ! add_option( $option_name, $expires_at, '', false );
}

/**
 * Release a dedup lock acquired by frl_is_duplicate_operation().
 *
 * @param string $key Unique operation key.
 * @return void
 */
function frl_release_dedup_lock( string $key ): void {
	if ( '' === $key ) {
		return;
	}
	$hash = md5( $key );
	if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( 'dedup_' . $hash, 'frl_webhook_dedup' );
		return;
	}
	delete_option( '_frl_wh_dedup_' . $hash );
}

/**
 * Schedules a fire-and-forget webhook dispatch via WP-Cron.
 * The actual cURL call runs in a background cron job ('frl_webhook_dispatch' action).
 *
 * @param string      $url            Webhook endpoint URL.
 * @param array       $data           Payload to send.
 * @param string|null $dedup_key      Optional unique key for dedup.
 * @param int         $dedup_interval Lock duration in seconds (default 60).
 * @return bool True if the event was scheduled, false on failure.
 */
function frl_send_webhook_async( string $url, array $data, ?string $dedup_key = null, int $dedup_interval = 60 ): bool {
	if ( $dedup_key !== null && frl_is_duplicate_operation( $dedup_key, $dedup_interval ) ) {
		// Expected condition (duplicate fire inside lock window) — intentionally silent, no log/email.
		return true; // Treat as success to avoid triggering error flows
	}

	// _frl_uuid is always a unique UUID to defeat WP-Cron's 10-minute dedup.
	// The caller's $dedup_key (if any) was already checked above via transient.
	// Mixing a deterministic dedup_key into _frl_uuid would cause wp_schedule_single_event
	// to return false when the transient expires but WP-Cron still has the old event queued.
	$_frl_uuid = wp_generate_uuid4();

	$scheduled = wp_schedule_single_event(
		time(),
		'frl_webhook_dispatch',
		array(
			array(
				'url'       => $url,
				'data'      => $data,
				'_frl_uuid' => $_frl_uuid,
			),
		)
	);
	if ( false === $scheduled ) {
		if ( $dedup_key !== null && $dedup_key !== '' ) {
			frl_release_dedup_lock( $dedup_key );
		}
		frl_log( 'WEBHOOK ERROR: frl_send_webhook_async() — wp_schedule_single_event failed' );
		return false;
	}
	return true;
}
/**
 * Registers the frl_webhook_dispatch cron handler. Called explicitly from
 * frl_load_core_components() (fralenuvole.php) — not at file-root scope.
 */
function frl_webhook_init(): void {
	add_action( 'frl_webhook_dispatch', 'frl_webhook_dispatch_handler' );
}

/**
 * Cron handler for 'frl_webhook_dispatch'. Dispatches the webhook and,
 * on failure, retries with backoff up to FRL_WEBHOOK_RETRY['max_attempts']
 * (config/config-base.php).
 *
 * @param array $args Contains url, data, _frl_uuid, and optional _frl_attempt.
 */
function frl_webhook_dispatch_handler( array $args ): void {
	$url     = $args['url'] ?? '';
	$data    = $args['data'] ?? array();
	$attempt = (int) ( $args['_frl_attempt'] ?? 0 );
	$uuid    = $args['_frl_uuid'] ?? wp_generate_uuid4();

	// dedup_key stays null: already deduped at scheduling time, and retries must not self-block.
	$result = frl_send_webhook( $url, $data );

	if ( $result['success'] ) {
		return;
	}

	if ( $attempt >= FRL_WEBHOOK_RETRY['max_attempts'] ) {
		// Persist failed payload in a bounded non-autoloaded dead-letter option (last 50) for replay.
		$dead_letter   = get_option( '_frl_webhook_failed', array() );
		$dead_letter   = is_array( $dead_letter ) ? $dead_letter : array();
		$dead_letter[] = array(
			'uuid'      => $uuid,
			'url'       => $url,
			'data'      => $data,
			'attempts'  => $attempt + 1,
			'error'     => $result['error'] ?? ( 'HTTP ' . ( $result['http_code'] ?? 0 ) ),
			'failed_at' => gmdate( 'c' ),
		);
		if ( count( $dead_letter ) > 50 ) {
			$dead_letter = array_slice( $dead_letter, -50 );
		}
		update_option( '_frl_webhook_failed', $dead_letter, false );

		frl_log(
			'WEBHOOK ERROR: giving up after {attempts} attempt(s) for {url} (stored in _frl_webhook_failed)',
			array(
				'attempts' => $attempt + 1,
				'url'      => $url,
			)
		);
		if ( function_exists( 'frl_email_error_notification' ) && function_exists( 'frl_get_option' ) && frl_get_option( 'error_reporting_email' ) ) {
			frl_email_error_notification(
				sprintf( 'Webhook permanently failed after %d attempts for %s (UUID: %s). Payload saved in _frl_webhook_failed.', $attempt + 1, $url, $uuid )
			);
		}
		return;
	}

	$retry_delays = FRL_WEBHOOK_RETRY['delays'];
	$delay        = $retry_delays[ $attempt ] ?? end( $retry_delays );
	$scheduled    = wp_schedule_single_event(
		time() + $delay,
		'frl_webhook_dispatch',
		array(
			array(
				'url'          => $url,
				'data'         => $data,
				'_frl_uuid'    => $uuid,
				'_frl_attempt' => $attempt + 1,
			),
		)
	);

	frl_log(
		$scheduled
			? 'WEBHOOK RETRY: scheduling attempt {attempt} in {delay}s for {url}'
			: 'WEBHOOK ERROR: retry scheduling failed for {url} after attempt {attempt}',
		array(
			'attempt' => $attempt + 1,
			'delay'   => $delay,
			'url'     => $url,
		)
	);
}


/**
 * Dispatches a webhook via cURL. Same cURL options/timeouts/failure-logging
 * behavior as the original frl_wsf_execute_webhook_submission() — only the
 * log message text now references frl_send_webhook() (cosmetic only).
 *
 * @param string      $url            Webhook endpoint URL.
 * @param array       $data           Payload to send.
 * @param string|null $dedup_key      Optional unique key for dedup.
 * @param int         $dedup_interval Lock duration in seconds (default 60).
 * @param int         $timeout        Total request timeout in seconds (default 15).
 * @return array{success: bool, http_code: int, error: ?string}
 */
function frl_send_webhook( string $url, array $data, ?string $dedup_key = null, int $dedup_interval = 60, int $timeout = 15 ): array {
	if ( $dedup_key !== null && frl_is_duplicate_operation( $dedup_key, $dedup_interval ) ) {
		// Expected condition (duplicate fire inside lock window) — intentionally silent, no log/email.
		return array(
			'success'   => true, // Treat as success to avoid triggering error flows
			'http_code' => 200,
			'error'     => null,
		);
	}

	if ( empty( $url ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
		frl_log( 'WEBHOOK ERROR: frl_send_webhook() - Invalid or missing webhook URL.', array( 'url' => $url ) );
		return array(
			'success'   => false,
			'http_code' => 0,
			'error'     => 'invalid_url',
		);
	}

	$json_payload = json_encode( $data );
	if ( $json_payload === false ) {
		$error = json_last_error_msg();
		frl_log(
			'WEBHOOK ERROR: Failed to encode data to JSON in frl_send_webhook(). Error: {error}. Data: {data}',
			array(
				'error' => $error,
				'data'  => print_r( $data, true ),
			)
		);
		return array(
			'success'   => false,
			'http_code' => 0,
			'error'     => $error,
		);
	}

	$result = array(
		'success'   => false,
		'http_code' => 0,
		'error'     => null,
	);

	$ch = curl_init( $url );
	if ( false === $ch ) {
		$result['error'] = 'Failed to initialize cURL handle';
		frl_log( 'WEBHOOK ERROR: curl_init() failed for {url}', array( 'url' => $url ) );
		return $result;
	}

	try {
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_HTTPHEADER, array( 'Accept: application/json', 'Content-Type: application/json' ) );
		curl_setopt( $ch, CURLOPT_POST, true );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $json_payload );
		curl_setopt( $ch, CURLOPT_TIMEOUT, $timeout );
		curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, 5 );
		curl_setopt( $ch, CURLOPT_NOSIGNAL, true );
		curl_setopt( $ch, CURLOPT_ENCODING, '' );

		$response            = curl_exec( $ch );
		$http_code           = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		$result['http_code'] = $http_code;

		if ( $response === false ) {
			$error           = curl_error( $ch );
			$result['error'] = $error;
			frl_log(
				'WEBHOOK ERROR: cURL execution failed for frl_send_webhook(). Error: {error}. Payload: {payload}',
				array(
					'error'   => $error,
					'payload' => $json_payload,
				)
			);
		} elseif ( $http_code < 200 || $http_code >= 300 ) {
			$result['error'] = 'http_' . $http_code;
			frl_log(
				'WEBHOOK ERROR: Received non-2xx HTTP status code ({status}) in frl_send_webhook(). Response: {response}. Payload: {payload}',
				array(
					'status'   => $http_code,
					'response' => $response,
					'payload'  => $json_payload,
				)
			);
		} else {
			$result['success'] = true;
		}
	} finally {
		$ch = null; // curl_close() deprecated since PHP 8.5; no-op since 8.0
	}

	return $result;
}
