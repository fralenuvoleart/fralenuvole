<?php
// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/config-defaults.php';

// --- Option write guards ---
/**
 * Callbacks that rewrite every programmatic `active_plugins` write.
 *
 * Freesoul Deactivate Plugins answers `pre_update_option_active_plugins` with the list it
 * captured at bootstrap, which silently reverts the environment plugin reset.
 */
const FRL_ENV_BLOCKING_ACTIVE_PLUGIN_FILTERS = array( 'eos_dp_return_all_plugins' );

// --- Environment Map ---
const FRL_ENV_MAP = array(
	'pbservices.ge'                         => 'FRL_ENV_PBS_PRODUCTION',
	'ru.pbservices.ge'                      => 'FRL_ENV_PBS_RU_SUBDOMAIN',
	'pbproperty.ge'                         => 'FRL_ENV_PBP_PRODUCTION',
	'pbnova.com'                            => 'FRL_ENV_PBNOVA_PRODUCTION',
	'fralenuvole.art'                       => 'FRL_ENV_FRALENUVOLE_PRODUCTION',
	'master.fralenuvole.art'                => 'FRL_ENV_MASTER_TEMPLATE',
	'stg-pbservicesge-staging.kinsta.cloud' => 'FRL_ENV_PBS_STAGING',
	'stg-pbproperty-staging.kinsta.cloud'   => 'FRL_ENV_PBP_STAGING',
	'stg-pbnovacom-staging.kinsta.cloud'    => 'FRL_ENV_PBNOVA_STAGING',
);

// --- PBS ---
const FRL_ENV_PBS_TEMPLATE = array(
	'prefix'         => 'pbs',
	'modules'        => array(
		'pbs'             => true,
		'call_to_actions' => true,
		// subdomain_adapter is deliberately unmanaged here: its activation is a manual decision.
	),
	'plugin_options' => array(
		'schema_founder_name' => 'Rati (Iese) Abashmadze',
		'schema_founder_url'  => 'https://pbservices.ge/about/rati-abashmadze/',
		'schema_org_sameas'   => "https://www.facebook.com/PBservices.georgia\nhttps://www.instagram.com/pbservices.ge\nhttps://www.linkedin.com/company/pbservices/",
	),
	'schema'         => array(
		'service_offers' => array(
			'repeater'      => 'service-prices_price-options',
			'name'          => 'option-title',
			'name_fallback' => 'tab-title',
			'description'   => 'option-description',
			'prices'        => array(
				'EUR' => 'price-eur',
				'GEL' => array(
					'from'     => 'EUR',
					'subfield' => 'price-eur',
					'round'    => 10,
					'fallback' => 'price',
				),
			),
		),
		'howto'          => array(
			'name'          => 'service-howtos_title',
			'description'   => 'service-howtos_description',
			'totalTime'     => 'service-howtos_time',
			'estimatedCost' => 'service-howtos_cost',
			'repeater'      => 'service-howtos_howto',
			'step_name'     => 'title',
			'step_text'     => 'answer',
		),
	),
	'currency'       => array(
		'source' => 'nbg',
	),
);

const FRL_ENV_PBS_PRODUCTION = array(
	'extends'        => 'FRL_ENV_PBS_TEMPLATE',
	'counterpart'    => 'stg-pbservicesge-staging.kinsta.cloud',
	'plugin_options' => array(
		'wsform_webhook'          => true,
		'wsform_use_cron'         => true,
		'cta_webhook'             => true,
		'cta_use_cron'            => false,
		'debugger_rum'            => true,
		'thirdparty_cache_warmer' => true,
	),
);

const FRL_ENV_PBS_STAGING = array(
	'extends'        => 'FRL_ENV_PBS_TEMPLATE',
	'type'           => 'staging',
	'counterpart'    => 'pbservices.ge',
	'plugin_options' => array(
		'wsform_webhook'  => true,
		'wsform_use_cron' => false,
		'cta_webhook'     => true,
		'cta_use_cron'    => false,
	),
);

/** RU Subdomain - PBS replica on Russian server */
const FRL_ENV_PBS_RU_SUBDOMAIN = array(
	'extends'        => 'FRL_ENV_PBS_TEMPLATE',
	'prefix'         => 'pbs_ru',
	'wp_options'     => array(
		'blog_public' => 0,
	),
	'plugin_options' => array(
		'footer_html'          => '',
		'enable_custom_robots' => false,
		'custom_robots_txt'    => '',
	),
);

// --- PBP ---
const FRL_ENV_PBP_TEMPLATE = array(
	'prefix'         => 'pbp',
	'modules'        => array(
		'pbproperty'      => true,
		'call_to_actions' => true,
	),
	'plugin_options' => array(
		'header_html'         => 'file',
		'header_html_php'     => true,
		'schema_founder_name' => 'Sopho Chaduneli',
		'schema_founder_url'  => 'https://pbproperty.ge/',

	),
);

const FRL_ENV_PBP_PRODUCTION = array(
	'extends'        => 'FRL_ENV_PBP_TEMPLATE',
	'counterpart'    => 'stg-pbproperty-staging.kinsta.cloud',
	'plugin_options' => array(
		'wsform_webhook'  => true,
		'wsform_use_cron' => true,
		'cta_webhook'     => true,
		'cta_use_cron'    => false,
	),
);

const FRL_ENV_PBP_STAGING = array(
	'extends'     => 'FRL_ENV_PBP_TEMPLATE',
	'type'        => 'staging',
	'counterpart' => 'pbproperty.ge',
);

// --- PB Nova ---
const FRL_ENV_PBNOVA_TEMPLATE = array(
	'prefix'         => 'pbnova',
	'modules'        => array(
		'pbnova' => true,
	),
	'wp_options'     => array(
		'blog_public' => 0,
	),
	'plugin_options' => array(
		'schema_founder_name' => 'Francesco Castronovo',
		'schema_founder_url'  => 'https://pbnova.com/',
	),
);

const FRL_ENV_PBNOVA_PRODUCTION = array(
	'extends'     => 'FRL_ENV_PBNOVA_TEMPLATE',
	'type'        => 'staging', // Temporary: treated as staging until site is ready for production
	'counterpart' => 'stg-pbnovacom-staging.kinsta.cloud',
);

const FRL_ENV_PBNOVA_STAGING = array(
	'extends'     => 'FRL_ENV_PBNOVA_TEMPLATE',
	'type'        => 'staging',
	'counterpart' => 'pbnova.com',
);

// --- Fralenuvole ---
const FRL_ENV_FRALENUVOLE_PRODUCTION = array(
	'extends'        => 'FRL_ENV_MASTER_TEMPLATE',
	'prefix'         => 'frl',
	'plugins'        => array(
		'active' => array(
			'query-monitor/query-monitor.php',
		),
	),
	'modules'        => array(
		'frl' => true,
	),
	'plugin_options' => array(
		'schema_founder_name' => 'Francesco Castronovo',
		'schema_founder_url'  => 'https://fralenuvole.art/about/',
	),
);

/**
 * Adding a new Domain
 * 1. Add the domain to FRL_ENV_MAP
 * 2. Define a new domain template
 * 3. Add an instance constant with 'extends' and the diffs
 */
