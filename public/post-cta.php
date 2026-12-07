<?php
/**
 * Public Website Feature — Site-Agnostic Post CTA Injector
 *
 * Injects a cached mid-article CTA shortcode on configured post types.
 * Works out of the box on any site with a static Reusable Pattern shortcode
 * configured in Website Settings (e.g. [wp_reusable_render id="123"]), and
 * automatically swaps __frl_post_cta_*__ tokens when clusters are supplied via
 * the `frl_post_cta_config` filter.
 *
 * @package Fralenuvole
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Defer content-filter attachment until `wp` (once the main query and post type are known).
 *
 * @return void
 */
function frl_post_cta_init(): void {
	add_action( 'wp', 'frl_post_cta_maybe_attach', 10, 0 );
}

/**
 * Extract the shortcode tag name from a full shortcode (`[wp_reusable_render id="123"]`) or bare tag.
 *
 * @param string $raw Configured shortcode string.
 * @return string Shortcode tag name, or empty string if invalid.
 */
function frl_post_cta_parse_shortcode_tag( string $raw ): string {
	$trimmed = trim( $raw );
	if ( '' === $trimmed ) {
		return '';
	}

	if ( '[' === $trimmed[0] ) {
		if ( preg_match( '/^\[([a-zA-Z0-9_-]+)/', $trimmed, $m ) ) {
			return $m[1];
		}
		return '';
	}

	return preg_match( '/^[a-zA-Z0-9_-]+$/', $trimmed ) ? $trimmed : '';
}

/**
 * Extract a numeric `id` attribute from a shortcode string (e.g. `[wp_reusable_render id="123"]`).
 *
 * @param string $shortcode Normalized shortcode string.
 * @return int Referenced post/pattern ID, or 0 if none present.
 */
function frl_post_cta_parse_shortcode_id( string $shortcode ): int {
	if ( preg_match( '/\bid\s*=\s*["\']?(\d+)["\']?/i', $shortcode, $m ) ) {
		return (int) $m[1];
	}

	return 0;
}

/**
 * Normalize a configured shortcode string so bare tags execute as `[tag]`.
 *
 * @param string $raw Configured shortcode string.
 * @return string
 */
function frl_post_cta_normalize_shortcode( string $raw ): string {
	$trimmed = trim( $raw );
	if ( '' === $trimmed ) {
		return '';
	}

	return '[' === $trimmed[0] ? $trimmed : '[' . $trimmed . ']';
}

/**
 * Return merged configuration (Website Settings -> defaults -> `frl_post_cta_config` filter).
 *
 * @param bool $reset Clear static request cache (for tests).
 * @return array
 */
function frl_post_cta_get_config( bool $reset = false ): array {
	static $cached = null;

	if ( $reset ) {
		$cached = null;
	}

	if ( null !== $cached ) {
		return $cached;
	}

	$opt_shortcode = function_exists( 'frl_get_option' )
		? trim( (string) frl_get_option( 'post_cta_shortcode', '' ) )
		: '';
	$opt_h2_pos    = function_exists( 'frl_get_option' )
		? abs( (int) frl_get_option( 'post_cta_h2_pos', 3 ) )
		: 3;
	$opt_p_pos     = function_exists( 'frl_get_option' )
		? abs( (int) frl_get_option( 'post_cta_p_pos', 4 ) )
		: 4;

	$defaults = array(
		'shortcode'           => $opt_shortcode,
		'post_types'          => array( 'post' ),
		'target_post_ids'     => defined( 'FRL_POST_CTA_TARGET_IDS' ) && is_array( FRL_POST_CTA_TARGET_IDS )
			? FRL_POST_CTA_TARGET_IDS
			: array(),
		'meta_key'            => 'frl_post_cta_cluster',
		'category_map'        => array(),
		'excluded_categories' => array(),
		'clusters'            => array(),
		'min_words'           => 500,
		'min_bytes'           => 2500,
		'h2_position'         => $opt_h2_pos > 0 ? $opt_h2_pos : 3,
		'paragraph_fallback'  => $opt_p_pos > 0 ? $opt_p_pos : 4,
	);

	$site_config = function_exists( 'apply_filters' )
		? apply_filters( 'frl_post_cta_config', array() )
		: array();

	$merged = is_array( $site_config ) ? array_merge( $defaults, $site_config ) : $defaults;

	// Admin Website Settings shortcode takes precedence when explicitly filled in.
	if ( '' !== $opt_shortcode && empty( $site_config['force_shortcode'] ) ) {
		$merged['shortcode'] = $opt_shortcode;
	}

	$cached = $merged;
	return $cached;
}

/**
 * Attach `the_content` injector only on configured singular post types when shortcode exists.
 *
 * @return void
 */
function frl_post_cta_maybe_attach(): void {
	// Fast exit on non-singular pages (home, archives, search) before loading site config.
	if ( ! is_singular() ) {
		return;
	}

	$config     = frl_post_cta_get_config();
	$post_types = ! empty( $config['post_types'] ) && is_array( $config['post_types'] )
		? $config['post_types']
		: array( 'post' );

	if ( ! is_singular( $post_types ) ) {
		return;
	}

	$tag = frl_post_cta_parse_shortcode_tag( (string) ( $config['shortcode'] ?? '' ) );
	if ( '' === $tag || ! shortcode_exists( $tag ) ) {
		return;
	}

	// Priority 12 runs after do_blocks (9), wpautop (10), and do_shortcode (11) so HTML is final.
	add_filter( 'the_content', 'frl_post_cta_inject_content', 12, 1 );
}

/**
 * Check whether plain-text content meets the minimum length threshold (UTF-8 / RU / AR / ZH safe).
 *
 * @param string $html      Post HTML.
 * @param int    $min_words Minimum word count.
 * @return bool
 */
function frl_post_cta_meets_min_length( string $html, int $min_words ): bool {
	if ( $min_words <= 0 ) {
		return true;
	}

	$plain = trim( wp_strip_all_tags( $html ) );
	if ( '' === $plain ) {
		return false;
	}

	// Unicode word tokens handle Latin, Cyrillic, and Arabic; char-length fallback covers CJK.
	$words = (int) preg_match_all( '/\p{L}+/u', $plain );
	if ( $words >= $min_words ) {
		return true;
	}

	$chars = function_exists( 'mb_strlen' ) ? mb_strlen( $plain, 'UTF-8' ) : strlen( $plain );
	return $chars >= ( $min_words * 3 );
}

/**
 * Check whether a post belongs solely to excluded categories.
 *
 * @param int   $post_id Post ID.
 * @param array $config  Post CTA config.
 * @return bool
 */
function frl_post_cta_is_excluded_category( int $post_id, array $config ): bool {
	$excluded = is_array( $config['excluded_categories'] ?? null ) ? $config['excluded_categories'] : array();
	if ( empty( $excluded ) || ! function_exists( 'get_the_terms' ) ) {
		return false;
	}

	$terms = get_the_terms( $post_id, 'category' );
	if ( empty( $terms ) || ! is_array( $terms ) ) {
		return false;
	}

	$category_map = is_array( $config['category_map'] ?? null ) ? $config['category_map'] : array();
	$has_excluded = false;

	foreach ( $terms as $term ) {
		if ( ! is_object( $term ) || empty( $term->slug ) ) {
			continue;
		}
		if ( isset( $category_map[ $term->slug ] ) ) {
			return false;
		}
		if ( in_array( $term->slug, $excluded, true ) ) {
			$has_excluded = true;
		}
	}

	return $has_excluded;
}

/**
 * Resolve the active cluster key for a post (meta override -> category fallback, statically cached).
 *
 * @param int   $post_id Post ID.
 * @param array $config  Post CTA config.
 * @param bool  $reset   Clear static cache (for tests).
 * @return string Cluster key, or empty string if unresolved.
 */
function frl_post_cta_resolve_cluster( int $post_id, array $config, bool $reset = false ): string {
	static $resolved = array();

	if ( $reset ) {
		$resolved = array();
	}

	$clusters = is_array( $config['clusters'] ?? null ) ? $config['clusters'] : array();
	if ( empty( $clusters ) ) {
		return '';
	}

	$memo_key = $post_id . '|' . (string) ( $config['meta_key'] ?? '' );
	if ( array_key_exists( $memo_key, $resolved ) ) {
		return $resolved[ $memo_key ];
	}

	$meta_key = is_string( $config['meta_key'] ?? null ) ? $config['meta_key'] : 'frl_post_cta_cluster';
	if ( '' !== $meta_key && function_exists( 'get_post_meta' ) ) {
		$override = trim( (string) get_post_meta( $post_id, $meta_key, true ) );
		if ( '' !== $override && isset( $clusters[ $override ] ) ) {
			$resolved[ $memo_key ] = $override;
			return $override;
		}
	}

	$category_map = is_array( $config['category_map'] ?? null ) ? $config['category_map'] : array();
	if ( ! function_exists( 'get_the_terms' ) ) {
		$resolved[ $memo_key ] = '';
		return '';
	}

	$terms = get_the_terms( $post_id, 'category' );
	if ( empty( $terms ) || ! is_array( $terms ) ) {
		$resolved[ $memo_key ] = '';
		return '';
	}

	$excluded = is_array( $config['excluded_categories'] ?? null ) ? $config['excluded_categories'] : array();
	foreach ( $terms as $term ) {
		if ( ! is_object( $term ) || empty( $term->slug ) ) {
			continue;
		}
		if ( in_array( $term->slug, $excluded, true ) ) {
			continue;
		}
		if ( isset( $clusters[ $term->slug ] ) ) {
			$resolved[ $memo_key ] = $term->slug;
			return $term->slug;
		}
		if ( isset( $category_map[ $term->slug ] ) ) {
			$mapped = (string) $category_map[ $term->slug ];
			if ( isset( $clusters[ $mapped ] ) ) {
				$resolved[ $memo_key ] = $mapped;
				return $mapped;
			}
		}
	}

	$resolved[ $memo_key ] = '';
	return '';
}

/**
 * Insert CTA HTML before the Nth <h2>, or fall back to after the Nth </p>.
 *
 * @param string $content            Rendered post HTML.
 * @param string $cta_html           Rendered CTA block HTML.
 * @param int    $h2_position        1-based heading index (default 3).
 * @param int    $paragraph_fallback 1-based closing paragraph index (default 4).
 * @return string
 */
function frl_post_cta_insert_html( string $content, string $cta_html, int $h2_position = 3, int $paragraph_fallback = 4 ): string {
	$offset = -1;

	if ( $h2_position > 0 && preg_match_all( '/<h2\b[^>]*>/i', $content, $h2_matches, PREG_OFFSET_CAPTURE ) ) {
		if ( count( $h2_matches[0] ) >= $h2_position ) {
			$offset = (int) $h2_matches[0][ $h2_position - 1 ][1];
		}
	}

	if ( $offset < 0 && $paragraph_fallback > 0 && preg_match_all( '/<\/p>/i', $content, $p_matches, PREG_OFFSET_CAPTURE ) ) {
		if ( count( $p_matches[0] ) >= $paragraph_fallback ) {
			$offset = (int) $p_matches[0][ $paragraph_fallback - 1 ][1] + 4;
		}
	}

	if ( $offset < 0 ) {
		return $content;
	}

	return substr_replace( $content, "\n" . $cta_html . "\n", $offset, 0 );
}

/**
 * Translate a cluster string through Fralenuvole's translator when available.
 *
 * @param string $text Source string.
 * @return string
 */
function frl_post_cta_translate( string $text ): string {
	if ( '' === $text ) {
		return '';
	}

	if ( function_exists( 'frl_get_translation' ) ) {
		return (string) frl_get_translation( $text );
	}

	return $text;
}

/**
 * Resolve a target URL from a slug (via ##slug## translator) or explicit URL.
 *
 * @param string $slug_or_url Post slug or URL.
 * @return string
 */
function frl_post_cta_resolve_url( string $slug_or_url ): string {
	if ( '' === $slug_or_url ) {
		return '';
	}

	if ( 0 === strpos( $slug_or_url, 'http://' ) || 0 === strpos( $slug_or_url, 'https://' ) || 0 === strpos( $slug_or_url, '/' ) ) {
		return $slug_or_url;
	}

	if ( function_exists( 'frl_process_permalink_patterns' ) ) {
		$resolved = (string) frl_process_permalink_patterns( '##' . trim( $slug_or_url, '#' ) . '##' );
		if ( '' !== $resolved && false === strpos( $resolved, '##' ) ) {
			return $resolved;
		}
	}

	return '/' . ltrim( $slug_or_url, '/' );
}

/**
 * Render and cache the configured shortcode (statically per request + persistent via frl_cache_remember).
 *
 * @param string $shortcode Normalized shortcode string (e.g. [wp_reusable_render id="123"]).
 * @param string $cluster   Resolved cluster key, or empty string in static mode.
 * @param array  $config    Post CTA config.
 * @param bool   $reset     Clear static request cache (for tests).
 * @return string
 */
function frl_post_cta_render( string $shortcode, string $cluster, array $config, bool $reset = false ): string {
	static $request_cache = array();

	if ( $reset ) {
		$request_cache = array();
	}

	$data          = ( '' !== $cluster && is_array( $config['clusters'][ $cluster ] ?? null ) )
		? $config['clusters'][ $cluster ]
		: array();
	$lang          = function_exists( 'frl_get_language' ) ? (string) frl_get_language() : 'en';
	$trans_version = function_exists( 'frl_get_translation_version' ) ? (string) frl_get_translation_version() : '0';

	// Bust cache automatically whenever the referenced Reusable Pattern post is edited.
	$pattern_id       = frl_post_cta_parse_shortcode_id( $shortcode );
	$pattern_modified = '0';
	if ( $pattern_id > 0 && function_exists( 'get_post' ) ) {
		$pattern_post = get_post( $pattern_id );
		if ( is_object( $pattern_post ) && ! empty( $pattern_post->post_modified_gmt ) ) {
			$pattern_modified = (string) $pattern_post->post_modified_gmt;
		}
	}

	$cache_key = 'post_cta_' . md5( $shortcode . '|' . $pattern_modified . '|' . $cluster . '|' . $lang . '|' . $trans_version . '|' . wp_json_encode( $data ) );

	if ( array_key_exists( $cache_key, $request_cache ) ) {
		return $request_cache[ $cache_key ];
	}

	$render_cb = static function () use ( $shortcode, $cluster, $data ): string {
		$html = (string) do_shortcode( $shortcode );
		if ( '' === $html ) {
			return '';
		}

		// Fast path: static HTML without __frl_post_cta_*__ tokens returns untouched.
		if ( '' === $cluster || empty( $data ) || false === strpos( $html, '__frl_post_cta_' ) ) {
			return $html;
		}

		$links_html = '';
		if ( ! empty( $data['links'] ) && is_array( $data['links'] ) ) {
			$parts = array();
			foreach ( $data['links'] as $link ) {
				if ( ! is_array( $link ) || empty( $link['label'] ) || empty( $link['url'] ) ) {
					continue;
				}
				$l_label = frl_post_cta_translate( (string) $link['label'] );
				$l_url   = frl_post_cta_resolve_url( (string) $link['url'] );
				$parts[] = '<a class="frl-cta-post__link" href="' . esc_url( $l_url ) . '">' . esc_html( $l_label ) . '</a>';
			}
			$links_html = implode( ' · ', $parts );
		}

		$tokens = array(
			'__frl_post_cta_cluster__'   => esc_attr( $cluster ),
			'__frl_post_cta_title__'     => esc_html( frl_post_cta_translate( (string) ( $data['title'] ?? '' ) ) ),
			'__frl_post_cta_text__'      => esc_html( frl_post_cta_translate( (string) ( $data['text'] ?? '' ) ) ),
			'__frl_post_cta_btn_label__' => esc_html( frl_post_cta_translate( (string) ( $data['btn_label'] ?? '' ) ) ),
			'__frl_post_cta_btn_url__'   => esc_url( frl_post_cta_resolve_url( (string) ( $data['btn_url'] ?? '' ) ) ),
			'__frl_post_cta_links__'     => $links_html,
		);

		return strtr( $html, $tokens );
	};

	$rendered = function_exists( 'frl_cache_remember' )
		? (string) frl_cache_remember( 'html', $cache_key, $render_cb, DAY_IN_SECONDS, $lang )
		: $render_cb();

	$request_cache[ $cache_key ] = $rendered;
	return $rendered;
}

/**
 * Check whether the post already contains a manual placement of the CTA shortcode or block.
 *
 * Because `the_content` runs at priority 12 (after `do_shortcode` at 11), we inspect the
 * raw `$post->post_content` (already in WP's object cache) as well as the rendered HTML.
 *
 * @param int    $post_id   Post ID.
 * @param string $content   Rendered post HTML.
 * @param string $shortcode Normalized shortcode string.
 * @return bool
 */
function frl_post_cta_has_manual_override( int $post_id, string $content, string $shortcode ): bool {
	if ( false !== strpos( $content, $shortcode ) || false !== strpos( $content, 'frl-cta-post' ) ) {
		return true;
	}

	if ( function_exists( 'get_post' ) ) {
		$post = get_post( $post_id );
		if ( is_object( $post ) && ! empty( $post->post_content ) && false !== strpos( (string) $post->post_content, $shortcode ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Inject the mid-article CTA into `the_content` following the ordered fast-fail guard chain.
 *
 * @param string $content Post HTML.
 * @return string
 */
function frl_post_cta_inject_content( string $content ): string {
	static $running = false;
	if ( $running ) {
		return $content;
	}

	if ( ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}

	$config    = frl_post_cta_get_config();
	$shortcode = frl_post_cta_normalize_shortcode( (string) ( $config['shortcode'] ?? '' ) );
	$tag       = frl_post_cta_parse_shortcode_tag( $shortcode );
	if ( '' === $tag || ! shortcode_exists( $tag ) ) {
		return $content;
	}

	$post_id = (int) get_the_ID();
	if ( $post_id <= 0 ) {
		return $content;
	}

	// Non-empty allowlist restricts injection to M7 Treated posts; empty array targets all eligible posts.
	$target_ids = is_array( $config['target_post_ids'] ?? null ) ? $config['target_post_ids'] : array();
	if ( ! empty( $target_ids ) && ! in_array( $post_id, $target_ids, true ) ) {
		return $content;
	}

	// Fast O(1) length and manual-override checks before stripping tags for word count.
	$min_bytes = (int) ( $config['min_bytes'] ?? 2500 );
	if ( strlen( $content ) < $min_bytes ) {
		return $content;
	}

	if ( frl_post_cta_has_manual_override( $post_id, $content, $shortcode ) ) {
		return $content;
	}

	$min_words = (int) ( $config['min_words'] ?? 500 );
	if ( ! frl_post_cta_meets_min_length( $content, $min_words ) ) {
		return $content;
	}

	$has_clusters = ! empty( $config['clusters'] ) && is_array( $config['clusters'] );
	$cluster      = '';

	if ( $has_clusters ) {
		$cluster = frl_post_cta_resolve_cluster( $post_id, $config );
		if ( '' === $cluster ) {
			return $content;
		}
	} elseif ( frl_post_cta_is_excluded_category( $post_id, $config ) ) {
		return $content;
	}

	$running = true;
	try {
		$cta = frl_post_cta_render( $shortcode, $cluster, $config );
	} finally {
		$running = false;
	}

	if ( '' === $cta ) {
		return $content;
	}

	$h2_pos = (int) ( $config['h2_position'] ?? 3 );
	$p_pos  = (int) ( $config['paragraph_fallback'] ?? 4 );

	return frl_post_cta_insert_html( $content, $cta, $h2_pos, $p_pos );
}
