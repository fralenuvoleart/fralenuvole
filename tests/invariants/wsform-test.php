<?php
/**
 * Invariant: frl_wsf_translate_fields translates international phone validation
 * labels on visible tel fields (with or without frl-translate CSS class), leaves
 * intentionally blank labels empty, and skips hidden or non-tel fields.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/wp-stub.php';

if ( ! defined( 'FRL_DIR_PATH' ) ) {
	define( 'FRL_DIR_PATH', FRL_TEST_PLUGIN_DIR );
}
if ( ! defined( 'FRL_TRANSLATOR_SOURCE_LANG' ) ) {
	define( 'FRL_TRANSLATOR_SOURCE_LANG', 'en' );
}
if ( ! defined( 'FRL_TRANSLATOR_DELIMITER_TEXT' ) ) {
	define(
		'FRL_TRANSLATOR_DELIMITER_TEXT',
		array(
			'start' => '{{',
			'end'   => '}}',
		)
	);
}
if ( ! defined( 'FRL_TRANSLATOR_DELIMITER_LINK' ) ) {
	define(
		'FRL_TRANSLATOR_DELIMITER_LINK',
		array(
			'start' => '##',
			'end'   => '##',
		)
	);
}

$GLOBALS['frl_wsf_translation_calls'] = array();

if ( ! function_exists( 'frl_get_translation' ) ) {
	function frl_get_translation( string $str, ?string $lang = null ): string {
		$GLOBALS['frl_wsf_translation_calls'][] = $str;
		return 'RU:' . $str;
	}
}

if ( ! function_exists( 'wsf_form_get_fields' ) ) {
	function wsf_form_get_fields( $form ) {
		return is_object( $form ) && isset( $form->test_fields ) ? $form->test_fields : array();
	}
}

if ( ! function_exists( 'wsf_field_get_object' ) ) {
	function wsf_field_get_object( $form, $field_id ) {
		if ( ! is_object( $form ) || ! isset( $form->test_fields ) ) {
			return null;
		}
		foreach ( $form->test_fields as $field ) {
			if ( is_object( $field ) && isset( $field->id ) && (int) $field->id === (int) $field_id ) {
				return $field;
			}
		}
		return null;
	}
}

require_once FRL_TEST_PLUGIN_DIR . 'modules/wsform/wsform.php';

// 1. Visible tel field without frl-translate class translates all four populated labels.
$tel_visible = (object) array(
	'id'    => 227,
	'type'  => 'tel',
	'label' => 'Your phone',
	'meta'  => (object) array(
		'hidden'                            => '',
		'class_field'                       => '',
		'intl_tel_input_label_number'       => 'Invalid number',
		'intl_tel_input_label_country_code' => 'Invalid country code',
		'intl_tel_input_label_short'        => 'Too short',
		'intl_tel_input_label_long'         => 'Too long',
	),
);

// 2. Visible tel field with a deliberately blank label keeps it blank.
$tel_partial = (object) array(
	'id'    => 228,
	'type'  => 'tel',
	'label' => 'Backup phone',
	'meta'  => (object) array(
		'hidden'                            => '',
		'intl_tel_input_label_number'       => '',
		'intl_tel_input_label_country_code' => 'Invalid country code',
	),
);

// 3. Hidden tel field and non-tel field must not translate phone validation keys.
$tel_hidden = (object) array(
	'id'    => 229,
	'type'  => 'tel',
	'label' => 'Hidden phone',
	'meta'  => (object) array(
		'hidden'                      => 'on',
		'intl_tel_input_label_number' => 'Invalid number',
	),
);

$text_field = (object) array(
	'id'    => 230,
	'type'  => 'text',
	'label' => 'Your name',
	'meta'  => (object) array(
		'hidden'                      => '',
		'intl_tel_input_label_number' => 'Invalid number',
	),
);

$form = (object) array(
	'test_fields' => array( $tel_visible, $tel_partial, $tel_hidden, $text_field ),
);

frl_wsf_translate_fields( $form, false );

frl_test_same( 'RU:Your phone', $tel_visible->label, 'visible tel field label translated' );
frl_test_same( 'RU:Invalid number', $tel_visible->meta->intl_tel_input_label_number, 'tel Invalid number translated without frl-translate class' );
frl_test_same( 'RU:Invalid country code', $tel_visible->meta->intl_tel_input_label_country_code, 'tel Invalid country code translated' );
frl_test_same( 'RU:Too short', $tel_visible->meta->intl_tel_input_label_short, 'tel Too short translated' );
frl_test_same( 'RU:Too long', $tel_visible->meta->intl_tel_input_label_long, 'tel Too long translated' );

frl_test_same( '', $tel_partial->meta->intl_tel_input_label_number, 'blank tel validation label stays empty' );
frl_test_ok( ! in_array( '', $GLOBALS['frl_wsf_translation_calls'], true ), 'empty string never passed to frl_get_translation' );
frl_test_same( 'RU:Invalid country code', $tel_partial->meta->intl_tel_input_label_country_code, 'non-empty sibling tel label still translated' );

frl_test_same( 'Invalid number', $tel_hidden->meta->intl_tel_input_label_number, 'hidden tel field validation label untouched' );
frl_test_same( 'Invalid number', $text_field->meta->intl_tel_input_label_number, 'non-tel field intl_tel_input_label_number untouched' );

// 4. intl-tel-input 19.2.19 separateDialCode patch handles deferred loads and RTL dial code CSS.
$GLOBALS['frl_wsf_enqueued_scripts'] = array();
$GLOBALS['frl_wsf_inline_scripts']   = array();

if ( ! function_exists( 'wp_script_is' ) ) {
	function wp_script_is( $handle, $status = 'enqueued' ) {
		return 'enqueued' === $status && in_array( $handle, $GLOBALS['frl_wsf_enqueued_scripts'], true );
	}
}

if ( ! function_exists( 'wp_add_inline_script' ) ) {
	function wp_add_inline_script( $handle, $data, $position = 'after' ) {
		$GLOBALS['frl_wsf_inline_scripts'][] = array(
			'handle'   => $handle,
			'data'     => $data,
			'position' => $position,
		);
		return true;
	}
}

$footer_callbacks = $GLOBALS['frl_test']['actions']['wp_print_footer_scripts'][1] ?? array();
frl_test_same( 1, count( $footer_callbacks ), 'wsform registers wp_print_footer_scripts priority-1 callback' );
$iti_callback = $footer_callbacks[0][0];

// Not enqueued: no inline script and no RTL CSS output.
ob_start();
$iti_callback();
$output_not_enqueued = ob_get_clean();
frl_test_same( 0, count( $GLOBALS['frl_wsf_inline_scripts'] ), 'no inline script added when intl-tel-input is not enqueued' );
frl_test_same( '', $output_not_enqueued, 'no RTL style printed when intl-tel-input is not enqueued' );

// Enqueued: inline script hooks load + DOMContentLoaded and prints RTL isolate CSS.
$GLOBALS['frl_wsf_enqueued_scripts'] = array( 'ws-form-external-intl-tel-input' );
ob_start();
$iti_callback();
$output_enqueued = ob_get_clean();

frl_test_same( 1, count( $GLOBALS['frl_wsf_inline_scripts'] ), 'inline script added when intl-tel-input is enqueued' );
$inline = $GLOBALS['frl_wsf_inline_scripts'][0];
frl_test_same( 'ws-form-external-intl-tel-input', $inline['handle'], 'inline script targets ws-form-external-intl-tel-input' );
frl_test_same( 'after', $inline['position'], 'inline script position is after' );
frl_test_ok( false !== strpos( $inline['data'], 'showSelectedDialCode' ), 'inline script maps separateDialCode to showSelectedDialCode' );
frl_test_ok( false !== strpos( $inline['data'], 'addEventListener("load",p)' ), 'inline script re-runs on deferred script load event' );
frl_test_ok( false !== strpos( $inline['data'], 'DOMContentLoaded' ), 'inline script falls back to DOMContentLoaded' );
frl_test_ok( false !== strpos( $output_enqueued, '[dir="rtl"] .iti__selected-dial-code' ), 'RTL CSS targets .iti__selected-dial-code' );
frl_test_ok( false !== strpos( $output_enqueued, 'direction:ltr;unicode-bidi:isolate;' ), 'RTL CSS isolates dial code as LTR' );

frl_test_done();
