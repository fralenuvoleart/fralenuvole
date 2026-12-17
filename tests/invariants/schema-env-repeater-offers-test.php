<?php
/**
 * Invariant: Schema repeater reading auto-detects ACPT and ACF/SCF formats via
 * frl_get_repeater_field(), Service OfferCatalog and HowTo read field mappings
 * from environment schema config (omitting empty stubs when unconfigured or
 * unpriced), and PBS environments inherit the schema mappings from template.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/wp-stub.php';

$GLOBALS['frl_test_meta']   = array();
$GLOBALS['frl_test_fields'] = array();
$GLOBALS['frl_test_titles'] = array();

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

if ( ! function_exists( 'get_field' ) ) {
	function get_field( $selector, $post_id = false, $format_value = true ) {
		unset( $format_value );
		return $GLOBALS['frl_test_fields'][ (int) $post_id ][ $selector ] ?? false;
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

if ( ! function_exists( 'site_url' ) ) {
	function site_url( $path = '' ) {
		return 'https://example.test' . $path;
	}
}

if ( ! function_exists( 'get_the_excerpt' ) ) {
	function get_the_excerpt( $post = 0 ) {
		unset( $post );
		return 'Service summary.';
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

if ( ! function_exists( 'frl_normalize_host' ) ) {
	function frl_normalize_host( string $host ): string {
		return strtolower( preg_replace( '/^www\./', '', $host ) );
	}
}

if ( ! class_exists( 'Frl_Environment_Manager' ) ) {
	class Frl_Environment_Manager {
		const CACHE_GROUP = 'environment';
	}
}

require_once FRL_TEST_PLUGIN_DIR . 'config/environment/config-environment.php';
require_once FRL_TEST_PLUGIN_DIR . 'core/environment/class-environment-config.php';
require_once FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions-schema.php';
require_once FRL_TEST_PLUGIN_DIR . 'public/schema/class-builder.php';

// 1. Environment config inheritance: PBS prod inherits schema config; default stays empty.
frl_test_same( array(), FRL_ENV_DEFAULT['schema']['service_offers'], 'FRL_ENV_DEFAULT service_offers is empty' );
frl_test_same( array(), FRL_ENV_DEFAULT['schema']['howto'], 'FRL_ENV_DEFAULT howto is empty' );

$merged_pbs = Frl_Environment_Config::merge_environment_configs(
	FRL_ENV_DEFAULT,
	FRL_ENV_DEFAULT_PRODUCTION,
	FRL_ENV_PBS_PRODUCTION,
	FRL_ENV_PBS_TEMPLATE
);
frl_test_same( 'service-prices_price-options', $merged_pbs['schema']['service_offers']['repeater'], 'PBS prod inherits service_offers repeater' );
frl_test_same( 'service-howtos_howto', $merged_pbs['schema']['howto']['repeater'], 'PBS prod inherits howto repeater' );

// 2. Auto-detect ACPT columnar repeater without passing source=acpt.
$GLOBALS['frl_test_titles'][101] = 'Individual Entrepreneur Registration';
$GLOBALS['frl_test_meta'][101]   = array(
	'service-prices_price-options' => array(
		'tab-title'          => array(
			array(
				'original_name' => 'tab-title',
				'type'          => 'Text',
				'value'         => 'IE + Bank Account (Remotely)',
			),
			array(
				'original_name' => 'tab-title',
				'type'          => 'Text',
				'value'         => 'IE In-person (Tab)',
			),
			array(
				'original_name' => 'tab-title',
				'type'          => 'Text',
				'value'         => 'Unpriced Draft',
			),
		),
		'option-title'       => array(
			array(
				'original_name' => 'option-title',
				'type'          => 'Text',
				'value'         => 'Individual Entrepreneur + Bank account Registration',
			),
			array(
				'original_name' => 'option-title',
				'type'          => 'Text',
				'value'         => '',
			),
			array(
				'original_name' => 'option-title',
				'type'          => 'Text',
				'value'         => 'Unpriced Draft',
			),
		),
		'option-description' => array(
			array(
				'original_name' => 'option-description',
				'type'          => 'Text',
				'value'         => '<b>Remote</b> registration via POA.',
			),
			array(
				'original_name' => 'option-description',
				'type'          => 'Text',
				'value'         => '',
			),
			array(
				'original_name' => 'option-description',
				'type'          => 'Text',
				'value'         => 'No price yet',
			),
		),
		'price'              => array(
			array(
				'original_name' => 'price',
				'type'          => 'Text',
				'value'         => '750',
			),
			array(
				'original_name' => 'price',
				'type'          => 'Text',
				'value'         => '230',
			),
			array(
				'original_name' => 'price',
				'type'          => 'Text',
				'value'         => '',
			),
		),
		'price-eur'          => array(
			array(
				'original_name' => 'price-eur',
				'type'          => 'Text',
				'value'         => '250.50',
			),
			array(
				'original_name' => 'price-eur',
				'type'          => 'Text',
				'value'         => '',
			),
			array(
				'original_name' => 'price-eur',
				'type'          => 'Text',
				'value'         => '',
			),
		),
	),
);

$acpt_rows = frl_schema_get_repeater_rows(
	101,
	'service-prices_price-options',
	'',
	array(
		'label' => 'tab-title',
		'gel'   => 'price',
	)
);
frl_test_same( 3, count( $acpt_rows ), 'ACPT rows auto-detected and non-empty rows mapped' );
frl_test_same( 'IE + Bank Account (Remotely)', $acpt_rows[0]['label'], 'ACPT first row label unwrapped' );
frl_test_same( '750', $acpt_rows[0]['gel'], 'ACPT first row price unwrapped' );

// 3. Auto-detect ACF/SCF row-indexed repeater via get_field fallback.
$GLOBALS['frl_test_meta'][102]   = array( 'acf_packages' => 2 );
$GLOBALS['frl_test_fields'][102] = array(
	'acf_packages' => array(
		array(
			'pkg_name'  => 'Starter',
			'pkg_price' => '1,200',
		),
		array(
			'pkg_name'  => 'Enterprise',
			'pkg_price' => '3000',
		),
	),
);

$acf_rows = frl_schema_get_repeater_rows(
	102,
	'acf_packages',
	'',
	array(
		'name'  => 'pkg_name',
		'price' => 'pkg_price',
	)
);
frl_test_same( 2, count( $acf_rows ), 'ACF rows auto-detected via get_field' );
frl_test_same( 'Starter', $acf_rows[0]['name'], 'ACF first row name read' );
frl_test_same( '3000', $acf_rows[1]['price'], 'ACF second row price read' );

// 3b. Plain columnar array and row-indexed post-meta array auto-detected cleanly.
$GLOBALS['frl_test_meta'][105] = array(
	'plain_col' => array(
		'title' => array( 'Alpha', 'Beta' ),
		'cost'  => array( '100', '200' ),
	),
	'row_list'  => array(
		array(
			'title' => 'Gamma',
			'cost'  => '300',
		),
	),
);

$plain_col_rows = frl_schema_get_repeater_rows(
	105,
	'plain_col',
	'',
	array(
		'name'  => 'title',
		'price' => 'cost',
	)
);
frl_test_same( 2, count( $plain_col_rows ), 'Plain columnar array auto-transposed' );
frl_test_same( 'Beta', $plain_col_rows[1]['name'], 'Plain columnar row 2 name mapped' );

$row_list_rows = frl_schema_get_repeater_rows(
	105,
	'row_list',
	'',
	array(
		'name'  => 'title',
		'price' => 'cost',
	)
);
frl_test_same( 1, count( $row_list_rows ), 'Row-indexed post-meta array preserved' );
frl_test_same( 'Gamma', $row_list_rows[0]['name'], 'Row-indexed row 1 name mapped' );

// 4. Service.php end-to-end: omits hasOfferCatalog when unconfigured, populates when configured.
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

$service_unconfigured = frl_schema_generator_build( 101, $service_def, $service_placeholders );
frl_test_same( true, is_array( $service_unconfigured ), 'Service.php builds when unconfigured' );
frl_test_same( true, ! isset( $service_unconfigured['hasOfferCatalog'] ), 'Service.php omits hasOfferCatalog when unconfigured' );

// 5. Service.php end-to-end with PBS config: GEL+EUR and GEL-only offers, fallback name, skips unpriced rows.
$GLOBALS['frl_test_offers_cfg'] = FRL_ENV_PBS_TEMPLATE['schema']['service_offers'];
add_filter(
	'frl_schema_service_offers_config',
	function () {
		return $GLOBALS['frl_test_offers_cfg'];
	}
);

$service_built = frl_schema_generator_build( 101, $service_def, $service_placeholders );
frl_test_same( true, isset( $service_built['hasOfferCatalog'] ), 'Service.php includes hasOfferCatalog via @source dispatch' );
$catalog = $service_built['hasOfferCatalog'];
frl_test_same( true, is_array( $catalog ), 'Configured service_offers builds OfferCatalog' );
frl_test_same( 'OfferCatalog', $catalog['@type'], 'OfferCatalog @type set' );
frl_test_same( 'Individual Entrepreneur Registration', $catalog['name'], 'OfferCatalog name matches post title' );
frl_test_same( 2, count( $catalog['itemListElement'] ), 'Unpriced draft row skipped, 2 valid offers emitted' );

$offer0 = $catalog['itemListElement'][0];
frl_test_same( 'Individual Entrepreneur + Bank account Registration', $offer0['name'], 'Primary option-title used for offer 0' );
frl_test_same( 'Remote registration via POA.', $offer0['description'], 'HTML stripped from offer description' );
frl_test_same( 2, count( $offer0['priceSpecification'] ), 'Offer 0 has both EUR and GEL PriceSpecifications' );
frl_test_same( 250.5, $offer0['priceSpecification'][0]['minPrice'], 'Offer 0 EUR minPrice is numeric float' );
frl_test_same( 'EUR', $offer0['priceSpecification'][0]['priceCurrency'], 'Offer 0 EUR currency' );
frl_test_same( 750, $offer0['priceSpecification'][1]['minPrice'], 'Offer 0 GEL minPrice is numeric int' );
frl_test_same( 'GEL', $offer0['priceSpecification'][1]['priceCurrency'], 'Offer 0 GEL currency' );

$offer1 = $catalog['itemListElement'][1];
frl_test_same( 'IE In-person (Tab)', $offer1['name'], 'Fallback tab-title used when option-title is blank' );
frl_test_same( 'PriceSpecification', $offer1['priceSpecification']['@type'], 'Single currency emits single PriceSpecification object' );
frl_test_same( 230, $offer1['priceSpecification']['minPrice'], 'Offer 1 GEL minPrice is numeric int' );
frl_test_same( true, ! isset( $offer1['description'] ), 'Empty description omitted from offer 1' );

// Unpriced post omits hasOfferCatalog even when config is active.
$GLOBALS['frl_test_titles'][103] = 'Unpriced Advisory Service';
$service_unpriced                = frl_schema_generator_build( 103, $service_def, $service_placeholders );
frl_test_same( true, ! isset( $service_unpriced['hasOfferCatalog'] ), 'Service.php omits hasOfferCatalog on unpriced post' );

// 6. HowTo definition: unconfigured returns null; configured builds HowTo + HowToStep.
$GLOBALS['frl_test_titles'][104] = 'Register IE in Georgia';
$GLOBALS['frl_test_meta'][104]   = array(
	'service-howtos_title'       => 'How to register an IE',
	'service-howtos_description' => 'Step-by-step registration guide.',
	'service-howtos_time'        => 'P2D',
	'service-howtos_cost'        => '26 GEL',
	'service-howtos_howto'       => array(
		'title'  => array(
			array(
				'original_name' => 'title',
				'type'          => 'Text',
				'value'         => 'Prepare documents',
			),
			array(
				'original_name' => 'title',
				'type'          => 'Text',
				'value'         => 'Submit at Public Service Hall',
			),
		),
		'answer' => array(
			array(
				'original_name' => 'answer',
				'type'          => 'Text',
				'value'         => 'Passport and Georgian address.',
			),
			array(
				'original_name' => 'answer',
				'type'          => 'Text',
				'value'         => 'File application and pay state fee.',
			),
		),
	),
);

$howto_placeholders = array( '{{post_title}}' => 'Register IE in Georgia' );
$howto_def_empty    = include FRL_TEST_PLUGIN_DIR . 'public/schema/definitions/HowTo.php';
$howto_built_empty  = frl_schema_generator_build( 104, $howto_def_empty, $howto_placeholders );
frl_test_same( null, $howto_built_empty, 'HowTo skipped cleanly when howto env config is empty' );

add_filter(
	'frl_schema_howto_config',
	function () {
		return FRL_ENV_PBS_TEMPLATE['schema']['howto'];
	}
);

$howto_def   = include FRL_TEST_PLUGIN_DIR . 'public/schema/definitions/HowTo.php';
$howto_built = frl_schema_generator_build( 104, $howto_def, $howto_placeholders );
frl_test_same( true, is_array( $howto_built ), 'HowTo built when howto env config is provided' );
frl_test_same( 'How to register an IE', $howto_built['name'], 'HowTo name resolved from config' );
frl_test_same( 2, count( $howto_built['step'] ), 'HowTo builds 2 HowToStep items' );
frl_test_same( '1', $howto_built['step'][0]['position'], 'Step 1 position set' );
frl_test_same( 'Prepare documents', $howto_built['step'][0]['name'], 'Step 1 name resolved' );
frl_test_same( '2', $howto_built['step'][1]['position'], 'Step 2 position set' );
frl_test_same( 'File application and pay state fee.', $howto_built['step'][1]['text'], 'Step 2 text resolved' );

frl_test_done();
