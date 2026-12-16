<?php
/**
 * Invariant: Currency conversion parses NBG rates (including quantity > 1),
 * converts across any currency pair via GEL pivot with configurable rounding,
 * falls back safely on API errors, and drives both [frl_repeater] and
 * Service.hasOfferCatalog from the configured EUR subfield.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/wp-stub.php';

if ( ! defined( 'FRL_DIR_PATH' ) ) {
	define( 'FRL_DIR_PATH', FRL_TEST_PLUGIN_DIR );
}

$GLOBALS['frl_test_meta']       = array();
$GLOBALS['frl_test_titles']     = array();
$GLOBALS['frl_test_http_reply'] = array();

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key = '', $single = false ) {
		unset( $single );
		return $GLOBALS['frl_test_meta'][ (int) $post_id ][ $key ] ?? '';
	}
}

if ( ! function_exists( 'frl_get_post_meta' ) ) {
	function frl_get_post_meta( $post_id, $key, $single = true ) {
		return get_post_meta( $post_id, $key, $single );
	}
}

if ( ! function_exists( 'get_the_title' ) ) {
	function get_the_title( $post = 0 ) {
		return $GLOBALS['frl_test_titles'][ (int) $post ] ?? '';
	}
}

if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post = 0 ) {
		return 'https://pbservices.ge/services/post-' . (int) $post . '/';
	}
}

if ( ! function_exists( 'get_post_thumbnail_id' ) ) {
	function get_post_thumbnail_id( $post = 0 ) {
		unset( $post );
		return 0;
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text, $remove_breaks = false ) {
		unset( $remove_breaks );
		return trim( strip_tags( (string) $text ) );
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return is_array( $thing ) && ! empty( $thing['_wp_error'] );
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		unset( $url, $args );
		return $GLOBALS['frl_test_http_reply'];
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) ? (int) ( $response['code'] ?? 0 ) : 0;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
	}
}

if ( ! function_exists( 'frl_get_repeater_field' ) ) {
	function frl_get_repeater_field( int $post_id, string $field, ?int $index = null, ?string $subfield = null ) {
		$rows = $GLOBALS['frl_test_meta'][ $post_id ][ $field ] ?? null;
		if ( ! is_array( $rows ) ) {
			return null;
		}
		if ( $index !== null && $subfield !== null ) {
			return $rows[ $index ][ $subfield ] ?? null;
		}
		return $rows;
	}
}

if ( ! function_exists( 'shortcode_atts' ) ) {
	function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
		unset( $shortcode );
		$atts = (array) $atts;
		$out  = array();
		foreach ( $pairs as $name => $default ) {
			$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
		}
		return $out;
	}
}

if ( ! function_exists( 'frl_generate_cache_key' ) ) {
	function frl_generate_cache_key( ...$parts ): string {
		return implode( '_', array_filter( $parts, static fn( $p ) => $p !== '' ) );
	}
}

if ( ! function_exists( 'frl_get_post_cache_version' ) ) {
	function frl_get_post_cache_version( int $post_id ): int {
		unset( $post_id );
		return 1;
	}
}

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID = 0;
	}
}

require_once FRL_TEST_PLUGIN_DIR . 'config/environment/config-environment.php';
require_once FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions-currency.php';
require_once FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions-schema.php';
require_once FRL_TEST_PLUGIN_DIR . 'public/schema/class-builder.php';
require_once FRL_TEST_PLUGIN_DIR . 'public/shortcodes.php';

// 0. Environment defaults keep non-Georgian sites on 'fixed'; PBS template opts into 'nbg'.
frl_test_same( 'fixed', FRL_ENV_DEFAULT['currency']['source'], 'FRL_ENV_DEFAULT currency source defaults to fixed' );
frl_test_same( 'nbg', FRL_ENV_PBS_TEMPLATE['currency']['source'], 'FRL_ENV_PBS_TEMPLATE enables live NBG source' );

// Opt into NBG source for the live-refresh tests (matching PBS template).
add_filter(
	'frl_currency_config',
	function ( $cfg ) {
		$cfg['source'] = 'nbg';
		return $cfg;
	}
);

// 0b. Daily cron pins to next 03:00 Asia/Tbilisi (UTC+4).
$before_three = strtotime( '2026-12-16 01:30:00 +0400' );
$after_three  = strtotime( '2026-12-16 04:00:00 +0400' );
frl_test_same( strtotime( '2026-12-16 03:00:00 +0400' ), frl_currency_next_schedule_timestamp( $before_three ), 'Before 03:00 Tbilisi schedules same-day 03:00' );
frl_test_same( strtotime( '2026-12-17 03:00:00 +0400' ), frl_currency_next_schedule_timestamp( $after_three ), 'After 03:00 Tbilisi schedules next-day 03:00' );

// 1. NBG payload parsing handles quantity=1 and quantity>1, rejects invalid JSON.
$nbg_json = wp_json_encode(
	array(
		array(
			'date'       => '2026-12-16',
			'currencies' => array(
				array(
					'code'     => 'EUR',
					'quantity' => 1,
					'rate'     => 3.05,
				),
				array(
					'code'     => 'USD',
					'quantity' => 1,
					'rate'     => 2.75,
				),
				array(
					'code'     => 'AED',
					'quantity' => 10,
					'rate'     => 7.50,
				),
			),
		),
	)
);

$parsed = frl_currency_parse_nbg_payload( $nbg_json );
frl_test_same( 1.0, $parsed['GEL'], 'Parsed NBG rates include GEL=1.0' );
frl_test_same( 3.05, $parsed['EUR'], 'Parsed NBG EUR rate' );
frl_test_same( 0.75, $parsed['AED'], 'Parsed NBG AED normalized by quantity=10' );
frl_test_same( array(), frl_currency_parse_nbg_payload( '{bad json' ), 'Invalid NBG JSON returns empty array' );

// 2. Fallback rates work before any NBG refresh; hash changes after NBG refresh.
$hash_before = frl_currency_get_rate_hash();
frl_test_same( 750, frl_convert_currency( 250, 'EUR', 'GEL', 5 ), 'Fallback rate 3.0 converts 250 EUR to 750 GEL' );

// 3. Refresh from NBG persists rates and updates hash; failed HTTP leaves rates intact.
$GLOBALS['frl_test_http_reply'] = array(
	'code' => 200,
	'body' => $nbg_json,
);
frl_test_same( true, frl_currency_refresh_rates(), 'NBG refresh succeeds on HTTP 200' );
$hash_after = frl_currency_get_rate_hash();
frl_test_same( true, $hash_before !== $hash_after, 'Rate hash changes after NBG update' );

// 240 EUR * 3.05 = 732 GEL -> nearest 5 = 730, nearest 10 = 730, nearest 1 = 732, 0 = 732.0.
frl_test_same( 730, frl_convert_currency( 240, 'EUR', 'GEL', 5 ), 'EUR->GEL rounds to nearest 5' );
frl_test_same( 730, frl_convert_currency( 240, 'EUR', 'GEL', 10 ), 'EUR->GEL rounds to nearest 10' );
frl_test_same( 732, frl_convert_currency( 240, 'EUR', 'GEL', 1 ), 'EUR->GEL rounds to nearest 1' );
frl_test_same( 732.0, frl_convert_currency( 240, 'EUR', 'GEL', 0 ), 'EUR->GEL round=0 keeps 2 decimals' );

// Cross-currency EUR -> USD via GEL pivot: 100 * 3.05 / 2.75 = 110.909... -> 110.91.
frl_test_same( 110.91, frl_convert_currency( 100, 'EUR', 'USD', 0 ), 'Cross-currency EUR->USD works via GEL pivot' );
frl_test_same( null, frl_convert_currency( 'abc', 'EUR', 'GEL' ), 'Non-numeric amount returns null' );
frl_test_same( null, frl_convert_currency( 100, 'EUR', 'ZZZ' ), 'Unknown target currency returns null' );

// Failed NBG refresh does not overwrite stored rates.
$GLOBALS['frl_test_http_reply'] = array(
	'code' => 500,
	'body' => '',
);
frl_test_same( false, frl_currency_refresh_rates(), 'HTTP 500 refresh returns false' );
frl_test_same( 730, frl_convert_currency( 240, 'EUR', 'GEL', 5 ), 'Stored NBG rate preserved after HTTP 500' );

// 4. [frl_repeater] converts EUR -> GEL when from/to attributes are passed.
$post_obj                        = new WP_Post();
$post_obj->ID                    = 201;
$GLOBALS['post']                 = $post_obj;
$GLOBALS['frl_test_titles'][201] = 'Individual Entrepreneur Registration';
$GLOBALS['frl_test_meta'][201]   = array(
	'service-prices_price-options' => array(
		array(
			'tab-title' => 'IE + Bank Account - Remotely',
			'price-eur' => '240',
			'price'     => '999', // Stale manual GEL — price-eur must win.
		),
		array(
			'tab-title' => 'IE registration - In-person',
			'price-eur' => '',
			'price'     => '230', // Unmigrated row — manual GEL fallback keeps schema working.
		),
	),
);

$sc_gel = frl_shortcode_repeater(
	array(
		'field'    => 'service-prices_price-options',
		'index'    => '0',
		'subfield' => 'price-eur',
		'from'     => 'EUR',
		'to'       => 'GEL',
		'round'    => '5',
	)
);
frl_test_same( '730', $sc_gel, '[frl_repeater from=EUR to=GEL round=5] outputs converted GEL' );

$sc_eur = frl_shortcode_repeater(
	array(
		'field'    => 'service-prices_price-options',
		'index'    => '0',
		'subfield' => 'price-eur',
	)
);
frl_test_same( '240', $sc_eur, '[frl_repeater] without from/to outputs raw EUR' );

// 5. Service.php schema derives GEL from price-eur (overriding stale manual price) and falls back on unmigrated rows.
add_filter(
	'frl_schema_service_offers_config',
	function () {
		return FRL_ENV_PBS_TEMPLATE['schema']['service_offers'];
	}
);

$service_def          = include FRL_TEST_PLUGIN_DIR . 'public/schema/definitions/Service.php';
$service_placeholders = array(
	'{{post_permalink}}'              => 'https://pbservices.ge/services/individual-entrepreneur-georgia/',
	'{{post_title}}'                  => 'Individual Entrepreneur Registration',
	'{{post_excerpt}}'                => 'Remote IE registration.',
	'{{schema_org_url}}'              => 'https://pbservices.ge/',
	'{{schema_org_name}}'             => 'PB Services Georgia',
	'{{schema_org_streetaddress}}'    => 'Paliashvili 26',
	'{{schema_org_addresscountry}}'   => 'GE',
	'{{schema_org_telephone}}'        => '+995 599 65 44 54',
	'{{schema_service_audiencetype}}' => 'Founders',
);

$service = frl_schema_generator_build( 201, $service_def, $service_placeholders );
$offers  = $service['hasOfferCatalog']['itemListElement'] ?? array();
frl_test_same( 2, count( $offers ), 'Service.php emits both offers' );

// Row 0: price-eur=240 drives EUR (first/default) and GEL (730, ignoring stale manual 999).
frl_test_same( 2, count( $offers[0]['priceSpecification'] ), 'Row 0 emits EUR and GEL PriceSpecifications' );
frl_test_same( 240, $offers[0]['priceSpecification'][0]['minPrice'], 'Row 0 first currency is EUR matching price-eur' );
frl_test_same( 'EUR', $offers[0]['priceSpecification'][0]['priceCurrency'], 'Row 0 first currency code is EUR' );
frl_test_same( 730, $offers[0]['priceSpecification'][1]['minPrice'], 'Row 0 GEL derived from price-eur (730, not stale 999)' );
frl_test_same( 'GEL', $offers[0]['priceSpecification'][1]['priceCurrency'], 'Row 0 second currency code is GEL' );

// Row 1: empty price-eur falls back to manual GEL 230.
frl_test_same( 'PriceSpecification', $offers[1]['priceSpecification']['@type'], 'Row 1 emits single GEL PriceSpecification via fallback' );
frl_test_same( 230, $offers[1]['priceSpecification']['minPrice'], 'Row 1 falls back to manual GEL 230' );

// 6. Cache invalidation on rate change: both [frl_repeater] and Frl_Schema_Orchestrator::get_toggle_hash() bust automatically.
require_once FRL_TEST_PLUGIN_DIR . 'public/schema/class-context.php';
require_once FRL_TEST_PLUGIN_DIR . 'public/schema/class-schema-orchestrator.php';

$get_hash = new ReflectionMethod( 'Frl_Schema_Orchestrator', 'get_toggle_hash' );
$get_hash->setAccessible( true );
$orch_before        = new Frl_Schema_Orchestrator();
$toggle_hash_before = $get_hash->invoke( $orch_before );

// Simulate next-day NBG rate update: EUR 3.05 -> 3.20 (240 * 3.20 = 768 -> nearest 5 = 770).
$GLOBALS['frl_test_http_reply'] = array(
	'code' => 200,
	'body' => wp_json_encode(
		array(
			array(
				'date'       => '2026-12-17',
				'currencies' => array(
					array(
						'code'     => 'EUR',
						'quantity' => 1,
						'rate'     => 3.20,
					),
				),
			),
		)
	),
);
frl_test_same( true, frl_currency_refresh_rates(), 'Second NBG refresh updates EUR rate to 3.20' );

// Shortcode cache must miss without flushing cache manually.
$sc_gel_after = frl_shortcode_repeater(
	array(
		'field'    => 'service-prices_price-options',
		'index'    => '0',
		'subfield' => 'price-eur',
		'from'     => 'EUR',
		'to'       => 'GEL',
		'round'    => '5',
	)
);
frl_test_same( '770', $sc_gel_after, '[frl_repeater] cache auto-busts on rate change (730 -> 770)' );

// Orchestrator toggle hash must change so postdata schema cache auto-invalidates.
$orch_after        = new Frl_Schema_Orchestrator();
$toggle_hash_after = $get_hash->invoke( $orch_after );
frl_test_same( true, $toggle_hash_before !== $toggle_hash_after, 'Frl_Schema_Orchestrator toggle hash changes on rate update' );

frl_test_done();
