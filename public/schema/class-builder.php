<?php
/**
 * Schema Generator
 *
 * Generic recursive builder that walks schema definition arrays
 * and produces Schema.org JSON-LD from post data.
 *
 * No hardcoded types — the @type comes from the data config.
 * No hardcoded property resolution — strings resolve via placeholder or field name.
 * Arrays with a 'repeater' key expand into repeated item arrays.
 * Arrays without 'repeater' are treated as nested sub-objects.
 *
 * NOTE: Output is handled by Frl_Schema_Orchestrator, not by a direct wp_head hook.
 * The functions below are pure builders — no side effects, no output.
 *
 * @package Fralenuvole
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ─── Generic Recursive Builder ───────────────────────────────────

/**
 * Build a Schema.org object from a definition array.
 *
 * Rules:
 *   - '@type'     → passed through as-is
 *   - 'repeater'  → key in an array triggers row expansion
 *   - 'source'    → data source for repeater ('acf' or 'acpt')
 *   - 'image'     → if '@source' => 'featured_image', built from thumbnail
 *   - Scalar      → resolved via frl_schema_resolve_value
 *   - Array       → recursed into (sub-object)
 *   - null/empty  → key omitted from output
 *
 * @param int   $post_id      Post ID.
 * @param array $def          Definition array from data file.
 * @param array $placeholders Pre-built placeholder map.
 * @return array|null Built schema array, or null if no content.
 */
function frl_schema_generator_build( ?int $post_id, array $def, ?array $placeholders = null ): ?array {
	if ( $placeholders === null ) {
		$placeholders = frl_schema_get_placeholders( $post_id );
	}
	$post_id = $post_id ?? 0;

	$result = array();

	foreach ( $def as $key => $value ) {
		// Skip structural keys
		if ( $key === 'source' || $key === '_if' || $key === '_requires' ) {
			continue;
		}

		// @type → pass through
		if ( $key === '@type' ) {
			$result[ $key ] = $value;
			continue;
		}

		// Array with 'repeater' → expand rows
		if ( is_array( $value ) && isset( $value['repeater'] ) ) {
			$items = frl_schema_generator_build_repeater( $post_id, $value, $placeholders );
			if ( ! empty( $items ) ) {
				$result[ $key ] = $items;
			}
			continue;
		}

		// @source special keys
		if ( is_array( $value ) && isset( $value['@source'] ) ) {
			$sub = frl_schema_generator_build_sourced( $post_id, $value, $placeholders );
			if ( $sub !== null ) {
				$result[ $key ] = $sub;
			}
			continue;
		}

		// Array → recurse as sub-object
		if ( is_array( $value ) ) {
			$sub = frl_schema_generator_build( $post_id, $value, $placeholders );
			if ( $sub !== null ) {
				$result[ $key ] = $sub;
			}
			continue;
		}

		// Scalar → resolve
		if ( is_string( $value ) && $value !== '' ) {
			$resolved = frl_schema_resolve_value( $post_id, $value, $placeholders );
			if ( $resolved !== null ) {
				$result[ $key ] = $resolved;
			}
			continue;
		}
	}

	// _requires check: if specified field is empty, skip entire schema
	if ( ! empty( $def['_requires'] ) && empty( $result[ $def['_requires'] ] ) ) {
		return null;
	}

	// Re-index list definitions so omitted empty entries never produce sparse JSON objects.
	if ( ! empty( $result ) && array_is_list( $def ) ) {
		$result = array_values( $result );
	}

	return ! empty( $result ) ? $result : null;
}

/**
 * Expand a repeater definition into an array of row objects.
 *
 * @param int   $post_id      Post ID.
 * @param array $def          Repeater definition (must contain 'repeater' key).
 * @param array $placeholders Placeholder map.
 * @return array Array of built row arrays.
 */
function frl_schema_generator_build_repeater( int $post_id, array $def, array $placeholders ): array {
	$repeater = $def['repeater'];
	$source   = $def['source'] ?? 'acf';

	// Partition field-backed keys from template properties (e.g. 'position' => '{{index}}').
	$field_map    = array();
	$static_props = array();
	foreach ( $def as $key => $field_name ) {
		if ( in_array( $key, array( 'repeater', 'source', '@type', '_if' ), true ) ) {
			continue;
		}
		if ( is_string( $field_name ) && str_starts_with( $field_name, '@field:' ) ) {
			$field_map[ $key ] = substr( $field_name, 7 );
		} elseif ( is_string( $field_name ) && str_contains( $field_name, '{{' ) ) {
			$static_props[ $key ] = $field_name;
		} else {
			$field_map[ $key ] = $field_name;
		}
	}

	$rows = frl_schema_get_repeater_rows( $post_id, $repeater, $source, $field_map );
	if ( empty( $rows ) ) {
		return array();
	}

	$items = array();
	foreach ( $rows as $i => $row ) {
		$item = array();
		// Inject @type if defined
		if ( ! empty( $def['@type'] ) ) {
			$item['@type'] = $def['@type'];
		}

		$index  = (string) ( $i + 1 );
		$merged = array_merge( $static_props, $row );
		foreach ( $merged as $prop => $value ) {
			// {{index}} replacement
			if ( is_string( $value ) && str_contains( $value, '{{index}}' ) ) {
				$value = str_replace( '{{index}}', $index, $value );
			}
			// Placeholder replacement
			$value = frl_schema_replace_placeholders( $value, $placeholders );
			if ( $value !== '' && $value !== null ) {
				$item[ $prop ] = $value;
			}
		}

		if ( ! empty( $item ) ) {
			$items[] = $item;
		}
	}

	return $items;
}

/**
 * Build a sourced object (e.g., image from featured image).
 *
 * Currently supports '@source' => 'featured_image'.
 *
 * @param int   $post_id      Post ID.
 * @param array $def          Source definition.
 * @param array $placeholders Placeholder map (unused here but consistent signature).
 * @return array|null Built object or null.
 */
function frl_schema_generator_build_sourced( int $post_id, array $def, array $placeholders ): ?array {
	$source = $def['@source'] ?? '';

	if ( $source === 'organization_sameas' || $source === 'organization_availablelanguage' || $source === 'organization_knowsabout' ) {
		static $option_map = null;
		if ( $option_map === null ) {
			$option_map = array(
				'organization_sameas'            => 'schema_org_sameas',
				'organization_availablelanguage' => 'schema_org_availablelanguage',
				'organization_knowsabout'        => 'schema_org_knowsabout',
			);
		}
		$raw  = frl_get_option( $option_map[ $source ] );
		$list = frl_textlist_to_array( $raw );
		// Flatten: frl_textlist_to_array returns array of arrays
		$values = array();
		foreach ( $list as $item ) {
			if ( ! empty( $item[0] ) ) {
				$values[] = $item[0];
			}
		}
		return ! empty( $values ) ? $values : null;
	}

	if ( $source === 'article_headings' ) {
		if ( $post_id <= 0 ) {
			return null;
		}
		$post    = get_post( $post_id );
		$content = $post ? $post->post_content : '';
		if ( empty( $content ) ) {
			return null;
		}

		// Extract h2/h3 headings
		preg_match_all( '/<h([23])[^>]*>(.*?)<\/h[23]>/is', $content, $matches, PREG_SET_ORDER );
		if ( empty( $matches ) ) {
			return null;
		}

		$headings = array();
		$position = 1;
		foreach ( $matches as $match ) {
			$headings[] = array(
				'@type'    => 'ListItem',
				'position' => $position,
				'name'     => wp_strip_all_tags( $match[2] ),
			);
			++$position;
		}

		return array(
			'@type'           => 'ItemList',
			'itemListElement' => $headings,
			'itemListOrder'   => 'https://schema.org/ItemListOrderAscending',
			'name'            => get_the_title( $post_id ),
		);
	}

	if ( $source === 'breadcrumb' ) {
		$items    = array();
		$position = 1;

		// Home
		$items[] = array(
			'@type'    => 'ListItem',
			'position' => $position,
			'item'     => array(
				'@id'  => trailingslashit( site_url() ),
				'name' => apply_filters( 'frl_schema_breadcrumb_home_label', 'Home' ),
			),
		);
		++$position;

		// Primary category/term (if exists)
		if ( $post_id > 0 ) {
			$post_type = get_post_type( $post_id );
			$taxonomy  = $post_type === 'post' ? 'category' : null;

			// Try to find a suitable taxonomy for CPTs
			if ( ! $taxonomy && $post_type ) {
				$taxonomies = get_object_taxonomies( $post_type, 'objects' );
				foreach ( $taxonomies as $tax ) {
					if ( $tax->hierarchical && $tax->public ) {
						$taxonomy = $tax->name;
						break;
					}
				}
			}

			if ( $taxonomy ) {
				$terms = get_the_terms( $post_id, $taxonomy );
				if ( ! empty( $terms ) && ! is_wp_error( $terms ) ) {
					$term_link = get_term_link( $terms[0] );
					if ( ! is_wp_error( $term_link ) && is_string( $term_link ) ) {
						$items[] = array(
							'@type'    => 'ListItem',
							'position' => $position,
							'item'     => array(
								'@id'  => $term_link,
								'name' => $terms[0]->name,
							),
						);
						++$position;
					}
				}
			}
		}

		// Current post
		if ( $post_id > 0 ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $position,
				'item'     => array(
					'@id'  => get_permalink( $post_id ),
					'name' => get_the_title( $post_id ),
				),
			);
		}

		return $items;
	}

	if ( $source === 'site_logo' ) {
		$logo_id = get_theme_mod( 'custom_logo' );
		if ( ! $logo_id ) {
			return null;
		}
		return frl_schema_build_image_object( (int) $logo_id );
	}

	if ( $source === 'featured_image' ) {
		$image_id = get_post_thumbnail_id( $post_id );
		if ( ! $image_id ) {
			return null;
		}
		$image = frl_schema_build_image_object( $image_id );
		if ( $image === null ) {
			return null;
		}
		// Merge any additional properties from config
		foreach ( $def as $key => $value ) {
			if ( $key === '@source' || $key === '_if' ) {
				continue;
			}
			if ( is_string( $value ) ) {
				$resolved = frl_schema_resolve_value( $post_id, $value, $placeholders );
				if ( $resolved !== null ) {
					$image[ $key ] = $resolved;
				}
			}
		}
		return $image;
	}

	if ( $source === 'service_offer_catalog' ) {
		return frl_schema_generator_build_service_offer_catalog( $post_id );
	}

	return null;
}

/**
 * Build an OfferCatalog from the active environment's service_offers config.
 *
 * Returns null when unconfigured or when the post has no valid priced rows,
 * preventing empty OfferCatalog stubs on unpriced service pages.
 *
 * @param int $post_id Post ID.
 * @return array|null OfferCatalog schema array, or null.
 */
function frl_schema_generator_build_service_offer_catalog( int $post_id ): ?array {
	if ( $post_id <= 0 || ! function_exists( 'frl_schema_get_env_config' ) ) {
		return null;
	}

	$config = frl_schema_get_env_config( 'service_offers' );
	if ( empty( $config['repeater'] ) || ! is_string( $config['repeater'] ) || empty( $config['prices'] ) || ! is_array( $config['prices'] ) ) {
		return null;
	}

	$rows = frl_schema_get_repeater_rows( $post_id, $config['repeater'] );
	if ( empty( $rows ) ) {
		return null;
	}

	$name_key     = isset( $config['name'] ) && is_string( $config['name'] ) ? $config['name'] : '';
	$fallback_key = isset( $config['name_fallback'] ) && is_string( $config['name_fallback'] ) ? $config['name_fallback'] : '';
	$desc_key     = isset( $config['description'] ) && is_string( $config['description'] ) ? $config['description'] : '';
	$offers       = array();

	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}

		$name = '';
		if ( $name_key !== '' && isset( $row[ $name_key ] ) && is_scalar( $row[ $name_key ] ) ) {
			$name = trim( wp_strip_all_tags( (string) $row[ $name_key ] ) );
		}
		if ( $name === '' && $fallback_key !== '' && isset( $row[ $fallback_key ] ) && is_scalar( $row[ $fallback_key ] ) ) {
			$name = trim( wp_strip_all_tags( (string) $row[ $fallback_key ] ) );
		}
		if ( $name === '' ) {
			continue;
		}

		$specs = array();
		foreach ( $config['prices'] as $currency => $price_spec ) {
			if ( ! is_string( $currency ) || $currency === '' ) {
				continue;
			}

			$numeric_price = null;

			if ( is_array( $price_spec ) ) {
				$src_field = isset( $price_spec['subfield'] ) && is_string( $price_spec['subfield'] ) ? $price_spec['subfield'] : '';
				$from_curr = isset( $price_spec['from'] ) && is_string( $price_spec['from'] ) ? $price_spec['from'] : '';
				$round_to  = isset( $price_spec['round'] ) && is_numeric( $price_spec['round'] ) ? (int) $price_spec['round'] : null;

				if ( $src_field !== '' && $from_curr !== '' && isset( $row[ $src_field ] ) && is_scalar( $row[ $src_field ] ) && function_exists( 'frl_convert_currency' ) ) {
					$numeric_price = frl_convert_currency( $row[ $src_field ], $from_curr, $currency, $round_to );
				}

				if ( $numeric_price === null && ! empty( $price_spec['fallback'] ) && is_string( $price_spec['fallback'] ) ) {
					$fb_field = $price_spec['fallback'];
					if ( isset( $row[ $fb_field ] ) && is_scalar( $row[ $fb_field ] ) ) {
						$clean_fb = str_replace( array( ',', ' ' ), '', trim( (string) $row[ $fb_field ] ) );
						if ( is_numeric( $clean_fb ) && (float) $clean_fb > 0 ) {
							$numeric_price = str_contains( $clean_fb, '.' ) ? (float) $clean_fb : (int) $clean_fb;
						}
					}
				}
			} elseif ( is_string( $price_spec ) && $price_spec !== '' && isset( $row[ $price_spec ] ) && is_scalar( $row[ $price_spec ] ) ) {
				$clean_price = str_replace( array( ',', ' ' ), '', trim( (string) $row[ $price_spec ] ) );
				if ( is_numeric( $clean_price ) && (float) $clean_price > 0 ) {
					$numeric_price = str_contains( $clean_price, '.' ) ? (float) $clean_price : (int) $clean_price;
				}
			}

			if ( $numeric_price === null || (float) $numeric_price <= 0 ) {
				continue;
			}

			$specs[] = array(
				'@type'         => 'PriceSpecification',
				'minPrice'      => $numeric_price,
				'priceCurrency' => $currency,
			);
		}

		if ( empty( $specs ) ) {
			continue;
		}

		$offer = array(
			'@type'              => 'Offer',
			'name'               => $name,
			'priceSpecification' => count( $specs ) === 1 ? $specs[0] : $specs,
		);

		if ( $desc_key !== '' && isset( $row[ $desc_key ] ) && is_scalar( $row[ $desc_key ] ) ) {
			$desc = trim( wp_strip_all_tags( (string) $row[ $desc_key ] ) );
			if ( $desc !== '' ) {
				$offer['description'] = $desc;
			}
		}

		$offers[] = $offer;
	}

	if ( empty( $offers ) ) {
		return null;
	}

	return array(
		'@type'           => 'OfferCatalog',
		'name'            => get_the_title( $post_id ),
		'itemListElement' => $offers,
	);
}
