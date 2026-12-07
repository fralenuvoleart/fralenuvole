<?php

/**
 * Subdomain Adapter — Configuration Constants
 *
 * @package Fralenuvole
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main domain → language-to-subdomain mapping.
 *
 * Top-level keys are recognized main domains (production, staging, etc.).
 * Inner keys are Polylang language slugs mapped to their subdomain hosts.
 * 'default_lang' key specifies the default language for that main domain
 * (the one with no URL prefix in Polylang).
 *
 * @example
 *   On pbservices.ge, RU content → ru.pbservices.ge, AR → ar.pbservices.ge.
 *   On stg-pbservicesge-staging.kinsta.cloud, only RU is mapped (to same production subdomain).
 *   EN is the default on both (no prefix on main domain).
 *
 * @see Frl_Subdomain_Adapter::detect()
 */
define(
	'FRL_SUBDOMAIN_ADAPTER_MAP',
	array(
		'pbservices.ge'                         => array(
			'ru'           => 'ru.pbservices.ge',
			// Future: 'ar' => 'ar.pbservices.ge',
			'default_lang' => 'en',
		),
		'stg-pbservicesge-staging.kinsta.cloud' => array(
			'ru'           => 'ru.pbservices.ge',
			'default_lang' => 'en',
		),
	// Future cross-env example:
	// 'pbproperty.ge' => [
	//     'ru'      => 'ru.pbproperty.ge',
	//     'default_lang' => 'en',
	// ],
	)
);

/**
 * Block types that commonly contain site URLs.
 *
 * Extend to add third-party block types that frequently contain
 * site URLs to skip the host-scan guard for those blocks.
 */
const FRL_SUBDOMAIN_ADAPTER_LEGACY_URL_BLOCKS = array(
	'core/navigation',
	'core/navigation-link',
	'core/navigation-submenu',
	'core/button',
	'core/image',
	'core/custom-html',
);
