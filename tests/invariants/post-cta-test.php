<?php
/**
 * Invariant: site-agnostic public post CTA injector guards, placement, static mode,
 * cluster token substitution, and early exits.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/wp-stub.php';

$frl_post_cta_test_ctx = array(
	'in_loop'    => true,
	'main_query' => true,
	'post_id'    => 43297,
	'shortcodes' => array(),
	'terms'      => array(),
	'meta'       => array(),
);

if ( ! function_exists( 'in_the_loop' ) ) {
	function in_the_loop() {
		global $frl_post_cta_test_ctx;
		return ! empty( $frl_post_cta_test_ctx['in_loop'] );
	}
}
if ( ! function_exists( 'is_main_query' ) ) {
	function is_main_query() {
		global $frl_post_cta_test_ctx;
		return ! empty( $frl_post_cta_test_ctx['main_query'] );
	}
}
if ( ! function_exists( 'get_the_ID' ) ) {
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- WP core function stub.
	function get_the_ID() {
		global $frl_post_cta_test_ctx;
		return (int) $frl_post_cta_test_ctx['post_id'];
	}
}
if ( ! function_exists( 'shortcode_exists' ) ) {
	function shortcode_exists( $tag ) {
		global $frl_post_cta_test_ctx;
		return isset( $frl_post_cta_test_ctx['shortcodes'][ $tag ] );
	}
}
if ( ! function_exists( 'add_shortcode' ) ) {
	function add_shortcode( $tag, $callback ) {
		global $frl_post_cta_test_ctx;
		$frl_post_cta_test_ctx['shortcodes'][ $tag ] = $callback;
	}
}
if ( ! function_exists( 'do_shortcode' ) ) {
	function do_shortcode( $content ) {
		global $frl_post_cta_test_ctx;
		if ( preg_match( '/^\[([a-zA-Z0-9_-]+)(?:\s+(.*))?\]$/', trim( $content ), $m ) ) {
			$tag  = $m[1];
			$atts = array();
			if ( ! empty( $m[2] ) && preg_match_all( '/([a-zA-Z0-9_-]+)="([^"]*)"/', $m[2], $am, PREG_SET_ORDER ) ) {
				foreach ( $am as $pair ) {
					$atts[ $pair[1] ] = $pair[2];
				}
			}
			if ( isset( $frl_post_cta_test_ctx['shortcodes'][ $tag ] ) ) {
				return call_user_func( $frl_post_cta_test_ctx['shortcodes'][ $tag ], $atts );
			}
		}
		return $content;
	}
}
if ( ! function_exists( 'get_the_terms' ) ) {
	function get_the_terms( $post_id, $taxonomy ) {
		global $frl_post_cta_test_ctx;
		return $frl_post_cta_test_ctx['terms'][ $post_id ] ?? array();
	}
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key = '', $single = false ) {
		global $frl_post_cta_test_ctx;
		return $frl_post_cta_test_ctx['meta'][ $post_id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return strip_tags( (string) $text );
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return (string) $url;
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data ) {
		return json_encode( $data );
	}
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

require dirname( __DIR__, 2 ) . '/public/post-cta.php';

frl_test_reset();

// 1. Shortcode parsing and normalization.
frl_test_same( 'wp_reusable_render', frl_post_cta_parse_shortcode_tag( '[wp_reusable_render id="123"]' ), 'parses tag from full shortcode' );
frl_test_same( '[my_cta]', frl_post_cta_normalize_shortcode( 'my_cta' ), 'normalizes bare tag to bracketed shortcode' );
frl_test_same( '', frl_post_cta_parse_shortcode_tag( 'bad tag!' ), 'rejects invalid shortcode string' );

// 2. Placement: before 3rd <h2> and fallback after 4th </p>.
$html_h2 = '<p>Intro</p><h2>One</h2><p>A</p><h2>Two</h2><p>B</p><h2>Three</h2><p>C</p>';
$ins_h2  = frl_post_cta_insert_html( $html_h2, '<aside class="frl-cta-post">CTA</aside>', 3, 4 );
frl_test_ok(
	strpos( $ins_h2, 'class="frl-cta-post"' ) > strpos( $ins_h2, '<h2>Two</h2>' )
	&& strpos( $ins_h2, 'class="frl-cta-post"' ) < strpos( $ins_h2, '<h2>Three</h2>' ),
	'inserts immediately before 3rd <h2>'
);

$html_p = '<p>P1</p><h2>Only one</h2><p>P2</p><p>P3</p><p>P4</p><p>P5</p>';
$ins_p  = frl_post_cta_insert_html( $html_p, '<aside class="frl-cta-post">CTA</aside>', 3, 4 );
frl_test_ok(
	strpos( $ins_p, 'class="frl-cta-post"' ) > strpos( $ins_p, '<p>P4</p>' )
	&& strpos( $ins_p, 'class="frl-cta-post"' ) < strpos( $ins_p, '<p>P5</p>' ),
	'falls back to after 4th </p> when < 3 <h2>s'
);

$filler   = str_repeat( 'Georgia business banking legal guide. ', 15 );
$long_doc = '<p>' . $filler . '</p><h2>First</h2><p>Body one.</p><h2>Second</h2><p>Body two.</p><h2>Third</h2><p>Body three.</p>';

// Register mock Greenshift-style reusable pattern shortcode: 100 = tokenized, 200 = pure static HTML.
$active_config = array(
	'shortcode' => '[wp_reusable_render id="200"]',
	'min_words' => 20,
	'min_bytes' => 100,
);
add_filter(
	'frl_post_cta_config',
	static function () use ( &$active_config ) {
		return $active_config;
	}
);
frl_post_cta_get_config( true );

// 3. Unregistered shortcode -> early exit.
$frl_post_cta_test_ctx['post_id'] = 77777;
frl_test_same( $long_doc, frl_post_cta_inject_content( $long_doc ), 'exits early when configured shortcode is unregistered' );

add_shortcode(
	'wp_reusable_render',
	static function ( $atts ) {
		if ( '100' === ( $atts['id'] ?? '' ) ) {
			return '<aside class="frl-cta-post" data-cluster="@frl_post_cta_cluster@"><p class="frl-cta-post__title">@frl_post_cta_title@</p><p class="frl-cta-post__text">@frl_post_cta_text@</p><a class="frl-cta-post__btn" href="@frl_post_cta_btn_url@">@frl_post_cta_btn_label@</a><div class="frl-cta-post__links">@frl_post_cta_links@</div></aside>';
		}
		return '<aside class="frl-cta-post"><p class="frl-cta-post__title">Static Site CTA</p></aside>';
	}
);

// 4. Website X static mode: no target_post_ids, no clusters, static HTML pattern -> injects on all posts.
$out_static = frl_post_cta_inject_content( $long_doc );
frl_test_ok( false !== strpos( $out_static, 'Static Site CTA' ), 'Website X static mode injects on all posts automatically' );

// 5. Exact-string manual override skip (other reusable block IDs do NOT suppress injection).
$with_other_block = $long_doc . '[wp_reusable_render id="999"]';
frl_test_ok( false !== strpos( frl_post_cta_inject_content( $with_other_block ), 'Static Site CTA' ), 'unrelated reusable block does not block injection' );
$with_same_block = $long_doc . '[wp_reusable_render id="200"]';
frl_test_same( $with_same_block, frl_post_cta_inject_content( $with_same_block ), 'manual placement of same shortcode skips auto-injection' );

// 6. PB Services cluster mode (allowlist, meta override, category fallback, excluded category, token swap).
$active_config = array(
	'shortcode'           => '[wp_reusable_render id="100"]',
	'target_post_ids'     => array( 43297 ),
	'meta_key'            => 'frl_post_cta_cluster',
	'min_words'           => 20,
	'min_bytes'           => 100,
	'h2_position'         => 3,
	'paragraph_fallback'  => 4,
	'excluded_categories' => array( 'life-georgia' ),
	'category_map'        => array(
		'bank-account'         => 'bank_account',
		'company-registration' => 'company',
	),
	'clusters'            => array(
		'bank_account' => array(
			'title'     => 'Open a Georgian Bank Account',
			'text'      => 'Remote PoA bank account opening.',
			'btn_label' => 'Learn more',
			'btn_url'   => '/services/bank-account-georgia/',
			'links'     => array(
				array(
					'label' => 'Company Setup',
					'url'   => '/services/company-registration-georgia/',
				),
			),
		),
		'ie'           => array(
			'title'     => 'Register IE 1%',
			'text'      => 'Small Business Status.',
			'btn_label' => 'Register IE',
			'btn_url'   => '/services/individual-entrepreneur-georgia/',
		),
	),
);
frl_post_cta_get_config( true );

$frl_post_cta_test_ctx['terms'][5480]                        = array( (object) array( 'slug' => 'company-registration' ) );
$frl_post_cta_test_ctx['meta'][5480]['frl_post_cta_cluster'] = 'ie';
$frl_post_cta_test_ctx['terms'][43297]                       = array( (object) array( 'slug' => 'bank-account' ) );
$frl_post_cta_test_ctx['terms'][12419]                       = array( (object) array( 'slug' => 'life-georgia' ) );

frl_test_same( 'ie', frl_post_cta_resolve_cluster( 5480, $active_config ), 'meta override beats category fallback' );
frl_test_same( 'bank_account', frl_post_cta_resolve_cluster( 43297, $active_config ), 'category fallback resolves bank_account' );
frl_test_same( '', frl_post_cta_resolve_cluster( 12419, $active_config ), 'excluded category resolves to empty string' );

// Control post skipped.
$frl_post_cta_test_ctx['post_id'] = 44626;
frl_test_same( $long_doc, frl_post_cta_inject_content( $long_doc ), 'skips Control post outside target_post_ids allowlist' );

// Treated post swaps all tokens before 3rd <h2>.
$frl_post_cta_test_ctx['post_id'] = 43297;
$out_treated                      = frl_post_cta_inject_content( $long_doc );
frl_test_ok( false !== strpos( $out_treated, 'Open a Georgian Bank Account' ), 'swaps title token on Treated post' );
frl_test_ok( false === strpos( $out_treated, '@frl_post_cta_' ), 'no raw sentinels left in output' );
frl_test_ok( strpos( $out_treated, 'class="frl-cta-post"' ) < strpos( $out_treated, '<h2>Third</h2>' ), 'CTA appears before 3rd <h2>' );

// Static HTML shortcode inside cluster mode works gracefully without placeholders.
$active_config['shortcode'] = '[wp_reusable_render id="200"]';
frl_post_cta_get_config( true );
$out_static_in_cluster = frl_post_cta_inject_content( $long_doc );
frl_test_ok( false !== strpos( $out_static_in_cluster, 'Static Site CTA' ), 'static HTML shortcode renders gracefully even when clusters are configured' );

// 7. Regression tests from code review:
// 7a. UTF-8 / Russian / Arabic / Chinese length check works (ASCII str_word_count would return 0).
$ru_doc = '<p>' . str_repeat( 'Регистрация компании в Грузии и банковский счет. ', 10 ) . '</p>';
frl_test_ok( frl_post_cta_meets_min_length( $ru_doc, 20 ), 'meets_min_length handles Russian Cyrillic text' );
$zh_doc = '<p>' . str_repeat( '在格鲁吉亚开设公司和银行账户的完整指南。', 10 ) . '</p>';
frl_test_ok( frl_post_cta_meets_min_length( $zh_doc, 20 ), 'meets_min_length handles Chinese CJK text' );

// 7b. Manual shortcode detected in raw $post->post_content even after do_shortcode ran at priority 11.
$GLOBALS['frl_test']['posts_by_id'][43297] = (object) array(
	'ID'           => 43297,
	'post_content' => 'Some intro [wp_reusable_render id="200"] more text',
);
frl_test_same( $long_doc, frl_post_cta_inject_content( $long_doc ), 'detects manual shortcode in raw post_content after priority-11 expansion' );
unset( $GLOBALS['frl_test']['posts_by_id'][43297] );

// 7c. Pattern post_modified_gmt busts cache automatically when the Reusable Pattern is edited.
$GLOBALS['frl_test']['posts_by_id'][200] = (object) array(
	'ID'                => 200,
	'post_modified_gmt' => '2026-12-07 10:00:00',
);
$render_v1                               = frl_post_cta_render( '[wp_reusable_render id="200"]', '', $active_config, true );
$GLOBALS['frl_test']['posts_by_id'][200]->post_modified_gmt = '2026-12-07 11:00:00';
add_shortcode(
	'wp_reusable_render',
	static function () {
		return '<aside class="frl-cta-post"><p class="frl-cta-post__title">Updated Pattern V2</p></aside>';
	}
);
$render_v2 = frl_post_cta_render( '[wp_reusable_render id="200"]', '', $active_config );
frl_test_ok( false !== strpos( $render_v2, 'Updated Pattern V2' ) && $render_v1 !== $render_v2, 'editing Reusable Pattern post_modified_gmt busts render cache' );

// 7d. Unfilled @frl_post_cta_*@ placeholders with no topic config hide the block instead of leaking tokens.
add_shortcode(
	'wp_reusable_render',
	static function () {
		return '<aside class="frl-cta-post"><p>@frl_post_cta_title@</p></aside>';
	}
);
$render_unfilled = frl_post_cta_render( '[wp_reusable_render id="300"]', '', array(), true );
frl_test_same( '', $render_unfilled, 'hides block when placeholders exist but no topic config is present' );

// 7e. PBS environment config includes hr-outsourcing and close-business clusters.
$pbs_cta_config = require dirname( __DIR__, 2 ) . '/config/environment/post-cta/pbs.php';
frl_test_ok( isset( $pbs_cta_config['clusters']['hr-outsourcing'] ), 'PBS post-cta config defines hr-outsourcing cluster' );
frl_test_same( 'hr-outsourcing-georgia', $pbs_cta_config['clusters']['hr-outsourcing']['btn_url'] ?? '', 'hr-outsourcing cluster links to hr-outsourcing-georgia' );
frl_test_ok( isset( $pbs_cta_config['clusters']['close-business'] ), 'PBS post-cta config defines close-business cluster' );
frl_test_same( 'close-business-georgia', $pbs_cta_config['clusters']['close-business']['btn_url'] ?? '', 'close-business cluster links to close-business-georgia' );

frl_test_done();
