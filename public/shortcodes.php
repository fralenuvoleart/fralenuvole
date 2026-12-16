<?php
// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fralenuvole
 * shortcodes.php - Frontend shortcodes for translation, metadata, and utility.
 */

/**
 * Shortcodes overview
 *
 * - [frl]…[/frl]                    T
 * Translate enclosed content
 * - [frl_lang lang=en]…[/frl_lang]
 * Show content only for a language
 * - [frl_permalink]slug[#anchor][/frl_permalink]
 * Translated permalink
 *   [frl_permalink id=slug|123 anchor=form]
 * Translated permalink via slug or post ID
 *   [frl_permalink] / [frl_permalink anchor=form]
 * Current post permalink (optional anchor)
 * - [frl_slug id=slug|123] or [frl_slug]  Translated slug (from URL, post ID or current post)
 * - [frl_meta field=key select=":first" default=""]
 *   Current post meta value. For complex values (arrays/objects), select allows keys separated by '|'.
 * - [frl_repeater field=key index=0 subfield=key default="" format="comma|list"]
 *   Repeater subfield value. index selects the row (0-based), subfield the column.
 *   For array subfields: format="comma" wraps in <span class="frl-repeater-comma">;
 *   format="list" uses <ul class="frl-repeater-list"> with indexed <li> items.
 *   Default (no format): array values auto-render comma-separated. default provides a fallback if empty/not found.
 * - [frl_meta_rel field=key output=title|id|permalink|slug index=0|all anchor=#]
 * - [frl_user_meta field=key]     Current author meta (content can provide field)
 * - [frl_category_link]slug|id[/frl_category_link]  Category link
 * - [frl_breadcrumbs separator=/ class=frl-breadcrumbs home=1 current=1]
 * - [frl_langswitcher]              Polylang language switcher
 * - [frl_readtime words_per_min=275 prefix=pre_fix postfix=min read]
 * - [frl_featured size=full]     Featured image URL
 * - [frl_year]                      Current year
 * - [frl_excerpt id=123]          Post excerpt (current post if omitted)
 */

/**
 * Register all public shortcodes and attach filters for content rendering.
 */
function frl_shortcodes_init() {
	// Register a fast-fail-guarded shortcode pass on render_block at priority 20.
	// Block translation ({{}} delimiters) is handled independently by the
	// translator module at priority 10 via frl_translate_block_content().
	add_filter(
		'render_block',
		'frl_maybe_apply_shortcodes_block',
		20,
		2
	);

	// Title and description filters (accepted_args=1 so apply_shortcodes keeps $ignore_html=false).
	add_filter(
		'the_title',
		'apply_shortcodes',
		10,
		1
	);

	add_filter(
		'the_excerpt',
		'apply_shortcodes',
		10,
		1
	);

	// Run after wp_trim_excerpt (priority 10) so schema {{post_excerpt}} and get_the_excerpt() expand frl_* shortcodes.
	add_filter(
		'get_the_excerpt',
		'frl_shortcode_apply_seo_excerpt',
		11,
		1
	);

	add_filter(
		'the_seo_framework_title_from_custom_field',
		'apply_shortcodes',
		10,
		1
	);

	add_filter(
		'the_seo_framework_title_from_generation',
		'apply_shortcodes',
		10,
		1
	);

	add_filter(
		'the_seo_framework_custom_field_description',
		'frl_shortcode_apply_excerpt',
		10,
		1
	);

	// Preserve shortcodes during TSF excerpt extraction so frl_* shortcodes
	// survive until frl_shortcode_apply_seo_excerpt() expands them and strips the rest.
	add_filter(
		'the_seo_framework_allow_excerpt_shortcode_tags',
		'__return_true'
	);

	add_filter(
		'the_seo_framework_description_excerpt',
		'frl_shortcode_apply_seo_excerpt',
		10,
		1
	);

	add_filter(
		'the_seo_framework_generated_description',
		'frl_shortcode_apply_seo_excerpt',
		10,
		1
	);

	add_filter(
		'the_seo_framework_meta_render_data',
		'frl_shortcode_apply_tsf_render_data',
		20,
		1
	);

	// Register shortcodes.
	add_shortcode( 'frl', 'frl_shortcode_translation' );
	add_shortcode( 'frl_lang', 'frl_shortcode_language' );
	add_shortcode( 'frl_meta', 'frl_shortcode_meta' );
	add_shortcode( 'frl_repeater', 'frl_shortcode_repeater' );
	add_shortcode( 'frl_meta_rel', 'frl_shortcode_meta_rel' );
	add_shortcode( 'frl_permalink', 'frl_shortcode_permalink' );
	add_shortcode( 'frl_slug', 'frl_shortcode_slug' );
	add_shortcode( 'frl_user_meta', 'frl_shortcode_user_meta' );
	add_shortcode( 'frl_category_link', 'frl_shortcode_category_link' );

	// Breadcrumbs
	add_shortcode( 'frl_breadcrumbs', 'frl_shortcode_breadcrumbs' );
	add_shortcode( FRL_PREFIX . '_langswitcher', 'frl_shortcode_langswitcher' );
	add_shortcode( FRL_PREFIX . '_readtime', 'frl_shortcode_readtime' );
	add_shortcode( FRL_PREFIX . '_featured', 'frl_shortcode_featured_image' );
	add_shortcode( FRL_PREFIX . '_year', 'frl_shortcode_current_year' );
	// Excerpt output
	add_shortcode( FRL_PREFIX . '_excerpt', 'frl_shortcode_excerpt' );
}

/**
	* Fast-fail-guarded shortcode pass for render_block.
	*
	* All plugin shortcode tags start with the FRL_PREFIX ('frl'), so a cheap
	* str_contains() check on '[' . FRL_PREFIX skips the full do_shortcode()
	* parser for the vast majority of blocks that contain no plugin shortcode.
	*
	* @param string $block_content Rendered block HTML.
	* @param array  $block         Block data array.
	* @return string Possibly shortcode-processed block content.
	*/
function frl_maybe_apply_shortcodes_block( $block_content, $block ) {
	if ( ! is_string( $block_content ) ) {
		return $block_content;
	}

	// Synced Pattern blocks (core/block): process any shortcode bracket.
	if ( isset( $block['blockName'] ) && 'core/block' === $block['blockName'] ) {
		if ( str_contains( $block_content, '[' ) ) {
			return apply_shortcodes( $block_content );
		}
		return $block_content;
	}

	// All other blocks: only process frl_ prefixed shortcodes.
	if ( ! str_contains( $block_content, '[' . FRL_PREFIX ) ) {
		return $block_content;
	}
	return apply_shortcodes( $block_content );
}

/**
	* [frl] - Translates the enclosed content using the translation service.
	*
	* @param array       $atts    Shortcode attributes.
	* @param string|null $content Content to be translated.
	* @return string Translated content or empty string.
	*/
function frl_shortcode_translation( $atts, $content = null ) {
	if ( empty( $content ) ) {
		return '';
	}
	return frl_get_translation( $content );
}

/**
 * [frl_year] - Returns the current four-digit year.
 *
 * @return string Current year.
 */
function frl_shortcode_current_year() {
	return current_time( 'Y' );
}

/**
 * [frl_readtime] - Calculates and renders the estimated reading time of the post.
 *
 * @param array $atts Attributes: words_per_min (int), prefix (string), postfix (string).
 * @return string Formatted reading time HTML.
 */
function frl_shortcode_readtime( $atts ) {
	global $post;
	if ( ! $post ) {
		return '';
	}

	// Include translation_version: this shortcode's output embeds frl_get_translation()
	// results (prefix/postfix), so the cache key must invalidate when string translations
	// change, not only when the post itself is saved.
	$translation_version = frl_get_option( 'translation_version' ) ?: 1;
	// serialize() is cache-key fingerprinting (pre-lookup), NOT data serialization
	// for storage. It runs before frl_cache_remember() to build the unique lookup
	// key — not inside the callback, so it executes on both hits and misses by
	// design. json_encode() would be ~5 % faster for simple attr arrays but the
	// difference is negligible; serialize() preserves PHP type fidelity if attrs
	// ever include objects.
	$cache_key = "readtime_{$post->ID}_" . md5( serialize( $atts ) ) . '_v' . frl_get_post_cache_version( $post->ID ) . '_tv' . $translation_version;

	return frl_cache_remember(
		'shortcodes',
		$cache_key,
		function () use ( $post, $atts ) {
			$a = shortcode_atts(
				array(
					'words_per_min' => 275,
					'prefix'        => '',
					'postfix'       => __( 'min read', FRL_NAME ),
				),
				$atts,
				'frl_readtime'
			);

			$content = wp_strip_all_tags( $post->post_content );
			if ( empty( $content ) ) {
				return '';
			}

			$wpm = (int) $a['words_per_min'];
			if ( $wpm < 1 ) {
				$wpm = 275;
			}
			$words = frl_count_words( $content );
			$mins  = max( 1, round( $words / $wpm ) );

			$prefix  = wp_kses_post( frl_get_translation( $a['prefix'] ) );
			$postfix = frl_get_translation( $a['postfix'] );

			return '<span class="reading-time">'
			. ( $prefix ? $prefix . ' ' : '' )
			. $mins
			. ( $postfix ? ' ' . $postfix : '' )
			. '</span>';
		}
	);
}

/**
 * [frl_lang] - Displays the enclosed content only if the current language matches the specified one.
 *
 * @param array       $atts    Attributes: lang (string).
 * @param string|null $content Content to display.
 * @return string Rendered content or empty string.
 */
function frl_shortcode_language( $atts, $content = null ) {
	$a = shortcode_atts( array( 'lang' => '' ), $atts );
	if ( empty( $a['lang'] ) || empty( $content ) ) {
		return '';
	}
	return $a['lang'] === frl_get_language() ? do_shortcode( $content ) : '';
}

/**
 * [frl_langswitcher] - Renders the Polylang language switcher as flags or a dropdown.
 *
 * @param array $atts Attributes: exclude (comma-separated slugs), dropdown (0|1).
 * @return string HTML for the language switcher.
 */
function frl_shortcode_langswitcher( $atts = array() ) {
	// Early exit if multilingual support (Polylang) is not available
	if ( ! frl_multilingual_function_exists( 'pll_the_languages' ) ) {
		return '';
	}

	// Single source of truth for switcher defaults.
	$args = FRL_LANGSWITCHER_ARGS;

	// Hidden-language slugs from the constant (comma/newline separated; '' or 0 = none).
	$const_exclude  = array();
	$const_hide_raw = (string) $args['hide_languages'];
	if ( trim( $const_hide_raw ) !== '' ) {
		foreach ( preg_split( '/[,\r\n]+/', $const_hide_raw ) as $slug ) {
			$slug = sanitize_key( trim( $slug ) );
			if ( $slug !== '' ) {
				$const_exclude[] = $slug;
			}
		}
		$const_exclude = array_values( array_unique( $const_exclude ) );
	}

	// Optional shortcode-level overrides
	$a             = shortcode_atts(
		array(
			'exclude'  => ! empty( $const_exclude ) ? implode( ',', $const_exclude ) : '',
			'dropdown' => '', // '' = use default, '1' = dropdown, '0' = flags
		),
		$atts,
		'frl_langswitcher'
	);
	$exclude_slugs = array_values( array_filter( array_map( 'sanitize_key', array_map( 'trim', explode( ',', (string) $a['exclude'] ) ) ) ) );

	$object_id        = get_queried_object_id();
	$queried          = get_queried_object();
	$dropdown_enabled = $a['dropdown'] !== ''
		? filter_var( $a['dropdown'], FILTER_VALIDATE_BOOLEAN )
		: (bool) $args['dropdown'];
	$cache_key        = '';
	$switcher_variant = 'langswitcher_' . ( $dropdown_enabled ? 'dd' : 'fl' );
	if ( $object_id > 0 ) {
		// Kind + versioned suffix: a post and a term can share an ID.
		$cache_key = frl_generate_cache_key( $switcher_variant, frl_shortcode_object_kind( $queried ) . $object_id, ltrim( frl_shortcode_object_version( $queried, $object_id ), '_' ) );
	} elseif ( is_front_page() && ! is_paged() && ! is_search() ) {
		// Posts-index front page: the links are the plain per-language home URLs.
		$cache_key = $switcher_variant . '_home';
	}

	// show_flags=0 avoids Polylang rendering unused base64 PNGs.
	// Drop 'dropdown' — deprecated in Polylang 3.9 (emits a "Deprecated argument" notice)
	// and inert under raw=1. Drop 'hide_languages' — plugin-internal, not a
	// Polylang arg; the shortcode applies it via the exclude list below.
	$raw_args = FRL_LANGSWITCHER_ARGS;
	unset( $raw_args['dropdown'], $raw_args['hide_languages'] );
	$raw_args['raw']        = 1;
	$raw_args['show_flags'] = 0;

	$build_elements = function () use ( $raw_args ) {
		/** @disregard P1010 Undefined type */
		$elements = pll_the_languages( $raw_args );
		if ( ! is_array( $elements ) || empty( $elements ) ) {
			return null;
		}
		return $elements;
	};

	// Views without a stable object (search, 404, archives) are not cached.
	$elements = $cache_key !== '' ? frl_cache_remember( 'shortcodes', $cache_key, $build_elements ) : $build_elements();

	if ( empty( $elements ) || ! is_array( $elements ) ) {
		return '';
	}

	// Apply hide_current (not in dropdown mode — dropdown always shows current as selected)
	if ( ! empty( $args['hide_current'] ) && ! $dropdown_enabled ) {
		$elements = array_filter(
			$elements,
			function ( $el ) {
				return empty( $el['current_lang'] );
			}
		);
	}

	// Apply hide_if_no_translation
	if ( ! empty( $args['hide_if_no_translation'] ) ) {
		$elements = array_filter(
			$elements,
			function ( $el ) {
				return empty( $el['no_translation'] );
			}
		);
	}

	// Apply slug exclusions (from option + shortcode)
	if ( ! empty( $exclude_slugs ) ) {
		$elements = array_filter(
			$elements,
			function ( $el ) use ( $exclude_slugs ) {
				return ! in_array( $el['slug'], $exclude_slugs, true );
			}
		);
	}

	if ( empty( $elements ) ) {
		return '';
	}

	if ( $dropdown_enabled ) {
		return frl_langswitcher_build_dropdown( $elements );
	}

	return frl_langswitcher_build_list( $elements );
}

/**
 * Builds language switcher list HTML from raw Polylang elements.
 *
 * Mirrors PLL_Walker_List output exactly, adding a title attribute to each <a> tag
 * with the native language name for accessibility and SEO.
 *
 * @since 5.8.1
 *
 * @param array $elements Raw language elements from pll_the_languages( [ 'raw' => 1 ] ).
 * @return string HTML <li> items wrapped in <div class="widget_polylang"><ul>…</ul></div>.
 */
function frl_langswitcher_build_list( array $elements ): string {
	$items = '';
	foreach ( $elements as $el ) {
		$native_name = frl_get_language_label( $el['slug'] );

		$link_atts = sprintf(
			'lang="%1$s" hreflang="%1$s" href="%2$s"',
			esc_attr( $el['locale'] ),
			esc_url( $el['url'] )
		);

		if ( ! empty( $el['link_classes'] ) ) {
			$link_atts .= sprintf( ' class="%s"', esc_attr( implode( ' ', $el['link_classes'] ) ) );
		}
		if ( ! empty( $el['current_lang'] ) ) {
			$link_atts .= ' aria-current="true"';
		}
		if ( $native_name !== '' ) {
			$link_atts .= sprintf( ' title="%s"', esc_attr( $native_name ) );
		}

		$flag = frl_langswitcher_inline_flag( $el['slug'], $native_name );

		$items .= sprintf(
			"\t<li class=\"%1\$s\"><a %2\$s>%3\$s</a></li>\n",
			esc_attr( implode( ' ', $el['classes'] ) ),
			$link_atts,
			$flag
		);
	}

	return sprintf( '<div class="widget_polylang lang-switcher-flags"><ul>%s</ul></div>', $items );
}

/**
 * Returns an inline SVG flag for the given language slug.
 *
 * Reads the SVG file from FRL_LANGSWITCHER_FLAGS_DIR, injects accessibility
 * attributes (role="img", <title>), and caches the result per-request.
 *
 * @since 5.8.1
 *
 * @param string $slug Language slug (e.g., 'en', 'ru').
 * @param string $name Native language name for the SVG <title>.
 * @return string Inline SVG markup, or empty string if the file doesn't exist.
 */
function frl_langswitcher_inline_flag( string $slug, string $name ): string {
	static $cache = array();

	if ( array_key_exists( $slug, $cache ) ) {
		return $cache[ $slug ];
	}

	$file = FRL_LANGSWITCHER_FLAGS_DIR . '/' . $slug . '.svg';
	if ( ! is_readable( $file ) ) {
		$cache[ $slug ] = '';
		return '';
	}

	$svg = file_get_contents( $file );
	if ( $svg === false ) {
		$cache[ $slug ] = '';
		return '';
	}

	// Inject accessibility: role for screen readers, <title> for the accessible name.
	$title_id = 'fl-' . $slug;
	$svg      = str_replace( '<svg', '<svg role="img" aria-labelledby="' . $title_id . '"', $svg );
	if ( str_contains( $svg, '<title>' ) ) {
		$svg = preg_replace( '/<title>.*?<\/title>/', '<title id="' . $title_id . '">' . esc_html( $name ) . '</title>', $svg );
	} else {
		$svg = str_replace( '</svg>', '<title id="' . $title_id . '">' . esc_html( $name ) . '</title></svg>', $svg );
	}

	$cache[ $slug ] = $svg;
	return $svg;
}

/**
 * Builds language switcher dropdown HTML from raw Polylang elements.
 *
 * Mirrors PLL_Walker_Dropdown output exactly, including the inline <script> for
 * language switching. Option text displays the language slug ($el['slug']). Each
 * <option> receives a title attribute
 * with the native language name.
 *
 * @since 5.8.1
 *
 * @param array $elements Raw language elements from pll_the_languages( [ 'raw' => 1 ] ).
 * @return string HTML <select> element with inline <script>.
 */
function frl_langswitcher_build_dropdown( array $elements ): string {
	static $instance = 0;
	$name            = 'lang_choice_' . ( ++$instance );

	$options = '';
	foreach ( $elements as $el ) {
		$native_name = frl_get_language_label( $el['slug'] );

		$data_lang = wp_json_encode(
			array(
				'id'   => $el['id'],
				'name' => $native_name,
				'slug' => $el['slug'],
				'dir'  => $el['is_rtl'] ?? '',
			)
		);

		$selected  = ! empty( $el['current_lang'] ) ? ' selected="selected"' : '';
		$lang_attr = ! empty( $el['locale'] ) ? sprintf( ' lang="%s"', esc_attr( $el['locale'] ) ) : '';

		$options .= sprintf(
			"\t" . '<option value="%1$s"%2$s%3$s data-lang="%4$s" title="%5$s">%6$s</option>' . "\n",
			esc_url( $el['url'] ),
			$lang_attr,
			$selected,
			esc_html( $data_lang ),
			esc_attr( $native_name ),
			esc_html( $el['slug'] )
		);
	}

	$output = sprintf(
		'<select name="%1$s" id="%1$s" class="pll-switcher-select lang-switcher-dropdown">' . "\n" . '%2$s' . "\n" . '</select>' . "\n",
		esc_attr( $name ),
		$options
	);

	$output .= sprintf(
		'<script%1$s>
					document.getElementById( "%2$s" ).addEventListener( "change", function ( event ) { location.href = event.currentTarget.value; } )
				</script>',
		current_theme_supports( 'html5', 'script' ) ? '' : ' type="text/javascript"',
		esc_js( $name )
	);

	return $output;
}

/**
 * [frl_featured] - Returns the URL of the post's featured image.
 *
 * @param array $atts Attributes: size (string, default 'full').
 * @return string Image URL or empty string.
 */
function frl_shortcode_featured_image( $atts ) {
	global $post;
	if ( ! $post ) {
		return '';
	}

	$size      = shortcode_atts( array( 'size' => 'full' ), $atts )['size'];
	$cache_key = "featured_{$post->ID}_{$size}_v" . frl_get_post_cache_version( $post->ID );

	return frl_cache_remember(
		'shortcodes',
		$cache_key,
		function () use ( $post, $size ) {
			$url = get_the_post_thumbnail_url( $post->ID, $size );
			return $url ? esc_url( $url ) : '';
		}
	);
}

/**
 * [frl_meta] - Displays a custom field value for the current post.
 *
 * @param array $atts Attributes: field (required), select (selector for complex values), default (fallback).
 * @return string Meta value or default.
 */
function frl_shortcode_meta( $atts ) {
	global $post;
	if ( ! $post || ! is_a( $post, 'WP_Post' ) ) {
		return '';
	}
	$a        = shortcode_atts(
		array(
			'field'   => '',
			'select'  => ':first',
			'default' => '',
		),
		$atts,
		'frl_meta'
	);
	$meta_key = sanitize_key( $a['field'] );
	if ( empty( $meta_key ) ) {
		return '';
	}

	// Normalize selectors
	$selectors = array_values(
		array_filter(
			array_map( 'trim', explode( '|', (string) $a['select'] ) ),
			function ( $s ) {
				return $s !== '';
			}
		)
	);
	if ( empty( $selectors ) ) {
		$selectors = array( ':first' ); }

	$default_value = (string) $a['default'];
	$cache_key     = 'meta_' . $post->ID . '_' . $meta_key . '_' . md5( implode( '|', $selectors ) . '|' . $default_value ) . '_v' . frl_get_post_cache_version( $post->ID ) . '_tv' . ( frl_get_option( 'translation_version' ) ?: 1 );
	return frl_cache_remember(
		'shortcodes',
		$cache_key,
		function () use ( $post, $meta_key, $selectors, $default_value ) {
			$raw   = frl_get_post_meta( $post->ID, $meta_key, true );
			$value = frl_coerce_to_string( $raw, $selectors );
			if ( $value === '' ) {
				return $default_value;
			}
			return do_shortcode( $value );
		}
	);
}

/**
 * [frl_repeater] - Displays a subfield value from a repeater row.
 *
 * Works with ACPT (columnar) and SCF/ACF (row-indexed) repeater formats transparently.
 *
 * @param array $atts Attributes: field (required), index (required), subfield (required), default (fallback).
 * @return string Subfield value or default.
 */
function frl_shortcode_repeater( $atts ) {
	global $post;
	if ( ! $post || ! is_a( $post, 'WP_Post' ) ) {
		return '';
	}

	$a = shortcode_atts(
		array(
			'field'    => '',
			'index'    => '0',
			'subfield' => '',
			'default'  => '',
			'format'   => '',
			'from'     => '',
			'to'       => '',
			'round'    => '',
		),
		$atts,
		'frl_repeater'
	);

	$field    = sanitize_key( $a['field'] );
	$index    = (int) $a['index'];
	$subfield = sanitize_key( $a['subfield'] );
	$default  = (string) $a['default'];
	$format   = sanitize_key( $a['format'] );
	$from     = strtoupper( trim( (string) $a['from'] ) );
	$to       = strtoupper( trim( (string) $a['to'] ) );
	$round    = $a['round'] !== '' ? (int) $a['round'] : null;

	if ( empty( $field ) || $index < 0 || empty( $subfield ) ) {
		return '';
	}

	$fx_suffix = '';
	if ( $from !== '' && $to !== '' && function_exists( 'frl_currency_get_rate_hash' ) ) {
		$fx_suffix = 'fx_' . $from . '_' . $to . '_' . ( $round !== null ? (string) $round : 'def' ) . '_' . frl_currency_get_rate_hash();
	}

	$cache_key = frl_generate_cache_key( 'repeater', (string) $post->ID, $field, (string) $index, $subfield, $format, $fx_suffix, 'd' . md5( $default ), 'v' . frl_get_post_cache_version( $post->ID ) );
	return frl_cache_remember(
		'shortcodes',
		$cache_key,
		function () use ( $post, $field, $index, $subfield, $default, $format, $from, $to, $round ) {
			$value = frl_get_repeater_field( $post->ID, $field, $index, $subfield );
			if ( $value === null || $value === '' ) {
				return $default;
			}
			if ( is_array( $value ) ) {
				return frl_format_repeater_list( $value, $format !== '' ? $format : 'comma' );
			}
			if ( $from !== '' && $to !== '' && function_exists( 'frl_convert_currency' ) ) {
				$converted = frl_convert_currency( $value, $from, $to, $round );
				return $converted !== null ? (string) $converted : $default;
			}
			return $value;
		}
	);
}

/**
 * Formats a repeater subfield array as HTML with CSS classes.
 *
 * When $format is 'list', outputs a <ul> with frl-repeater-list class
 * and indexed frl-repeater-item-N classes on each <li>.
 * Otherwise outputs a <span> with frl-repeater-comma class and comma-separated items.
 *
 * @since 5.8.2
 *
 * @param array  $value  The array value to format.
 * @param string $format 'comma' (default) or 'list'.
 * @return string Formatted HTML, or empty string if no items.
 */
function frl_format_repeater_list( array $value, string $format ): string {
	// Flatten nested arrays and filter empty values
	$items = array();
	array_walk_recursive(
		$value,
		function ( $v ) use ( &$items ) {
			if ( $v !== null && $v !== '' ) {
				$items[] = esc_html( (string) $v );
			}
		}
	);

	if ( empty( $items ) ) {
		return '';
	}

	if ( $format === 'list' ) {
		$lis = '';
		foreach ( $items as $i => $item ) {
			$lis .= sprintf(
				'<li class="frl-repeater-item frl-repeater-item-%d"><span></span>%s</li>',
				$i,
				$item
			);
		}
		return '<ul class="frl-repeater-list">' . $lis . '</ul>';
	}

	// Default: comma-separated
	return '<span class="frl-repeater-comma">' . implode( ', ', $items ) . '</span>';
}

/**
 * [frl_meta_rel] - Displays values from a relational meta field (array of post IDs).
 *
 * @param array $atts Attributes: field (required), index (0 or 'all'), output ('title'|'id'|'permalink'|'slug'), sep (separator), anchor (fragment), id (source post ID).
 * @return string Rendered relational data.
 */
function frl_shortcode_meta_rel( $atts ) {
	global $post;

	$a = shortcode_atts(
		array(
			'field'  => '',
			'index'  => '0',   // 0-based index or 'all'
			'output' => 'title', // 'title' | 'id' | 'permalink' | 'slug'
			'sep'    => ', ',
			'anchor' => '',     // '' | 'cpt'|'service'|'current' | literal string
			'id'     => '',     // Optional: source post ID for reading meta
		),
		$atts,
		'frl_meta_rel'
	);

	$field = sanitize_key( $a['field'] );
	if ( empty( $field ) ) {
		return '';
	}

	// Determine source post ID
	$target_post_id = 0;
	if ( $a['id'] !== '' && ctype_digit( (string) $a['id'] ) ) {
		$target_post_id = (int) $a['id'];
	} else {
		$target_post_id = frl_get_current_post_id();
	}
	if ( $target_post_id <= 0 ) {
		return '';
	}

	// The anchor fragment of cpt|service|current|post comes from the global post.
	$anchor_post = 0;
	if ( 'permalink' === sanitize_key( $a['output'] ) && in_array( strtolower( trim( (string) $a['anchor'] ) ), array( 'cpt', 'service', 'current', 'post' ), true ) && is_object( $post ) && isset( $post->ID ) ) {
		$anchor_post = (int) $post->ID;
	}

	// serialize() is cache-key fingerprinting (pre-lookup), NOT data
	// serialization for storage — see frl_shortcode_readtime() for rationale.
	$anchor_version = $anchor_post > 0 ? frl_get_post_cache_version( $anchor_post ) : 0;
	$cache_key      = 'meta_rel_' . $target_post_id . '_' . $field . '_' . md5(
		serialize(
			array(
				(string) $a['index'],
				(string) $a['output'],
				(string) $a['sep'],
				(string) $a['anchor'],
				$anchor_post,
				$anchor_version,
			)
		)
	) . '_v' . frl_get_post_cache_version( $target_post_id );

	return frl_cache_remember(
		'shortcodes',
		$cache_key,
		function () use ( $target_post_id, $field, $a, $post ) {
			$raw = frl_get_post_meta( $target_post_id, $field, true );
			if ( empty( $raw ) ) {
				return '';
			}

			$ids = frl_extract_relation_ids( $raw );
			if ( empty( $ids ) ) {
				return '';
			}

			$output    = sanitize_key( $a['output'] );
			$sep       = (string) $a['sep'];
			$wrap_span = ( strtolower( trim( $sep ) ) === 'span' );

			// Prepare optional anchor fragment
			$anchor_fragment = '';
			$anchor_raw      = trim( (string) $a['anchor'] );
			if ( $output === 'permalink' && $anchor_raw !== '' ) {
				$anchor_key = strtolower( $anchor_raw );
				if ( in_array( $anchor_key, array( 'cpt', 'service', 'current', 'post' ), true ) ) {
					if ( is_object( $post ) && isset( $post->ID ) ) {
						$slug = (string) get_post_field( 'post_name', (int) $post->ID );
						if ( $slug !== '' ) {
							$anchor_fragment = '#' . sanitize_title( $slug );
						}
					}
				} else {
					$anchor_fragment = '#' . sanitize_title( $anchor_raw );
				}
			}

			$render_one = function ( int $id ) use ( $output, $anchor_fragment ) {
				if ( $output === 'id' ) {
					return (string) $id;
				}
				if ( $output === 'slug' ) {
					$slug = (string) get_post_field( 'post_name', $id );
					return $slug !== '' ? esc_html( $slug ) : '';
				}
				if ( $output === 'permalink' ) {
					$url = get_permalink( $id );
					if ( ! $url ) {
						return '';
					}
					// Append anchor if provided
					if ( $anchor_fragment !== '' && strpos( $url, '#' ) === false ) {
						$url .= $anchor_fragment;
					}
					return esc_url( $url );
				}
				$title = get_the_title( $id );
				return $title !== '' ? esc_html( $title ) : '';
			};

			$index_raw = strtolower( (string) $a['index'] );
			if ( $index_raw === 'all' ) {
				$pieces = array();
				foreach ( $ids as $id ) {
					$val = $render_one( $id );
					if ( $val !== '' ) {
						$pieces[] = $wrap_span ? ( '<span>' . $val . '</span>' ) : $val;
					}
				}
				if ( ! $pieces ) {
					return '';
				}
				return $wrap_span ? implode( '', $pieces ) : implode( $sep, $pieces );
			}

			$i = (int) $a['index'];
			if ( $i < 0 || $i >= count( $ids ) ) {
				return '';
			}
			$single = $render_one( $ids[ $i ] );
			if ( $single === '' ) {
				return '';
			}
			return $wrap_span ? ( '<span>' . $single . '</span>' ) : $single;
		}
	);
}

/**
 * [frl_user_meta] - Displays metadata for the post author.
 *
 * @param array       $atts    Attributes: field (meta key), select (selector), default (fallback).
 * @param string|null $content Optional field name provided as content.
 * @return string User meta value.
 */
function frl_shortcode_user_meta( $atts, $content = null ) {
	$field_from_content = trim( wp_strip_all_tags( $content ?? '' ) );
	$a                  = shortcode_atts(
		array(
			'field'   => '',
			'select'  => ':first',
			'default' => '',
		),
		$atts,
		'frl_user_meta'
	);

	$field = ! empty( $a['field'] ) ? $a['field'] : $field_from_content;
	if ( $field === '' ) {
		$field = 'display_name';
	}

	$raw       = get_the_author_meta( sanitize_key( $field ) );
	$selectors = array_values(
		array_filter(
			array_map( 'trim', explode( '|', (string) $a['select'] ) ),
			function ( $s ) {
				return $s !== '';
			}
		)
	);
	if ( empty( $selectors ) ) {
		$selectors = array( ':first' ); }
	$value = frl_coerce_to_string( $raw, $selectors );

	if ( $value === '' ) {
		return esc_html( (string) $a['default'] );
	}
	return esc_html( $value );
}

/**
 * [frl_excerpt] - Displays the excerpt of a specified or current post.
 *
 * @param array $atts Attributes: id (post ID).
 * @return string Post excerpt.
 */
function frl_shortcode_excerpt( $atts ) {
	global $post;

	$a = shortcode_atts( array( 'id' => 0 ), $atts, 'frl_excerpt' );

	// Determine target post ID
	$post_id = (int) $a['id'];
	if ( ! $post_id ) {
		$post_id = frl_get_current_post_id();
	}

	if ( ! $post_id ) {
		return '';
	}

	$cache_key = "excerpt_post_{$post_id}_v" . frl_get_post_cache_version( $post_id ) . '_tv' . ( frl_get_option( 'translation_version' ) ?: 1 );

	return frl_cache_remember(
		'shortcodes',
		$cache_key,
		function () use ( $post_id ) {
			$excerpt = trim( get_the_excerpt( $post_id ) );
			return $excerpt ? apply_shortcodes( $excerpt ) : '';
		}
	);
}

/**
 * [frl_permalink] - Returns a translated permalink for a given slug or post ID.
 *
 * @param array       $atts    Attributes: id (slug or ID), anchor (fragment).
 * @param string|null $content Optional slug provided as content.
 * @return string Translated URL.
 */
function frl_shortcode_permalink( $atts, $content = null ) {
	$a = shortcode_atts(
		array(
			'id'     => '',
			'anchor' => '',
		),
		$atts,
		'frl_permalink'
	);

	// Backward-compatible: prefer content when provided; otherwise use id attribute.
	// Numeric IDs must be checked BEFORE the generic non-empty check below, since
	// ctype_digit(...) is a strict subset of !empty($a['id']) — checking the generic
	// case first would make this numeric-ID branch permanently unreachable.
	$raw     = '';
	$post_id = null;
	if ( ! empty( $content ) ) {
		$raw = trim( wp_strip_all_tags( $content ) );
	} elseif ( ! empty( $a['id'] ) && ctype_digit( (string) $a['id'] ) ) {
		$post_id = (int) $a['id'];
	} elseif ( ! empty( $a['id'] ) ) {
		$raw = trim( (string) $a['id'] );
	} else {
		// Default: current post permalink
		$post_id = frl_get_current_post_id();
	}

	// Unified post-ID permalink resolution for both numeric-ID and default branches.
	if ( $post_id !== null ) {
		if ( $post_id <= 0 ) {
			return '#';
		}
		$curr_cache_key = 'permalink_id' . $post_id . '_v' . frl_get_post_cache_version( $post_id );
		$permalink      = frl_cache_remember(
			'shortcodes',
			$curr_cache_key,
			function () use ( $post_id ) {
				$url = get_permalink( $post_id );
				return $url ? $url : '#';
			}
		);
		if ( ! empty( $a['anchor'] ) && ! str_contains( $permalink, '#' ) ) {
			$permalink .= '#' . sanitize_title( (string) $a['anchor'] );
		}
		return esc_url( $permalink );
	}

	$link_parts = explode( '#', $raw, 2 );
	$slug_part  = $link_parts[0];

	$cache_key = frl_build_cache_key( $slug_part, 'permalink' ) . '_tv' . ( frl_get_option( 'translation_version' ) ?: 1 );
	$permalink = frl_shortcode_cached_lookup(
		$cache_key,
		function () use ( $slug_part ) {
			return frl_get_translation_permalink( $slug_part );
		}
	);

	if ( isset( $link_parts[1] ) && $link_parts[1] !== '' ) {
		$permalink = frl_sc_append_anchor( $permalink, $link_parts[1] );
	} elseif ( ! empty( $a['anchor'] ) ) {
		$permalink = frl_sc_append_anchor( $permalink, (string) $a['anchor'] );
	}
	return esc_url( $permalink );
}

/**
 * [frl_slug] - Returns the translated slug of a post.
 *
 * @param array $atts Attributes: id (slug or post ID).
 * @return string Translated slug.
 */
function frl_shortcode_slug( $atts ) {
	$a           = shortcode_atts( array( 'id' => '' ), $atts, 'frl_slug' );
	$id_attr_raw = trim( (string) $a['id'] );
	$pid_attr    = 0;

	// Single id attribute can be numeric (post ID) or slug
	if ( $id_attr_raw !== '' && ctype_digit( $id_attr_raw ) ) {
		$pid_attr    = (int) $id_attr_raw;
		$id_attr_raw = '';
	}

	if ( $pid_attr > 0 || $id_attr_raw === '' ) {
		$target_post_id = $pid_attr > 0 ? $pid_attr : frl_get_current_post_id();
		if ( $target_post_id <= 0 ) {
			return '';
		}
		$slug = (string) get_post_field( 'post_name', $target_post_id );
		return $slug !== '' ? esc_html( $slug ) : '';
	}

	$slug_to_translate = $id_attr_raw;

	// Fast path only in the authored source language; still return only the trailing slug segment.
	$source_lang  = defined( 'FRL_TRANSLATOR_SOURCE_LANG' ) ? FRL_TRANSLATOR_SOURCE_LANG : 'en';
	$current_lang = frl_get_language();

	if ( $current_lang === $source_lang ) {
		$trimmed = trim( $slug_to_translate, '/' );
		$parts   = explode( '/', $trimmed );
		return esc_html( end( $parts ) );
	}

	// Use a hash for hierarchical paths to avoid collisions (slashes get stripped by sanitize_key)
	$cache_key = frl_build_cache_key( $slug_to_translate, 'slug' ) . '_tv' . ( frl_get_option( 'translation_version' ) ?: 1 );

	$translated_slug = frl_shortcode_cached_lookup(
		$cache_key,
		function () use ( $slug_to_translate ) {
			$url = frl_get_translation_permalink( $slug_to_translate );
			if ( $url === '' || $url === '#' ) {
				// Fallback: search hierarchical posts by name when only child segment is provided
				$lang  = frl_get_language();
				$posts = get_posts(
					array(
						'post_type'   => get_post_types(
							array(
								'public'       => true,
								'hierarchical' => true,
							)
						),
						'name'        => $slug_to_translate,
						'post_status' => 'publish',
						'numberposts' => 1,
						'lang'        => $lang,
					)
				);
				if ( ! empty( $posts ) ) {
					$url = get_permalink( $posts[0]->ID ) ?: '';
				}
				if ( $url === '' || $url === '#' ) {
					return '';
				}
			}

			$path = (string) parse_url( $url, PHP_URL_PATH );
			if ( $path === '' ) {
				$path = $url;
			}
			$path = rtrim( $path, '/' );
			if ( $path === '' ) {
				return '';
			}
			$segments = explode( '/', $path );
			$last     = (string) end( $segments );
			if ( $last === '' ) {
				return '';
			}
			$segment = trim( rawurldecode( $last ), '/' );
			if ( $segment === '' ) {
				return '';
			}
			return $segment;
		}
	);

	return $translated_slug !== '' ? esc_html( $translated_slug ) : '';
}

/**
 * [frl_category_link] - Returns the translated permalink for a category.
 *
 * @param array       $atts    Shortcode attributes.
 * @param string|null $content Category slug or ID.
 * @return string Category URL.
 */
function frl_shortcode_category_link( $atts, $content = null ) {
	if ( empty( $content ) ) {
		return '';
	}
	$identifier = trim( wp_strip_all_tags( $content ) );
	$cache_key  = 'cat_link_' . md5( $identifier ) . '_tv' . ( frl_get_option( 'translation_version' ) ?: 1 );

	$link = frl_shortcode_cached_lookup(
		$cache_key,
		function () use ( $identifier ) {
			$term_id = 0;
			if ( frl_multilingual_function_exists( 'icl_object_id' ) && function_exists( 'icl_object_id' ) ) {
				$lang = frl_get_language();
				if ( is_numeric( $identifier ) ) {
					$term_id = icl_object_id( (int) $identifier, 'category', true, $lang );
				} else {
					$term = get_term_by( 'slug', sanitize_title( $identifier ), 'category' );
					if ( $term ) {
						$term_id = icl_object_id( $term->term_id, 'category', true, $lang );
					}
				}
			} elseif ( is_numeric( $identifier ) ) {
				$term_id = (int) $identifier;
			} else {
				$term    = get_term_by( 'slug', sanitize_title( $identifier ), 'category' );
				$term_id = $term ? $term->term_id : 0;
			}

			if ( $term_id && term_exists( $term_id, 'category' ) ) {
				return esc_url( get_category_link( $term_id ) );
			}
			return '';
		}
	);

	return (string) $link;
}

/**
 * [frl_breadcrumbs] - Renders a breadcrumb trail for the current page.
 *
 * @param array $atts Attributes: separator, class, home (bool), current (bool).
 * @return string Breadcrumbs HTML.
 */
function frl_shortcode_breadcrumbs( $atts ) {
	if ( is_front_page() ) {
		return '';
	}

	$a = shortcode_atts(
		array(
			'separator' => ' / ',
			'class'     => 'frl-breadcrumbs',
			'home'      => '1', // 1 to show Home link, 0 to hide
			'current'   => '1', // 1 to show current item, 0 to hide
		),
		$atts
	);

	$show_home    = filter_var( $a['home'], FILTER_VALIDATE_BOOLEAN );
	$show_current = filter_var( $a['current'], FILTER_VALIDATE_BOOLEAN );

	// Cache key must vary with object + language.
	$object_id = get_queried_object_id();

	// A post ID and a term ID can be equal, so the type must be part of the key.
	$queried     = get_queried_object();
	$object_kind = frl_shortcode_object_kind( $queried );

	// Include translation_version: the closure below calls frl_get_translation()
	// ('Jurisdictions') and frl_get_translation_permalink(), so the cache key must
	// invalidate when string translations change, not only when the post is saved.
	$version             = ( $object_id > 0 ) ? frl_shortcode_object_version( $queried, $object_id ) : '';
	$translation_version = frl_get_option( 'translation_version' ) ?: 1;
	// serialize() is cache-key fingerprinting (pre-lookup), NOT data
	// serialization for storage — see frl_shortcode_readtime() for rationale.
	$cache_key = 'breadcrumbs_' . $object_kind . $object_id . '_' .
			md5( serialize( array( $a['separator'], $a['class'], $show_home, $show_current ) ) ) . $version . '_tv' . $translation_version;

	return frl_cache_remember(
		'shortcodes',
		$cache_key,
		function () use ( $a, $show_home, $show_current ) {
			$links = array();

			// Home link (optional)
			if ( $show_home ) {
				$links[] = sprintf( '<a href="%s">%s</a>', esc_url( home_url( '/' ) ), esc_html__( 'Home', FRL_NAME ) );
			}

			if ( is_singular() ) {
				$post = get_queried_object();
				if ( ! $post ) {
					return '';
				}

				$ancestors = get_post_ancestors( $post );
				$ancestors = array_reverse( $ancestors );

				// Brand-specific breadcrumb items (e.g. PB Nova's 'service'/'jurisdiction'
				// CPT rules) are intentionally NOT hardcoded here — this shortcode is shared
				// across every brand deployment. Modules that need to inject extra items
				// hook into this filter instead (see modules/pbnova/pbnova.php).
				$links = apply_filters( 'frl_breadcrumbs_extra_items', $links, $post, $ancestors );

				foreach ( $ancestors as $ancestor_id ) {
					$links[] = sprintf( '<a href="%s">%s</a>', esc_url( get_permalink( $ancestor_id ) ), esc_html( get_the_title( $ancestor_id ) ) );
				}

				// Current item (optional)
				if ( $show_current ) {
					$links[] = esc_html( get_the_title( $post ) );
				}
			} elseif ( is_category() || is_tag() || is_tax() ) {
						$term = get_queried_object();
				if ( ! $term ) {
					return '';
				}

				$ancestors = get_ancestors( $term->term_id, $term->taxonomy );
				$ancestors = array_reverse( $ancestors );
				foreach ( $ancestors as $ancestor_id ) {
					$term_link = get_term_link( $ancestor_id, $term->taxonomy );
					$term_name = get_term_field( 'name', $ancestor_id, $term->taxonomy );
					if ( ! is_wp_error( $term_link ) && is_string( $term_link ) && ! is_wp_error( $term_name ) && is_string( $term_name ) ) {
						$links[] = sprintf( '<a href="%s">%s</a>', esc_url( $term_link ), esc_html( $term_name ) );
					}
				}

				if ( $show_current ) {
					$links[] = esc_html( $term->name );
				}
			}

			// Fallback for other views (archives, etc.) – skip empty or home-only nav.
			if ( empty( $links ) || ( count( $links ) <= 1 && $show_home ) ) {
				return '';
			}

			return sprintf( '<nav class="%s">%s</nav>', esc_attr( $a['class'] ), implode( esc_html( $a['separator'] ), $links ) );
		}
	);
}

/**
 * Helper to process shortcodes within an SEO excerpt.
 *
 * @param string $description The excerpt text.
 * @return string Processed text.
 */
function frl_shortcode_apply_excerpt( $description ) {
	return apply_shortcodes( $description );
}

/**
 * Expand only frl_* shortcodes in TSF auto-generated descriptions, then strip remaining shortcodes.
 *
 * @param string $text Raw excerpt or generated description.
 * @return string Processed description text.
 */
function frl_shortcode_apply_seo_excerpt( $text ) {
	if ( ! is_string( $text ) || '' === $text || ! str_contains( $text, '[' ) ) {
		return $text;
	}

	global $shortcode_tags;

	if ( is_array( $shortcode_tags ) && str_contains( $text, '[' . FRL_PREFIX ) ) {
		$frl_tags = array();
		foreach ( array_keys( $shortcode_tags ) as $tag ) {
			if ( FRL_PREFIX === $tag || str_starts_with( $tag, FRL_PREFIX . '_' ) ) {
				$frl_tags[] = $tag;
			}
		}

		if ( ! empty( $frl_tags ) ) {
			$pattern  = get_shortcode_regex( $frl_tags );
			$expanded = preg_replace_callback( "/$pattern/", 'do_shortcode_tag', $text );
			if ( is_string( $expanded ) ) {
				$text = $expanded;
				if ( str_contains( $text, '<' ) ) {
					$text = wp_strip_all_tags( $text );
				}
			}
		}
	}

	if ( str_contains( $text, '[' ) ) {
		$text = strip_shortcodes( $text );
	}

	return $text;
}

/**
 * Expand frl_* shortcodes in TSF custom social/meta tag render data (OG, Twitter, description).
 *
 * @param array $tags_render_data TSF meta tag render data array.
 * @return array Filtered render data.
 */
function frl_shortcode_apply_tsf_render_data( $tags_render_data ) {
	if ( ! is_array( $tags_render_data ) ) {
		return $tags_render_data;
	}

	foreach ( array( 'description', 'og:title', 'og:description', 'twitter:title', 'twitter:description' ) as $tag_id ) {
		if (
			isset( $tags_render_data[ $tag_id ]['attributes']['content'] ) &&
			is_string( $tags_render_data[ $tag_id ]['attributes']['content'] ) &&
			str_contains( $tags_render_data[ $tag_id ]['attributes']['content'], '[' . FRL_PREFIX )
		) {
			$tags_render_data[ $tag_id ]['attributes']['content'] = apply_shortcodes( $tags_render_data[ $tag_id ]['attributes']['content'] );
		}
	}

	return $tags_render_data;
}

/**

 * Appends a sanitized anchor fragment to a URL if not already present.
 *
 * @param string $url    The base URL.
 * @param string $anchor The anchor text.
 * @return string URL with anchor.
 */
function frl_sc_append_anchor( string $url, string $anchor ): string {
	if ( $anchor === '' || str_contains( $url, '#' ) ) {
		return $url;
	}
	return $url . '#' . sanitize_title( $anchor );
}

/**
 * Generates a standardized cache key for shortcode results.
 *
 * @param string $key  The base identifier.
 * @param string $type The key type (e.g., 'slug').
 * @return string Formatted cache key.
 */
function frl_build_cache_key( string $key, string $type = 'slug' ): string {
	// Hash paths: sanitize_key() strips '/', so 'services/faq' and 'servicesfaq' would collide.
	if ( $type === 'slug' || $type === 'permalink' ) {
		return $type . '_' . md5( $key );
	}
	return $type . '_' . sanitize_key( $key );
}

/**
 * Caches a shortcode lookup; misses expire in minutes so new content appears.
 *
 * @param string   $cache_key Cache key.
 * @param callable $lookup    Lookup returning a non-empty string when found.
 * @return string Found value, or '' when missing.
 */
function frl_shortcode_cached_lookup( string $cache_key, callable $lookup ): string {
	$value = frl_cache_remember(
		'shortcodes',
		$cache_key,
		function () use ( $cache_key, $lookup ) {
			$found = (string) $lookup();
			if ( '' !== $found ) {
				return $found;
			}
			// A missing target may be created soon: keep the miss for minutes, not the group TTL.
			frl_cache_set( 'shortcodes', $cache_key, '', 5 * MINUTE_IN_SECONDS );
			return null;
		}
	);

	return (string) $value;
}

/**
 * Returns the object kind of the queried object for cache keys.
 *
 * @param mixed $queried Result of get_queried_object().
 * @return string 't' (term), 'p' (post) or 'o' (other).
 */
function frl_shortcode_object_kind( $queried ): string {
	if ( $queried instanceof WP_Term ) {
		return 't';
	}
	return $queried instanceof WP_Post ? 'p' : 'o';
}

/**
 * Returns the cache-key version suffix for the queried object.
 *
 * Posts use the post version; terms hash their own loaded fields (no extra query).
 *
 * @param mixed $queried   Result of get_queried_object().
 * @param int   $object_id Queried object ID.
 * @return string Suffix starting with '_v', or '' for other objects.
 */
function frl_shortcode_object_version( $queried, int $object_id ): string {
	if ( $queried instanceof WP_Term ) {
		return '_v' . md5( $queried->name . '|' . $queried->slug . '|' . $queried->parent );
	}
	return $queried instanceof WP_Post ? '_v' . frl_get_post_cache_version( $object_id ) : '';
}

/**
 * Counts words in any script (letters/digits, with inner apostrophes or hyphens).
 *
 * @param string $text Plain text.
 * @return int Word count.
 */
function frl_count_words( string $text ): int {
	$count = preg_match_all( "/[\\p{L}\\p{N}\\p{M}]+(?:['’-][\\p{L}\\p{N}\\p{M}]+)*/u", $text );
	return false === $count ? str_word_count( $text ) : $count;
}
