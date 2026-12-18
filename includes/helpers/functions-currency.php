<?php
/**
 * Currency Conversion Helpers
 *
 * Single source of truth for currency conversion across shortcodes and schema.
 * Fetches daily rates from the National Bank of Georgia (NBG) via WP-Cron and
 * caches them in a WP option with environment-configured fallback rates so
 * frontend requests never make outbound HTTP calls.
 *
 * @package Fralenuvole
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'FRL_CURRENCY_CRON_HOOK' ) ) {
	define( 'FRL_CURRENCY_CRON_HOOK', 'frl_refresh_currency_rates' );
}
if ( ! defined( 'FRL_CURRENCY_OPTION_KEY' ) ) {
	define( 'FRL_CURRENCY_OPTION_KEY', 'frl_currency_rates' );
}
if ( ! defined( 'FRL_CURRENCY_NBG_ENDPOINT' ) ) {
	define( 'FRL_CURRENCY_NBG_ENDPOINT', 'https://nbg.gov.ge/gw/api/ct/monetarypolicy/currencies/en/json/' );
}

if ( function_exists( 'add_action' ) ) {
	add_action( FRL_CURRENCY_CRON_HOOK, 'frl_currency_refresh_rates' );
	add_action( 'init', 'frl_currency_maybe_schedule_cron' );
}

/**
 * Get the active environment's currency configuration.
 *
 * Reads from the domain config's 'currency' key and applies `frl_currency_config`.
 *
 * @return array{source: string, fallback: array<string, float>, round: int}
 */
function frl_currency_get_config(): array {
	$defaults = array(
		'source'   => 'fixed',
		'fallback' => array(
			'EUR' => 3.0,
			'USD' => 2.75,
		),
		'round'    => 10,
	);

	$env_cfg = array();
	if ( class_exists( 'Frl_Environment_Config' ) ) {
		$domain_config = Frl_Environment_Config::get_domain_config();
		if ( is_array( $domain_config ) && isset( $domain_config['currency'] ) && is_array( $domain_config['currency'] ) ) {
			$env_cfg = $domain_config['currency'];
		}
	}

	$merged = array_replace_recursive( $defaults, $env_cfg );

	/**
	 * Filter the active currency conversion config.
	 *
	 * @param array $merged Currency config array.
	 */
	$filtered = function_exists( 'apply_filters' ) ? apply_filters( 'frl_currency_config', $merged ) : $merged;
	return is_array( $filtered ) ? $filtered : $merged;
}

/**
 * Parse a National Bank of Georgia JSON payload into per-unit GEL rates.
 *
 * NBG quotes `rate` per `quantity` units (e.g. quantity=10 for AED, 100 for RUB),
 * so each currency is normalized to `rate / quantity` GEL per 1 unit.
 *
 * @param string $json Raw JSON body from NBG endpoint.
 * @return array<string, float> Currency code => GEL per 1 unit (empty on invalid payload).
 */
function frl_currency_parse_nbg_payload( string $json ): array {
	if ( $json === '' ) {
		return array();
	}

	$decoded = json_decode( $json, true );
	if ( ! is_array( $decoded ) || empty( $decoded[0]['currencies'] ) || ! is_array( $decoded[0]['currencies'] ) ) {
		return array();
	}

	$rates = array( 'GEL' => 1.0 );
	foreach ( $decoded[0]['currencies'] as $entry ) {
		if ( ! is_array( $entry ) || empty( $entry['code'] ) || ! isset( $entry['rate'], $entry['quantity'] ) ) {
			continue;
		}
		$code     = strtoupper( trim( (string) $entry['code'] ) );
		$rate     = (float) $entry['rate'];
		$quantity = (float) $entry['quantity'];
		if ( $code !== '' && $rate > 0 && $quantity > 0 ) {
			$rates[ $code ] = $rate / $quantity;
		}
	}

	return count( $rates ) > 1 ? $rates : array();
}

/**
 * Compute the Unix timestamp for the next 03:00 Asia/Tbilisi occurrence.
 *
 * @param int|null $now Optional reference Unix timestamp (defaults to time()).
 * @return int Unix timestamp for the next 03:00 Tbilisi run.
 */
function frl_currency_next_schedule_timestamp( ?int $now = null ): int {
	$tz   = new DateTimeZone( 'Asia/Tbilisi' );
	$base = ( new DateTimeImmutable( '@' . ( $now ?? time() ) ) )->setTimezone( $tz );
	$next = $base->setTime( 3, 0, 0 );

	if ( $next <= $base ) {
		$next = $next->modify( '+1 day' );
	}

	return $next->getTimestamp();
}

/**
 * Schedule the daily NBG currency refresh cron at 03:00 Tbilisi time when live rates are enabled.
 */
function frl_currency_maybe_schedule_cron(): void {
	if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) ) {
		return;
	}

	// Short-circuit when already scheduled so public requests skip domain config lookup.
	if ( wp_next_scheduled( FRL_CURRENCY_CRON_HOOK ) ) {
		return;
	}

	$config = frl_currency_get_config();
	if ( ( $config['source'] ?? 'fixed' ) !== 'nbg' ) {
		return;
	}

	wp_schedule_event( frl_currency_next_schedule_timestamp(), 'daily', FRL_CURRENCY_CRON_HOOK );
}

/**
 * Refresh currency rates from NBG and persist them to the WP option store.
 *
 * Intended for WP-Cron or manual CLI triggers; never called on frontend page loads.
 *
 * @return bool True on successful update, false otherwise.
 */
function frl_currency_refresh_rates(): bool {
	if ( ! function_exists( 'wp_remote_get' ) || ! function_exists( 'update_option' ) ) {
		return false;
	}

	$config = frl_currency_get_config();
	if ( ( $config['source'] ?? 'nbg' ) !== 'nbg' ) {
		return false;
	}

	$response = wp_remote_get(
		FRL_CURRENCY_NBG_ENDPOINT,
		array(
			'timeout' => 5,
		)
	);

	if ( is_wp_error( $response ) ) {
		return false;
	}

	$status = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
	if ( $status !== 200 ) {
		return false;
	}

	$body  = function_exists( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $response ) : '';
	$rates = frl_currency_parse_nbg_payload( $body );
	if ( empty( $rates ) ) {
		return false;
	}

	update_option(
		FRL_CURRENCY_OPTION_KEY,
		array(
			'rates'   => $rates,
			'updated' => time(),
			'source'  => 'nbg',
		),
		false
	);

	frl_currency_get_rates( true );
	return true;
}

/**
 * Return the active GEL-pivoted currency rate map (cached per request).
 *
 * @param bool $reset Force-clear the in-request static cache.
 * @return array<string, float> Currency code => GEL per 1 unit.
 */
function frl_currency_get_rates( bool $reset = false ): array {
	static $cached = null;

	if ( $reset ) {
		$cached = null;
	}

	if ( $cached !== null ) {
		return $cached;
	}

	$config = frl_currency_get_config();
	$rates  = array( 'GEL' => 1.0 );

	if ( ! empty( $config['fallback'] ) && is_array( $config['fallback'] ) ) {
		foreach ( $config['fallback'] as $code => $val ) {
			$norm = strtoupper( trim( (string) $code ) );
			if ( $norm !== '' && is_numeric( $val ) && (float) $val > 0 ) {
				$rates[ $norm ] = (float) $val;
			}
		}
	}

	if ( ( $config['source'] ?? 'nbg' ) === 'nbg' && function_exists( 'get_option' ) ) {
		$stored = get_option( FRL_CURRENCY_OPTION_KEY, array() );
		if ( is_array( $stored ) && ! empty( $stored['rates'] ) && is_array( $stored['rates'] ) ) {
			foreach ( $stored['rates'] as $code => $val ) {
				$norm = strtoupper( trim( (string) $code ) );
				if ( $norm !== '' && is_numeric( $val ) && (float) $val > 0 ) {
					$rates[ $norm ] = (float) $val;
				}
			}
		}
	}

	/**
	 * Filter the resolved GEL-pivoted currency rate map.
	 *
	 * @param array<string, float> $rates Currency code => GEL per 1 unit.
	 */
	$filtered = function_exists( 'apply_filters' ) ? apply_filters( 'frl_currency_rates', $rates ) : $rates;
	$cached   = is_array( $filtered ) ? $filtered : $rates;
	return $cached;
}

/**
 * Short hash of the active currency rates for cache-key busting.
 *
 * @return string 8-character hash.
 */
function frl_currency_get_rate_hash(): string {
	$rates = frl_currency_get_rates();
	ksort( $rates );
	return substr( md5( (string) wp_json_encode( $rates ) ), 0, 8 );
}

/**
 * Convert a numeric amount between any two currencies in the active rate map.
 *
 * Uses GEL as the pivot currency: converted = (amount * rate[from]) / rate[to].
 * When $round_to >= 1, rounds to the nearest multiple of $round_to (e.g. 5 GEL);
 * when $round_to === 0, rounds to 2 decimal places.
 *
 * @param string|int|float $amount   Source amount.
 * @param string           $from     Source ISO currency code (e.g. 'EUR').
 * @param string           $to       Target ISO currency code (e.g. 'GEL').
 * @param int|null         $round_to Optional rounding step; null uses env config default.
 * @return int|float|null Converted numeric value, or null on invalid input/missing rate.
 */
function frl_convert_currency( $amount, string $from, string $to, ?int $round_to = null ) {
	if ( ! is_scalar( $amount ) ) {
		return null;
	}

	$clean = str_replace( array( ',', ' ' ), '', trim( (string) $amount ) );
	if ( ! is_numeric( $clean ) || (float) $clean <= 0 ) {
		return null;
	}

	$from_code = strtoupper( trim( $from ) );
	$to_code   = strtoupper( trim( $to ) );
	if ( $from_code === '' || $to_code === '' ) {
		return null;
	}

	$config = frl_currency_get_config();
	$step   = $round_to !== null ? $round_to : (int) ( $config['round'] ?? 10 );

	if ( $from_code === $to_code ) {
		$converted = (float) $clean;
	} else {
		$rates = frl_currency_get_rates();
		if ( empty( $rates[ $from_code ] ) || empty( $rates[ $to_code ] ) ) {
			return null;
		}
		$converted = ( (float) $clean * $rates[ $from_code ] ) / $rates[ $to_code ];
	}

	if ( $step >= 1 ) {
		return (int) ( round( $converted / $step ) * $step );
	}

	return round( $converted, 2 );
}
