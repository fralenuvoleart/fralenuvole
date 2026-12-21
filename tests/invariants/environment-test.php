<?php
/**
 * Invariant: Unmapped incoming hosts (e.g. Kinsta temporary domains) never email
 * admin alerts on public requests, still email for admin/migrate requests, and
 * frl_currency_maybe_schedule_cron() short-circuits before domain lookup when
 * the daily cron event is already scheduled.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/assert.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/tmp/wp/' );
}

$GLOBALS['frl_test_has_access']       = false;
$GLOBALS['frl_test_logs']             = array();
$GLOBALS['frl_test_next_scheduled']   = false;
$GLOBALS['frl_test_scheduled_events'] = array();

if ( ! defined( 'FRL_ENV_MAP' ) ) {
	define(
		'FRL_ENV_MAP',
		array(
			'pbservices.ge' => 'FRL_ENV_PBS_PRODUCTION',
		)
	);
}
if ( ! defined( 'FRL_ENV_DEFAULT' ) ) {
	define( 'FRL_ENV_DEFAULT', array( 'modules' => array() ) );
}
if ( ! defined( 'FRL_ENV_DEFAULT_PRODUCTION' ) ) {
	define( 'FRL_ENV_DEFAULT_PRODUCTION', array() );
}
if ( ! defined( 'FRL_ENV_DEFAULT_STAGING' ) ) {
	define( 'FRL_ENV_DEFAULT_STAGING', array() );
}
if ( ! defined( 'FRL_ENV_PBS_PRODUCTION' ) ) {
	define(
		'FRL_ENV_PBS_PRODUCTION',
		array(
			'type'     => 'production',
			'currency' => array(
				'source'   => 'nbg',
				'fallback' => array(
					'EUR' => 3.0,
					'USD' => 2.75,
				),
				'round'    => 10,
			),
		)
	);
}

if ( ! class_exists( 'Frl_Environment_Manager' ) ) {
	class Frl_Environment_Manager {
		const CACHE_GROUP = 'environment';
	}
}

function frl_normalize_host( string $host ): string {
	$host = strtolower( trim( $host ) );
	$host = preg_replace( '/:\d+$/', '', $host );
	return preg_replace( '/^www\./', '', (string) $host );
}

function frl_is_array_not_empty( $value, $key = null ): bool {
	if ( ! is_array( $value ) ) {
		return false;
	}
	if ( $key !== null ) {
		return isset( $value[ $key ] ) && is_array( $value[ $key ] ) && ! empty( $value[ $key ] );
	}
	return ! empty( $value );
}

function frl_has_access(): bool {
	return (bool) $GLOBALS['frl_test_has_access'];
}

function frl_log( $message, $context = array(), $force_email = true ): void {
	$GLOBALS['frl_test_logs'][] = array(
		'message'     => $message,
		'context'     => $context,
		'force_email' => $force_email,
	);
}

function frl_cache_remember( string $group, string $key, callable $callback ) {
	unset( $group, $key );
	return $callback();
}

function site_url(): string {
	return 'https://pbservices.ge';
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
	unset( $hook, $callback, $priority, $accepted_args );
}

function apply_filters( $hook, $value ) {
	unset( $hook );
	return $value;
}

function wp_next_scheduled( $hook ) {
	unset( $hook );
	return $GLOBALS['frl_test_next_scheduled'];
}

function wp_schedule_event( $timestamp, $recurrence, $hook ): bool {
	$GLOBALS['frl_test_scheduled_events'][] = array(
		'timestamp'  => $timestamp,
		'recurrence' => $recurrence,
		'hook'       => $hook,
	);
	return true;
}

require_once dirname( __DIR__, 2 ) . '/core/environment/class-environment-config.php';
require_once dirname( __DIR__, 2 ) . '/includes/helpers/functions-currency.php';

// 1. Public request on unmapped Kinsta temp domain: logs without emailing.
$_SERVER['HTTP_HOST']           = 'pbservicesge.kinsta.cloud';
$GLOBALS['frl_test_has_access'] = false;
$GLOBALS['frl_test_logs']       = array();

$public_config = Frl_Environment_Config::build_domain_config();
frl_test_same( null, $public_config, 'Unmapped host returns null config on public request' );
frl_test_same( 1, count( $GLOBALS['frl_test_logs'] ), 'Unmapped host still writes one log entry on public request' );
frl_test_same( false, $GLOBALS['frl_test_logs'][0]['force_email'], 'Unmapped host does not email admin on public request' );

// 2. Admin/migrate request on unmapped domain: logs AND emails admin.
$GLOBALS['frl_test_has_access'] = true;
$GLOBALS['frl_test_logs']       = array();

$admin_config = Frl_Environment_Config::build_domain_config();
frl_test_same( null, $admin_config, 'Unmapped host returns null config on admin request' );
frl_test_same( 1, count( $GLOBALS['frl_test_logs'] ), 'Unmapped host writes one log entry on admin request' );
frl_test_same( true, $GLOBALS['frl_test_logs'][0]['force_email'], 'Unmapped host still emails admin on admin/migrate request' );

// 3. Currency cron scheduler short-circuits before domain lookup when already scheduled.
$_SERVER['HTTP_HOST']                 = 'pbservicesge.kinsta.cloud';
$GLOBALS['frl_test_has_access']       = false;
$GLOBALS['frl_test_logs']             = array();
$GLOBALS['frl_test_next_scheduled']   = 1700000000;
$GLOBALS['frl_test_scheduled_events'] = array();

frl_currency_maybe_schedule_cron();
frl_test_same( 0, count( $GLOBALS['frl_test_logs'] ), 'Already-scheduled currency cron does not trigger domain config lookup' );
frl_test_same( 0, count( $GLOBALS['frl_test_scheduled_events'] ), 'Already-scheduled currency cron does not reschedule' );

// 4. Currency cron scheduler schedules daily event when unscheduled on nbg-configured mapped domain.
$_SERVER['HTTP_HOST']                 = 'pbservices.ge';
$GLOBALS['frl_test_logs']             = array();
$GLOBALS['frl_test_next_scheduled']   = false;
$GLOBALS['frl_test_scheduled_events'] = array();

frl_currency_maybe_schedule_cron();
frl_test_same( 0, count( $GLOBALS['frl_test_logs'] ), 'Mapped domain schedules currency cron cleanly without errors' );
frl_test_same( 1, count( $GLOBALS['frl_test_scheduled_events'] ), 'Unscheduled nbg domain schedules daily currency cron' );
frl_test_same( FRL_CURRENCY_CRON_HOOK, $GLOBALS['frl_test_scheduled_events'][0]['hook'], 'Scheduled hook matches FRL_CURRENCY_CRON_HOOK' );
frl_test_same( 'daily', $GLOBALS['frl_test_scheduled_events'][0]['recurrence'], 'Scheduled recurrence is daily' );

frl_test_done();
