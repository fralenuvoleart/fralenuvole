<?php
/**
 * Invariant: [frl_year] and frl_* shortcodes render across all TSF title, description,
 * auto-excerpt, and social (OG/Twitter) render paths without executing non-frl shortcodes.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/wp-stub.php';

$GLOBALS['shortcode_tags'] = array();

if ( ! function_exists( 'add_shortcode' ) ) {
	function add_shortcode( $tag, $callback ) {
		$GLOBALS['shortcode_tags'][ $tag ] = $callback;
	}
}

if ( ! function_exists( 'get_shortcode_regex' ) ) {
	function get_shortcode_regex( $tagnames = null ) {
		if ( empty( $tagnames ) ) {
			$tagnames = array_keys( $GLOBALS['shortcode_tags'] );
		}
		$tagregexp = implode( '|', array_map( 'preg_quote', $tagnames ) );
		return '\\[(\\[?)(' . $tagregexp . ')(?![\\w-])([^\\]\\/]*(?:\\/(?!\\])[^\\]\\/]*)*?)(?:(\\/)\\]|\\](?:([^\\[]*+(?:\\[(?!\\/\\2\\])[^\\[]*+)*+)\\[\\/\\2\\])?)(\\]?)';
	}
}

if ( ! function_exists( 'do_shortcode_tag' ) ) {
	function do_shortcode_tag( $m ) {
		if ( '[' === $m[1] && ']' === $m[6] ) {
			return substr( $m[0], 1, -1 );
		}
		$tag     = $m[2];
		$content = isset( $m[5] ) ? $m[5] : null;
		return $m[1] . call_user_func( $GLOBALS['shortcode_tags'][ $tag ], array(), $content, $tag ) . $m[6];
	}
}

if ( ! function_exists( 'apply_shortcodes' ) ) {
	function apply_shortcodes( $content ) {
		if ( ! is_string( $content ) || ! str_contains( $content, '[' ) || empty( $GLOBALS['shortcode_tags'] ) ) {
			return $content;
		}
		$pattern = get_shortcode_regex();
		return preg_replace_callback( "/$pattern/", 'do_shortcode_tag', $content );
	}
}

if ( ! function_exists( 'strip_shortcodes' ) ) {
	function strip_shortcodes( $content ) {
		if ( ! is_string( $content ) || ! str_contains( $content, '[' ) || empty( $GLOBALS['shortcode_tags'] ) ) {
			return $content;
		}
		$pattern = get_shortcode_regex();
		return preg_replace( "/$pattern/", '', $content );
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}

require dirname( __DIR__, 2 ) . '/public/shortcodes.php';

frl_shortcodes_init();

$year = current_time( 'Y' );

// 1. All TSF title, description, auto-excerpt, and social render hooks are registered.
$expected_hooks = array(
	'get_the_excerpt',
	'the_seo_framework_title_from_custom_field',
	'the_seo_framework_title_from_generation',
	'the_seo_framework_custom_field_description',
	'the_seo_framework_allow_excerpt_shortcode_tags',
	'the_seo_framework_description_excerpt',
	'the_seo_framework_generated_description',
	'the_seo_framework_meta_render_data',
);
foreach ( $expected_hooks as $hook ) {
	frl_test_ok( ! empty( $GLOBALS['frl_test']['actions'][ $hook ] ), "TSF hook registered: {$hook}" );
}

// 2. Custom title and custom description filters expand [frl_year].
frl_test_same(
	"Best Guide {$year}",
	apply_filters( 'the_seo_framework_title_from_custom_field', 'Best Guide [frl_year]' ),
	'custom TSF title expands [frl_year]'
);
frl_test_same(
	"Updated for {$year}.",
	apply_filters( 'the_seo_framework_custom_field_description', 'Updated for [frl_year].' ),
	'custom TSF description expands [frl_year]'
);
frl_test_same(
	"A complete {$year} guide.",
	apply_filters( 'get_the_excerpt', 'A complete [frl_year] guide.' ),
	'get_the_excerpt expands [frl_year] for schema and templates'
);

// 3. Auto-generated description excerpt expands frl_* shortcodes and strips non-frl shortcodes without executing them.
$thirdparty_called = false;
add_shortcode(
	'ws_form',
	function () use ( &$thirdparty_called ) {
		$thirdparty_called = true;
		return '<form>SHOULD NOT RENDER</form>';
	}
);
add_shortcode(
	'frl_html_probe',
	function () {
		return '<span>Plain</span>';
	}
);

$auto_excerpt = apply_filters(
	'the_seo_framework_description_excerpt',
	'[ws_form id="1"]Tax rates in [frl_year] ([frl_html_probe])'
);
frl_test_same( "Tax rates in {$year} (Plain)", $auto_excerpt, 'auto-excerpt expands frl_* shortcodes, strips HTML, and strips non-frl shortcodes' );
frl_test_same( false, $thirdparty_called, 'non-frl shortcode callback is never executed in auto-excerpt' );

// 4. TSF render data filter expands [frl_year] in description, OG, and Twitter tags only.
$render_data = array(
	'description'         => array(
		'attributes' => array(
			'name'    => 'description',
			'content' => 'Desc [frl_year]',
		),
	),
	'og:title'            => array(
		'attributes' => array(
			'property' => 'og:title',
			'content'  => 'OG Title [frl_year]',
		),
	),
	'og:description'      => array(
		'attributes' => array(
			'property' => 'og:description',
			'content'  => 'OG Desc [frl_year]',
		),
	),
	'twitter:title'       => array(
		'attributes' => array(
			'name'    => 'twitter:title',
			'content' => 'TW Title [frl_year]',
		),
	),
	'twitter:description' => array(
		'attributes' => array(
			'name'    => 'twitter:description',
			'content' => 'TW Desc [frl_year]',
		),
	),
	'canonical'           => array(
		'attributes' => array(
			'rel'  => 'canonical',
			'href' => 'https://example.com/[frl_year]/',
		),
	),
);
$filtered    = apply_filters( 'the_seo_framework_meta_render_data', $render_data );

frl_test_same( "Desc {$year}", $filtered['description']['attributes']['content'], 'render data expands description' );
frl_test_same( "OG Title {$year}", $filtered['og:title']['attributes']['content'], 'render data expands og:title' );
frl_test_same( "OG Desc {$year}", $filtered['og:description']['attributes']['content'], 'render data expands og:description' );
frl_test_same( "TW Title {$year}", $filtered['twitter:title']['attributes']['content'], 'render data expands twitter:title' );
frl_test_same( "TW Desc {$year}", $filtered['twitter:description']['attributes']['content'], 'render data expands twitter:description' );
frl_test_same( 'https://example.com/[frl_year]/', $filtered['canonical']['attributes']['href'], 'render data leaves unrelated canonical tag untouched' );

frl_test_done();
