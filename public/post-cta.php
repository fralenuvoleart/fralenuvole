<?php
/**
 * Public Website Feature — Site-Agnostic Post CTA Injector
 *
 * Injects a cached mid-article CTA shortcode on configured post types.
 * Works out of the box on any site with a static Reusable Pattern shortcode
 * configured in Website Settings (e.g. [wp_reusable_render id="123"]), and
 * automatically swaps @frl_post_cta_*@ tokens when clusters are supplied via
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
		'languages'           => array(),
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

	$env_config = array();
	if ( function_exists( 'frl_environment_get_config' ) && defined( 'FRL_DIR_PATH' ) ) {
		$env_data   = frl_environment_get_config();
		$env_prefix = preg_replace( '/[^a-z0-9_-]/i', '', (string) ( $env_data['prefix'] ?? '' ) );
		if ( '' !== $env_prefix ) {
			$env_file = FRL_DIR_PATH . 'config/environment/post-cta/' . $env_prefix . '.php';
			if ( is_readable( $env_file ) ) {
				$loaded = include $env_file;
				if ( is_array( $loaded ) ) {
					$env_config = $loaded;
				}
			}
		}
	}

	$site_config = function_exists( 'apply_filters' )
		? apply_filters( 'frl_post_cta_config', $env_config )
		: $env_config;

	$merged = is_array( $site_config ) ? array_merge( $defaults, $site_config ) : array_merge( $defaults, $env_config );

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
	$post_types = function_exists( 'apply_filters' )
		? apply_filters( 'frl_post_cta_post_types', array( 'post' ) )
		: array( 'post' );
	if ( empty( $post_types ) || ! is_array( $post_types ) ) {
		$post_types = array( 'post' );
	}

	// Fast exit on non-post pages (home, services, pages, archives) before loading per-site config.
	if ( ! is_singular( $post_types ) ) {
		return;
	}

	$config = frl_post_cta_get_config();
	$tag    = frl_post_cta_parse_shortcode_tag( (string) ( $config['shortcode'] ?? '' ) );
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
 * Map a translated category term back to its default-language slug via Fralenuvole's translator service.
 *
 * @param object $term WP_Term object.
 * @return string Canonical (default-language) category slug.
 */
function frl_post_cta_canonical_term_slug( object $term ): string {
	$slug = (string) ( $term->slug ?? '' );
	if ( '' === $slug || empty( $term->term_id ) ) {
		return $slug;
	}

	if ( ! class_exists( 'Frl_Translation_Service' ) || ! function_exists( 'frl_get_default_language' ) || ! function_exists( 'get_term' ) ) {
		return $slug;
	}

	$default_lang = frl_get_default_language();
	if ( '' === $default_lang ) {
		return $slug;
	}

	$translations = Frl_Translation_Service::get_instance()->get_term_translations( (int) $term->term_id );
	$default_id   = (int) ( $translations[ $default_lang ] ?? 0 );
	if ( $default_id > 0 && $default_id !== (int) $term->term_id ) {
		$default_term = get_term( $default_id, 'category' );
		if ( is_object( $default_term ) && ( ! function_exists( 'is_wp_error' ) || ! is_wp_error( $default_term ) ) && ! empty( $default_term->slug ) ) {
			return (string) $default_term->slug;
		}
	}

	return $slug;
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
	$clusters     = is_array( $config['clusters'] ?? null ) ? $config['clusters'] : array();
	$has_excluded = false;

	foreach ( $terms as $term ) {
		if ( ! is_object( $term ) || empty( $term->slug ) ) {
			continue;
		}
		$canonical = frl_post_cta_canonical_term_slug( $term );
		if ( isset( $clusters[ $canonical ] ) || isset( $category_map[ $canonical ] ) ) {
			return false;
		}
		if ( in_array( $canonical, $excluded, true ) || in_array( $term->slug, $excluded, true ) ) {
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
		$canonical = frl_post_cta_canonical_term_slug( $term );
		if ( in_array( $canonical, $excluded, true ) || in_array( $term->slug, $excluded, true ) ) {
			continue;
		}
		if ( isset( $clusters[ $canonical ] ) ) {
			$resolved[ $memo_key ] = $canonical;
			return $canonical;
		}
		if ( isset( $category_map[ $canonical ] ) ) {
			$mapped = (string) $category_map[ $canonical ];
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

	if ( function_exists( 'frl_get_translation_permalink' ) ) {
		$resolved = (string) frl_get_translation_permalink( trim( $slug_or_url, '#' ) );
		if ( '' !== $resolved && '#' !== $resolved ) {
			return $resolved;
		}
	} elseif ( function_exists( 'frl_process_permalink_patterns' ) ) {
		$resolved = (string) frl_process_permalink_patterns( '##' . trim( $slug_or_url, '#' ) . '##' );
		if ( '' !== $resolved && '#' !== $resolved && false === strpos( $resolved, '##' ) ) {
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

		$has_tokens = false !== strpos( $html, '@frl_post_cta_' );

		// Static HTML without placeholders returns untouched; unfilled placeholders with no topic hide the block.
		if ( ! $has_tokens ) {
			return $html;
		}
		if ( '' === $cluster || empty( $data ) ) {
			return '';
		}

		$links_html = '';
		if ( ! empty( $data['links'] ) && is_array( $data['links'] ) ) {
			$parts = array();
			foreach ( $data['links'] as $link ) {
				$raw_url   = is_array( $link ) ? (string) ( $link['url'] ?? '' ) : ( is_string( $link ) ? $link : '' );
				$raw_label = is_array( $link ) ? (string) ( $link['label'] ?? '' ) : '';
				if ( '' === $raw_url ) {
					continue;
				}
				if ( '' === $raw_label && function_exists( 'get_page_by_path' ) ) {
					$slug_clean = trim( $raw_url, '/#' );
					$page_obj   = get_page_by_path( $slug_clean, OBJECT, array( 'service', 'page', 'post' ) );
					if ( is_object( $page_obj ) && ! empty( $page_obj->ID ) ) {
						$active_lang = function_exists( 'frl_get_language' ) ? (string) frl_get_language() : '';
						$translated  = ( '' !== $active_lang && function_exists( 'frl_get_post_translation' ) )
							? frl_get_post_translation( (int) $page_obj->ID, $active_lang )
							: 0;
						$target_id   = $translated ? (int) $translated : (int) $page_obj->ID;
						$raw_label   = function_exists( 'get_the_title' )
							? (string) get_the_title( $target_id )
							: (string) ( $page_obj->post_title ?? '' );
					}
				}
				if ( '' === $raw_label ) {
					continue;
				}
				$l_label = frl_post_cta_translate( $raw_label );
				$l_url   = frl_post_cta_resolve_url( $raw_url );
				$parts[] = '<a class="frl-cta-post__link" href="' . esc_url( $l_url ) . '">' . esc_html( $l_label ) . '</a>';
			}
			$links_html = implode( ' · ', $parts );
		}

		$btn_url = esc_url( frl_post_cta_resolve_url( (string) ( $data['btn_url'] ?? '' ) ) );

		$tokens = array(
			'@frl_post_cta_cluster@'         => esc_attr( $cluster ),
			'@frl_post_cta_title@'           => esc_html( frl_post_cta_translate( (string) ( $data['title'] ?? '' ) ) ),
			'@frl_post_cta_text@'            => esc_html( frl_post_cta_translate( (string) ( $data['text'] ?? '' ) ) ),
			'@frl_post_cta_btn_label@'       => esc_html( frl_post_cta_translate( (string) ( $data['btn_label'] ?? '' ) ) ),
			'http://@frl_post_cta_btn_url@'  => $btn_url,
			'https://@frl_post_cta_btn_url@' => $btn_url,
			'@frl_post_cta_btn_url@'         => $btn_url,
			'@frl_post_cta_links@'           => $links_html,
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
	$needle = str_replace( "'", '"', $shortcode );
	if ( false !== strpos( str_replace( "'", '"', $content ), $needle ) || false !== strpos( $content, 'frl-cta-post' ) ) {
		return true;
	}

	if ( function_exists( 'get_post' ) ) {
		$post = get_post( $post_id );
		if ( is_object( $post ) && ! empty( $post->post_content ) ) {
			$raw = str_replace( "'", '"', (string) $post->post_content );
			if ( false !== strpos( $raw, $needle ) ) {
				return true;
			}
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

	// Optional language allowlist (empty array = all languages).
	$languages = is_array( $config['languages'] ?? null ) ? $config['languages'] : array();
	if ( ! empty( $languages ) && function_exists( 'frl_get_language' ) && ! in_array( (string) frl_get_language(), $languages, true ) ) {
		return $content;
	}

	// Non-empty allowlist restricts injection to specific posts; empty array targets all eligible posts.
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
