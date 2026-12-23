<?php
/**
 * Invariant: Translator, Polylang adapter, ACF calculated options, and
 * third-party integration guards (Kinsta non-public taxonomy purge guard,
 * Autoptimize filter deduplication).
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/wp-stub.php';

// --- Third-party Kinsta term-purge guard ---
if ( ! defined( 'FRL_DIR_PATH' ) ) {
	define( 'FRL_DIR_PATH', FRL_TEST_PLUGIN_DIR );
}
if ( ! defined( 'FRL_THEMEKIT_STYLE_PRIORITY' ) ) {
	define(
		'FRL_THEMEKIT_STYLE_PRIORITY',
		array(
			'modules' => 20,
		)
	);
}

require_once FRL_TEST_PLUGIN_DIR . 'modules/thirdparty/thirdparty.php';

/**
 * Minimal Kinsta Cache_Purge double counting full purge calls.
 */
class Frl_Test_Kinsta_Cache_Purge {
	public int $full_purges = 0;

	public function purge_complete_caches(): void {
		++$this->full_purges;
	}
}

$purge                   = new Frl_Test_Kinsta_Cache_Purge();
$GLOBALS['kinsta_cache'] = (object) array(
	'kinsta_cache_purge' => $purge,
);

$GLOBALS['frl_test']['taxonomies'] = array(
	'post_translations' => (object) array(
		'name'   => 'post_translations',
		'public' => false,
	),
	'term_translations' => (object) array(
		'name'   => 'term_translations',
		'public' => false,
	),
	'language'          => (object) array(
		'name'   => 'language',
		'public' => false,
	),
	'category'          => (object) array(
		'name'   => 'category',
		'public' => true,
	),
);

// Simulate Kinsta registering its unconditional term hooks at init/5.
add_action( 'edited_term', array( $purge, 'purge_complete_caches' ), 10 );
add_action( 'delete_term', array( $purge, 'purge_complete_caches' ), 10 );

// Run init so our guard (init/20) swaps the callbacks.
do_action( 'init' );

// 1. Non-public taxonomies and unknown taxonomies must NOT trigger full purges.
do_action( 'edited_term', 101, 101, 'post_translations' );
do_action( 'delete_term', 102, 102, 'post_translations' );
do_action( 'edited_term', 103, 103, 'term_translations' );
do_action( 'edited_term', 104, 104, 'language' );
do_action( 'edited_term', 105, 105, 'nonexistent_tax' );
frl_test_same( 0, $purge->full_purges, 'Non-public and unknown taxonomy edits must not trigger full Kinsta purges' );

// 2. Public taxonomies MUST still trigger full purges.
do_action( 'edited_term', 32, 32, 'category' );
frl_test_same( 1, $purge->full_purges, 'Public category edit must still trigger full Kinsta purge' );

do_action( 'delete_term', 32, 32, 'category' );
frl_test_same( 2, $purge->full_purges, 'Public category delete must still trigger full Kinsta purge' );

// 3. Missing $kinsta_cache global is a safe no-op.
unset( $GLOBALS['kinsta_cache'] );
frl_thirdparty_guard_kinsta_term_purges();
frl_thirdparty_kinsta_purge_public_term_only( 32, 32, 'category' );
frl_test_same( 2, $purge->full_purges, 'Missing kinsta_cache global must be a safe no-op' );

// --- Translator & Polylang adapter contracts ---
// 15. CORE__TRANSLATOR-1: frl_translator_filter_get_terms() passes scalar counts through without TypeError.
require_once FRL_TEST_PLUGIN_DIR . 'core/translator/field-translator.php';
frl_test_same( '7', frl_translator_filter_get_terms( '7', array( 'category' ), array( 'fields' => 'count' ) ), 'CORE__TRANSLATOR-1: scalar term count passes through unchanged' );

// 23. SLICE3-1: Frl_Polylang_Adapter::get_object_id() honors $fallback = false.
if ( ! function_exists( 'icl_object_id' ) ) {
	function icl_object_id( $id, $type, $return_original, $lang ) {
		return $return_original ? $id : null;
	}
}
require_once FRL_TEST_PLUGIN_DIR . 'core/translator/adapters/interface.php';
require_once FRL_TEST_PLUGIN_DIR . 'core/translator/adapters/polylang.php';
$pll_adapter = new Frl_Polylang_Adapter();
frl_test_same( 0, $pll_adapter->get_object_id( 42, 'category', false, 'ru' ), 'SLICE3-1: get_object_id() returns 0 when $fallback is false and translation missing' );
frl_test_same( 42, $pll_adapter->get_object_id( 42, 'category', true, 'ru' ), 'SLICE3-1: get_object_id() returns original ID when $fallback is true' );

// 26. H6 + explicit $language cache scoping + rewriter path language extraction.
frl_test_same(
	'',
	$pll_adapter->get_current_language(),
	'H6: Frl_Polylang_Adapter::get_current_language() returns empty string when Polylang has not resolved language'
);
$ts_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'core/translator/class-translation-service.php' );
frl_test_ok(
	str_contains( $ts_src, "did_action( 'pll_language_defined' )" ),
	'H6: Frl_Translation_Service::get_language() only memoizes after pll_language_defined'
);

$ts_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'core/translator/class-translation-service.php' );
frl_test_ok(
	str_contains( $ts_src, "array( 'identity' => true )" ),
	'M10: get_translation_block() caches compact identity marker for untranslated blocks'
);

$ft_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'core/translator/field-translator.php' );
frl_test_ok(
	str_contains( $ft_src, 'frl_get_post_cache_version( $object_id )' ) &&
	str_contains( $ft_src, "'post' !== \$meta_type && \$is_cache_miss" ),
	'M5: translated post meta keys use _frl_post_version and skip shutdown tracking queue'
);

// --- ACF calculated options & template fallback ---
// 25. SLICE5-1 & SLICE5-2: ACF calculated options resolve unseeded registered fields and raw meta fallbacks.
if ( ! function_exists( 'add_shortcode' ) ) {
	function add_shortcode( $tag, $callback ) {}
}
$GLOBALS['frl_test_acf_registered'] = array( 'config_query_tax_focus' => array( 'key' => 'field_calc_1' ) );
$GLOBALS['frl_test_acf_objects']    = array();
$GLOBALS['frl_test_acf_values']     = array(
	'option|src_a'    => '10',
	'42|raw_post_tax' => '15',
);
$GLOBALS['frl_test_acf_updates']    = array();
if ( ! function_exists( 'acf_maybe_get_field' ) ) {
	function acf_maybe_get_field( $selector, $post_id = false, $strict = true ) {
		if ( ! $strict && isset( $GLOBALS['frl_test_acf_registered'][ $selector ] ) ) {
			return $GLOBALS['frl_test_acf_registered'][ $selector ];
		}
		return $GLOBALS['frl_test_acf_objects'][ $post_id . '|' . $selector ] ?? false;
	}
}
if ( ! function_exists( 'get_field_object' ) ) {
	function get_field_object( $selector, $post_id = false, $format = true ) {
		return $GLOBALS['frl_test_acf_objects'][ $post_id . '|' . $selector ] ?? false;
	}
}
if ( ! function_exists( 'get_field' ) ) {
	function get_field( $selector, $post_id = false, $format = true ) {
		return $GLOBALS['frl_test_acf_values'][ $post_id . '|' . $selector ] ?? false;
	}
}
if ( ! function_exists( 'update_field' ) ) {
	function update_field( $selector, $value, $post_id = false ) {
		$GLOBALS['frl_test_acf_updates'][ $post_id . '|' . $selector ] = $value;
		return true;
	}
}
require_once FRL_TEST_PLUGIN_DIR . 'modules/acf/acf.php';
frl_acf_process_calc_options(
	array(
		'config_query_tax_focus' => array(
			'template' => 'val={src_a}',
		),
		'unregistered_target'    => array(
			'template' => 'val={src_a}',
		),
	)
);
frl_test_same(
	'val=10',
	$GLOBALS['frl_test_acf_updates']['option|config_query_tax_focus'] ?? null,
	'SLICE5-1: unseeded registered ACF option field is updated via acf_maybe_get_field(..., false)'
);
frl_test_ok(
	! isset( $GLOBALS['frl_test_acf_updates']['option|unregistered_target'] ),
	'SLICE5-1: genuinely missing target field is still skipped'
);
frl_test_same(
	'?tax=15',
	frl_acf_render_template( '?tax={raw_post_tax}', 'post', 42 ),
	'SLICE5-2: frl_acf_render_template() falls back to get_field() when get_field_object() returns false'
);

// Dead cache LOCK_TTL, daily cleanup, and duplicate Autoptimize filter stay removed.
$cm_l1_src        = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'core/cache/class-cache-manager.php' );
$lifecycle_l1_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/plugin-lifecycle.php' );
$tp_l1_src        = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'modules/thirdparty/thirdparty.php' );
frl_test_ok(
	! str_contains( $cm_l1_src, 'FRL_CACHE_LOCK_TTL' ) &&
	! str_contains( $lifecycle_l1_src, 'frl_daily_cache_cleanup' ) &&
	1 === substr_count( $tp_l1_src, 'autoptimize_filter_css_fixurl_newurl' ),
	'L1: dead LOCK_TTL, frl_daily_cache_cleanup, and duplicate Autoptimize filter removed'
);

// --- ACPT untranslated option meta sanitizer ---
$acpt_service_type_key            = 'service-settings_service-type';
$acpt_service_type_hook           = 'sanitize_post_meta_' . $acpt_service_type_key;
$GLOBALS['frl_test']['languages'] = array( 'en', 'ru', 'ar' );
$GLOBALS['frl_test']['logs']      = array();
$GLOBALS['frl_test_acpt_calls']   = 0;

// Safe pass-through before ACPT / Polylang helpers exist.
frl_test_same(
	'Компания',
	apply_filters( $acpt_service_type_hook, 'Компания', $acpt_service_type_key, 'post' ),
	'ACPT option sanitizer returns value untouched when ACPT/Polylang functions are absent'
);

$GLOBALS['frl_test_pll_translations'] = array(
	'ru' => array(
		'Company'    => 'Компания',
		'Accounting' => 'Бухгалтерия',
	),
	'ar' => array(
		'Company' => 'شركة',
	),
);

if ( ! function_exists( 'pll_translate_string' ) ) {
	function pll_translate_string( $text, $lang ) {
		return $GLOBALS['frl_test_pll_translations'][ $lang ][ $text ] ?? $text;
	}
}
if ( ! function_exists( 'acpt_get_field_options' ) ) {
	function acpt_get_field_options( string $box_name, string $field_name ): array {
		++$GLOBALS['frl_test_acpt_calls'];
		if ( 'service-settings' !== $box_name || 'service-type' !== $field_name ) {
			return array();
		}
		return array(
			array( 'value' => 'Company' ),
			array( 'value' => 'Accounting' ),
			array( 'value' => 'Tax' ),
		);
	}
}

frl_test_same( 'Company', apply_filters( $acpt_service_type_hook, 'Компания', $acpt_service_type_key, 'post' ), 'ACPT sanitizer maps RU value back to English' );
frl_test_same( 'Company', apply_filters( $acpt_service_type_hook, 'شركة', $acpt_service_type_key, 'post' ), 'ACPT sanitizer maps AR value back to English' );
frl_test_same( 'Accounting', apply_filters( $acpt_service_type_hook, 'Accounting', $acpt_service_type_key, 'post' ), 'ACPT sanitizer leaves English value unchanged' );
frl_test_same( '', apply_filters( $acpt_service_type_hook, '', $acpt_service_type_key, 'post' ), 'ACPT sanitizer leaves empty string unchanged' );
frl_test_same( 0, count( $GLOBALS['frl_test']['logs'] ), 'ACPT sanitizer does not log on valid or translated values' );
frl_test_same( 1, $GLOBALS['frl_test_acpt_calls'], 'ACPT sanitizer caches field options per meta key' );
frl_test_same( 'Unknown', apply_filters( $acpt_service_type_hook, 'Unknown', $acpt_service_type_key, 'post' ), 'ACPT sanitizer leaves unknown value unchanged' );
frl_test_same( 1, count( $GLOBALS['frl_test']['logs'] ), 'ACPT sanitizer logs unknown value via frl_log' );

frl_test_done();
