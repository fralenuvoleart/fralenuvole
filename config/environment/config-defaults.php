<?php
// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// --- System Constants ---
const FRL_ENV_PREFIX         = FRL_PREFIX . '_';
const FRL_ENV_CACHE_GROUP    = 'environment';
const FRL_ENV_CACHE_KEY      = 'state';
const FRL_IGNORE_PLUGINS_KEY = 'ignore_plugins';
const FRL_IGNORE_OPTIONS_KEY = 'ignore_options';
const FRL_ENV_FILES_PATH     = 'config/environment/env-snippets/';

// Clear all website transients on environment migration on admin visits.
// Default true (safe with per-host throttle and admin-only guard).
const FRL_ENV_CLEAR_WEBSITE_TRANSIENTS = true;

// Subdomain prefixes that identify a staging environment.
// Used for sibling-domain detection (switcher button and secondary links filter).
// www. is NOT listed here — it is a canonical alias convention, handled separately.
const FRL_ENV_STAGING_PREFIXES = array( 'stg-', 'staging.', 'stage', 'dev.', 'test' );

// --- Base Default Configuration ---
/** Universal baseline applied to every site. Override per brand via templates. */
const FRL_ENV_DEFAULT = array(
	'prefix'         => 'default',
	'type'           => 'production',        // Base type
	'plugins'        => array(
		'active'   => array(
			'mail-queue/mail-queue.php',
		),
		'inactive' => array(
			'query-monitor/query-monitor.php',
		),
	),
	// Module keys: underscores only — hyphens break variable-name auto-discovery.
	'modules'        => array(
		'pbs'               => false,
		'pbproperty'        => false,
		'pbnova'            => false,
		'frl'               => false,
		'wsform'            => true,
		'call_to_actions'   => false,
		'thirdparty'        => true,
		'acf'               => false,
		'subdomain_adapter' => false,
	),
	'wp_options'     => array(
		'blog_public' => 1,
	),
	'plugin_options' => array(
		'header_html'                => '',
		'header_html_php'            => false,
		'footer_html'                => 'file',
		'debug'                      => false,
		'debugger_rum'               => false,
		'schema_founder_name'        => '',
		'schema_founder_url'         => '',
		'schema_org_sameas'          => '',
		'enable_custom_robots'       => false,
		'custom_robots_txt'          => '',
		'wsform_webhook'             => false,
		'wsform_use_cron'            => false,
		'cta_webhook'                => false,
		'cta_use_cron'               => false,
		'thirdparty_cache_warmer'    => false,
		'error_reporting_suppressed' => 'repeaterArray',
	),
	'schema'         => array(
		'service_offers' => array(),
		'howto'          => array(),
	),
	'currency'       => array(
		'source'   => 'fixed',
		'fallback' => array(
			'EUR' => 3.0,
			'USD' => 2.75,
		),
		'round'    => 10,
	),
);

/** Production Diffs from FRL_ENV_DEFAULT */
const FRL_ENV_DEFAULT_PRODUCTION = array(
	// FRL_ENV_DEFAULT represents default production
	'plugin_options' => array(
		'enable_custom_robots' => true,
		'custom_robots_txt'    => "User-agent: SemrushBot\nUser-agent: SiteAuditBot\nUser-agent: ClaudeBot\nAllow: /\nCrawl-delay: 10\n\nUser-agent: AhrefsBot\nUser-agent: AhrefsSiteAudit\nUser-agent: MJ12bot\nDisallow: /",
	),
);

/** Staging Diffs from FRL_ENV_DEFAULT */
const FRL_ENV_DEFAULT_STAGING = array(
	'type'           => 'staging',
	'plugins'        => array(
		'active'   => array(
			'query-monitor/query-monitor.php',
		),
		'inactive' => array(
			'mail-queue/mail-queue.php',
		),
	),
	'wp_options'     => array(
		'blog_public' => 0,
	),
	'plugin_options' => array(
		'debug'       => true,
		'footer_html' => '',
	),
);

// --- Generic Template ---
/** Base template for new websites with no dedicated brand template yet. */
const FRL_ENV_MASTER_TEMPLATE = array(
	'prefix'         => 'master',
	'plugins'        => array(
		'active' => array(
			'query-monitor/query-monitor.php',
		),
	),
	'plugin_options' => array(
		'debug'       => true,
		'footer_html' => '',
	),
);
