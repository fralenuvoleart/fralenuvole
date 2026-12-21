<?php
/**
 * Invariant: Public frontend SEO & performance contracts — [frl_year] and frl_*
 * shortcode rendering across The SEO Framework paths and per-size .avif/.webp
 * featured-image preload fallback.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/wp-stub.php';

// --- TSF SEO shortcodes ---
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

// --- Featured-image preload per-size next-gen fallback ---
if ( ! defined( 'FRL_PRELOAD_IMAGE_EXT_CANDIDATES' ) ) {
	define( 'FRL_PRELOAD_IMAGE_EXT_CANDIDATES', array( '.avif', '.webp' ) );
}

if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( string $value ): string {
		return rtrim( $value, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'wp_get_attachment_metadata' ) ) {
	function wp_get_attachment_metadata( int $attachment_id ) {
		return $GLOBALS['frl_test']['attachment_metadata'][ $attachment_id ] ?? false;
	}
}

if ( ! function_exists( 'get_attached_file' ) ) {
	function get_attached_file( int $attachment_id ) {
		return $GLOBALS['frl_test']['attached_file'][ $attachment_id ] ?? false;
	}
}

if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir(): array {
		return $GLOBALS['frl_test']['upload_dir'];
	}
}

if ( ! function_exists( 'wp_get_attachment_image_src' ) ) {
	function wp_get_attachment_image_src( int $attachment_id, string $size = 'thumbnail' ) {
		return $GLOBALS['frl_test']['attachment_image_src'][ $attachment_id ][ $size ] ?? false;
	}
}

if ( ! function_exists( 'wp_get_attachment_url' ) ) {
	function wp_get_attachment_url( int $attachment_id ) {
		return $GLOBALS['frl_test']['attachment_url'][ $attachment_id ] ?? false;
	}
}

require_once FRL_TEST_PLUGIN_DIR . 'public/performance.php';

$tmp_root = sys_get_temp_dir() . '/frl-preload-test-' . getmypid() . '-' . mt_rand( 1000, 9999 );
$sub_dir  = $tmp_root . '/2026/12';
mkdir( $sub_dir, 0777, true );

$base_url = 'https://example.test/wp-content/uploads';

$GLOBALS['frl_test']['upload_dir'] = array(
	'basedir' => $tmp_root,
	'baseurl' => $base_url,
);

try {
	// 1. Mixed formats across sizes: full=.avif, 1536x=.webp, 768x & 420x=.jpg only.
	$mixed_files = array(
		'mixed.jpg',
		'mixed.jpg.avif',
		'mixed-1536x.jpg',
		'mixed-1536x.jpg.webp',
		'mixed-768x.jpg',
		'mixed-420x.jpg',
	);
	foreach ( $mixed_files as $filename ) {
		file_put_contents( $sub_dir . '/' . $filename, 'x' );
	}

	$GLOBALS['frl_test']['attachment_metadata'][101]  = array(
		'file'  => '2026/12/mixed.jpg',
		'width' => 1920,
		'sizes' => array(
			'1536x1536'    => array(
				'file'  => 'mixed-1536x.jpg',
				'width' => 1536,
			),
			'medium_large' => array(
				'file'  => 'mixed-768x.jpg',
				'width' => 768,
			),
			'medium'       => array(
				'file'  => 'mixed-420x.jpg',
				'width' => 420,
			),
		),
	);
	$GLOBALS['frl_test']['attached_file'][101]        = $sub_dir . '/mixed.jpg';
	$GLOBALS['frl_test']['attachment_url'][101]       = $base_url . '/2026/12/mixed.jpg';
	$GLOBALS['frl_test']['attachment_image_src'][101] = array(
		'full'      => array( $base_url . '/2026/12/mixed.jpg', 1920, 1080 ),
		'1536x1536' => array( $base_url . '/2026/12/mixed-1536x.jpg', 1536, 864 ),
		'medium'    => array( $base_url . '/2026/12/mixed-420x.jpg', 420, 236 ),
	);

	$srcset_mixed = frl_build_featured_image_srcset( 101, $tmp_root, $base_url );
	frl_test_same(
		"{$base_url}/2026/12/mixed-420x.jpg 420w, {$base_url}/2026/12/mixed-768x.jpg 768w, {$base_url}/2026/12/mixed-1536x.jpg.webp 1536w, {$base_url}/2026/12/mixed.jpg.avif 1920w",
		$srcset_mixed,
		'Mixed formats resolve per-size (.avif -> .webp -> original) without dropping any width'
	);

	// 2. Real-world EWWW pattern: full & 1536x have .webp; 420x/768x/1024x have .jpg only.
	$ewww_files = array(
		'ewww.jpg',
		'ewww.jpg.webp',
		'ewww-1536x.jpg',
		'ewww-1536x.jpg.webp',
		'ewww-1024x.jpg',
		'ewww-768x.jpg',
		'ewww-420x.jpg',
	);
	foreach ( $ewww_files as $filename ) {
		file_put_contents( $sub_dir . '/' . $filename, 'x' );
	}

	$GLOBALS['frl_test']['attachment_metadata'][102] = array(
		'file'  => '2026/12/ewww.jpg',
		'width' => 1920,
		'sizes' => array(
			'1536x1536'    => array(
				'file'  => 'ewww-1536x.jpg',
				'width' => 1536,
			),
			'large'        => array(
				'file'  => 'ewww-1024x.jpg',
				'width' => 1024,
			),
			'medium_large' => array(
				'file'  => 'ewww-768x.jpg',
				'width' => 768,
			),
			'medium'       => array(
				'file'  => 'ewww-420x.jpg',
				'width' => 420,
			),
		),
	);

	$srcset_ewww = frl_build_featured_image_srcset( 102, $tmp_root, $base_url );
	frl_test_same(
		"{$base_url}/2026/12/ewww-420x.jpg 420w, {$base_url}/2026/12/ewww-768x.jpg 768w, {$base_url}/2026/12/ewww-1024x.jpg 1024w, {$base_url}/2026/12/ewww-1536x.jpg.webp 1536w, {$base_url}/2026/12/ewww.jpg.webp 1920w",
		$srcset_ewww,
		'EWWW pattern keeps 420w/768w/1024w .jpg alongside 1536w/1920w .webp'
	);

	// 3. No next-gen variants at all: all widths emit original .jpg.
	file_put_contents( $sub_dir . '/plain.jpg', 'x' );
	file_put_contents( $sub_dir . '/plain-768x.jpg', 'x' );

	$GLOBALS['frl_test']['attachment_metadata'][103] = array(
		'file'  => '2026/12/plain.jpg',
		'width' => 1920,
		'sizes' => array(
			'medium_large' => array(
				'file'  => 'plain-768x.jpg',
				'width' => 768,
			),
		),
	);

	$srcset_plain = frl_build_featured_image_srcset( 103, $tmp_root, $base_url );
	frl_test_same(
		"{$base_url}/2026/12/plain-768x.jpg 768w, {$base_url}/2026/12/plain.jpg 1920w",
		$srcset_plain,
		'Attachment with no next-gen variants emits original .jpg for all sizes'
	);

	// 4. Single-href preload resolves per-size independently.
	frl_test_same(
		array( 'href' => "{$base_url}/2026/12/mixed-1536x.jpg.webp" ),
		frl_build_single_featured_image_preload( 101, '1536x1536' ),
		'Single preload for 1536x1536 uses .webp even when full has .avif'
	);
	frl_test_same(
		array( 'href' => "{$base_url}/2026/12/mixed-420x.jpg" ),
		frl_build_single_featured_image_preload( 101, 'medium' ),
		'Single preload for medium falls back to original .jpg when next-gen variants are missing'
	);
	frl_test_same(
		array( 'href' => "{$base_url}/2026/12/mixed.jpg.avif" ),
		frl_build_single_featured_image_preload( 101, 'full' ),
		'Single preload for full uses .avif when available'
	);
} finally {
	array_map( 'unlink', glob( $sub_dir . '/*' ) ?: array() );
	@rmdir( $sub_dir );
	@rmdir( $tmp_root . '/2026' );
	@rmdir( $tmp_root );
}

frl_test_done();
