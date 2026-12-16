<?php
/**
 * Schema Orchestrator
 *
 * Single output point for all JSON-LD structured data.
 *
 * Pipeline: Context Detection → Schema Selection → Build → Enrich → Merge → Output.
 * No external dependencies — all schemas are generated from local data files.
 *
 * @package Fralenuvole
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schema orchestrator — single source of truth for JSON-LD output.
 *
 * One <script> tag in wp_head contains all structured data for the current request.
 * Schema types are loaded from individual definition files named after their
 * Schema.org type (e.g., Organization.php, Article.php).
 */
class Frl_Schema_Orchestrator {

	/**
	 * Context detector instance.
	 *
	 * @var Frl_Schema_Context
	 */
	private Frl_Schema_Context $context;

	/**
	 * Term property map from the builder (lazy-loaded on cache miss).
	 *
	 * @var array|null
	 */
	private ?array $term_map = null;

	/**
	 * Person property map from the builder (lazy-loaded on cache miss).
	 *
	 * @var array|null
	 */
	private ?array $person_map = null;

	/**
	 * Cached toggle + data state hash for this orchestrator instance.
	 *
	 * @var string|null
	 */
	private ?string $toggle_hash = null;

	/**
	 * Initialize the orchestrator and register the wp_head hook.
	 */
	public static function init(): void {
		$instance = new self();
		add_action( 'wp_head', array( $instance, 'output' ), 10, 0 );
	}

	/**
	 * Constructor — defers term/person map loading until cache-miss builds in wp_head.
	 */
	public function __construct() {
		$this->context = new Frl_Schema_Context();
	}

	/**
	 * Output all schema blocks as a single <script> tag.
	 *
	 * Hooked to wp_head. Gated on schema_enabled option.
	 */
	public function output(): void {
		if ( ! frl_get_option( 'schema_enabled' ) ) {
			return;
		}

		if ( frl_is_admin() || frl_is_rest_api_request() || is_preview() || frl_is_cron_job_request() ) {
			return;
		}

		if ( function_exists( 'frl_is_already_running' ) && frl_is_already_running( __METHOD__ ) ) {
			return;
		}

		$schemas = $this->build_all();
		if ( empty( $schemas ) ) {
			return;
		}

		$output             = count( $schemas ) === 1 ? $schemas[0] : array( '@graph' => $schemas );
		$output['@context'] = 'https://schema.org';

		echo "\n" . '<script id="frl-schema" type="application/ld+json">' . "\n"
			. wp_json_encode( $output, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
			. "\n" . '</script>' . "\n";
	}

	/**
	 * Build all schemas for the current request context.
	 *
	 * @return array Array of schema arrays (each with @type).
	 */
	private function build_all(): array {
		$schemas = array();

		// 1. Global schemas — cached per-language
		$schemas = array_merge( $schemas, $this->build_global() );

		// 2. Context-specific schemas
		$context = $this->context->get_context();

		if ( $context === 'singular' ) {
			$schemas = array_merge( $schemas, $this->build_singular() );
		} elseif ( $context === 'archive' || $context === 'home' ) {
			$schemas = array_merge( $schemas, $this->build_archive() );
		}

		return $schemas;
	}

	/**
	 * Build schemas for archive pages.
	 *
	 * Single feature gated by schema_collectionpage toggle.
	 * Builds an ItemList from the current query and wraps it in a
	 * CollectionPage with taxonomy context (DefinedTerm for
	 * category/tag archives).
	 *
	 * @return array
	 */
	private function build_archive(): array {
		$def = $this->load_definition( 'CollectionPage' );
		if ( $def === null ) {
			return array();
		}

		if ( ! empty( $def['_if'] ) && ! frl_get_option( $def['_if'] ) ) {
			return array();
		}

		// Build ItemList inline from archive posts
		$item_list = $this->build_archive_item_list();
		if ( $item_list === null ) {
			return array();
		}

		$page = $this->build_collection_page( $item_list );
		return array( $page );
	}

	/**
	 * Build an ItemList from the current archive query.
	 *
	 * @return array|null ItemList schema array, or null if no posts.
	 */
	private function build_archive_item_list(): ?array {
		global $wp_query;

		if ( empty( $wp_query->posts ) ) {
			return null;
		}

		$items    = array();
		$position = 1;
		// Read the query's posts without consuming the main loop ($post/in_the_loop).
		foreach ( $wp_query->posts as $p ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $position,
				'name'     => get_the_title( $p ),
				'url'      => get_permalink( $p ),
			);
			++$position;
		}

		return array(
			'@type'           => 'ItemList',
			'itemListElement' => $items,
		);
	}

	/**
	 * Build a CollectionPage wrapping the ItemList with archive context.
	 *
	 * Injects dynamic properties based on archive type:
	 * - Taxonomy archives: about → DefinedTerm with term name/URL
	 * - Post type archives: name from post type label
	 * - Blog index: name from page title or site name
	 *
	 * @param array $item_list Built ItemList schema.
	 * @return array CollectionPage schema array.
	 */
	private function build_collection_page( array $item_list ): array {
		$raw_url = frl_get_request_url();
		$parsed  = wp_parse_url( $raw_url );
		$url     = ( ! empty( $parsed['scheme'] ) && ! empty( $parsed['host'] ) )
			? $parsed['scheme'] . '://' . $parsed['host'] . ( $parsed['path'] ?? '/' )
			: $raw_url;
		$name    = '';
		$about   = null;

		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				$name      = $term->name;
				$term_link = get_term_link( $term );
				$tax_obj   = get_taxonomy( $term->taxonomy );
				$about     = array(
					'@type' => 'DefinedTerm',
					'name'  => $term->name,
				);
				if ( ! is_wp_error( $term_link ) && is_string( $term_link ) ) {
					$about['url'] = $term_link;
				}
				if ( is_object( $tax_obj ) && isset( $tax_obj->labels->name ) ) {
					$about['inDefinedTermSet'] = array(
						'@type' => 'DefinedTermSet',
						'name'  => $tax_obj->labels->name,
					);
				}
			}
		} elseif ( is_post_type_archive() ) {
			$obj  = get_queried_object();
			$name = $obj instanceof \WP_Post_Type ? $obj->labels->name : '';
		} elseif ( is_home() ) {
			$page_id = get_option( 'page_for_posts' );
			$name    = $page_id ? get_the_title( $page_id ) : get_bloginfo( 'name' );
		} else {
			$name = wp_get_document_title();
		}

		$page = array(
			'@type'      => 'CollectionPage',
			'@id'        => $url . '#CollectionPage',
			'url'        => $url,
			'name'       => $name,
			'mainEntity' => $item_list,
		);

		if ( $about !== null ) {
			$page['about'] = $about;
		}

		return frl_schema_strip_empty( $page ) ?: $page;
	}

	/**
	 * Build global schemas from FRL_SCHEMA_GLOBAL_TYPES.
	 *
	 * Cached per-language + toggle state.
	 *
	 * @return array
	 */
	private function build_global(): array {
		$language  = frl_get_language();
		$version   = frl_get_option( 'translation_version' ) ?: 1;
		$toggles   = $this->get_toggle_hash();
		$cache_key = "schema_global_{$language}_{$version}_{$toggles}";

		return frl_cache_remember(
			'html',
			$cache_key,
			function () {
				$schemas = array();
				$types   = defined( 'FRL_SCHEMA_GLOBAL_TYPES' ) ? FRL_SCHEMA_GLOBAL_TYPES : array();
				foreach ( $types as $type ) {
					$def = $this->load_definition( $type );
					if ( $def !== null ) {
						$built = $this->build_single( $def, null );
						if ( $built !== null ) {
							$schemas[] = $built;
						}
					}
				}
				return $schemas;
			}
		);
	}

	/**
	 * Build schemas for the current singular post.
	 *
	 * Cached per-post with version-based invalidation.
	 *
	 * @return array
	 */
	private function build_singular(): array {
		$post_id   = $this->context->get_post_id();
		$post_type = $this->context->get_post_type();

		if ( ! $post_id || ! $post_type ) {
			return array();
		}

		$tv          = frl_get_option( 'translation_version' ) ?: 1;
		$toggle_hash = $this->get_toggle_hash();

		return frl_cache_remember(
			'postdata',
			frl_generate_cache_key( 'post', (string) $post_id, 'schema', 'v' . frl_get_post_cache_version( $post_id ), 'tv' . $tv, $toggle_hash ),
			function () use ( $post_id, $post_type ) {
				$schemas = array();
				$types   = $this->get_types_for_post_type( $post_type, $post_id );

				foreach ( $types as $type ) {
					$def = $this->load_definition( $type );
					if ( $def !== null ) {
						$built = $this->build_single( $def, $post_id );
						if ( $built !== null ) {
							$schemas[] = $built;
						}
					}
				}

				return $schemas;
			}
		);
	}

	/**
	 * Get schema types for a post type, including special page types.
	 *
	 * @param string $post_type Post type slug.
	 * @param int    $post_id   Post ID.
	 * @return array Schema.org type names.
	 */
	private function get_types_for_post_type( string $post_type, int $post_id ): array {
		$types = array();

		if ( defined( 'FRL_SCHEMA_POST_TYPE_MAP' ) && isset( FRL_SCHEMA_POST_TYPE_MAP[ $post_type ] ) ) {
			$types = FRL_SCHEMA_POST_TYPE_MAP[ $post_type ];
		}

		// Special pages: check slug against FRL_SCHEMA_SPECIAL_PAGES
		if ( $post_type === 'page' && defined( 'FRL_SCHEMA_SPECIAL_PAGES' ) ) {
			$slug = get_post_field( 'post_name', $post_id );
			if ( isset( FRL_SCHEMA_SPECIAL_PAGES[ $slug ] ) ) {
				$types = array_merge( $types, FRL_SCHEMA_SPECIAL_PAGES[ $slug ] );
			}
		}

		return $types;
	}

	/**
	 * Build a short hash of all schema toggle and data option values.
	 *
	 * Combines boolean toggles (discovered from definition files) with
	 * data-bearing org options so the global cache auto-invalidates
	 * when any schema-related setting changes.
	 *
	 * @return string Hash of current toggle + data states.
	 */
	private function get_toggle_hash(): string {
		if ( $this->toggle_hash !== null ) {
			return $this->toggle_hash;
		}

		// Discover toggle keys from definition files
		$toggle_keys = $this->get_schema_toggle_keys();

		$values = array();
		foreach ( $toggle_keys as $key ) {
			$values[ $key ] = frl_get_option( $key ) ? '1' : '0';
		}

		// Include data-bearing org options so cache busts on content changes
		$data_keys = array(
			'schema_org_sameas',
			'schema_org_telephone',
			'schema_org_addresscountry',
			'schema_org_streetaddress',
			'schema_org_addresslocality',
			'schema_org_postalcode',
			'schema_org_areaserved',
			'schema_org_areaserved_sameas',
			'schema_org_foundingdate',
			'schema_org_foundinglocation',
			'schema_org_foundinglocation_sameas',
			'schema_founder_name',
			'schema_founder_url',
			'schema_org_availablelanguage',
			'schema_org_knowsabout',
			'schema_service_audiencetype',
		);

		foreach ( $data_keys as $key ) {
			$values[ $key ] = frl_get_option( $key ) ?: '';
		}

		// Include environment schema mappings so postdata cache auto-invalidates on config changes.
		if ( function_exists( 'frl_schema_get_env_config' ) ) {
			$service_offers_cfg            = frl_schema_get_env_config( 'service_offers' );
			$values['_env_service_offers'] = (string) wp_json_encode( $service_offers_cfg );
			$values['_env_howto']          = (string) wp_json_encode( frl_schema_get_env_config( 'howto' ) );
			if ( ! empty( $service_offers_cfg ) && function_exists( 'frl_currency_get_rate_hash' ) ) {
				$values['_currency_rates'] = frl_currency_get_rate_hash();
			}
		}

		$this->toggle_hash = md5( implode( ',', $values ) );
		return $this->toggle_hash;
	}

	/**
	 * Discover all schema toggle keys from definition files.
	 *
	 * Scans definitions/ for _if values so new schema types
	 * are automatically included without updating a hardcoded list.
	 *
	 * @return array Toggle option keys (e.g., 'schema_organization').
	 */
	private function get_schema_toggle_keys(): array {
		static $keys = null;

		if ( $keys !== null ) {
			return $keys;
		}

		// The scan depends only on plugin code, so cache it keyed by FRL_VERSION
		// (a version bump invalidates) instead of globbing + including every
		// definition file on every request.
		$keys = frl_cache_remember(
			'staticdata',
			'schema_toggle_keys_' . FRL_VERSION,
			function () {
				$keys  = array();
				$dir   = dirname( frl_schema_get_data_file( 'Organization.php', 'definitions' ) );
				$files = glob( $dir . '/*.php' ) ?: array();

				foreach ( $files as $file ) {
					$def = include $file;
					if ( is_array( $def ) && ! empty( $def['_if'] ) ) {
						$keys[] = $def['_if'];
					}
				}

				return $keys;
			}
		);

		return $keys;
	}

	/**
	 * Load a single schema definition by Schema.org type name.
	 *
	 * @param string $type Schema.org type name (e.g., 'Organization', 'Article').
	 * @return array|null Definition array, or null if file not found.
	 */
	private function load_definition( string $type ): ?array {
		$file = frl_schema_get_data_file( "{$type}.php", 'definitions' );

		if ( ! file_exists( $file ) ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
				trigger_error(
					sprintf(
						'Fralenuvole Schema: Definition file not found for type "%s" at %s',
						esc_html( $type ),
						esc_html( $file )
					),
					E_USER_WARNING
				);
			}
			return null;
		}

		$def = include $file;

		if ( ! is_array( $def ) ) {
			return null;
		}

		/**
		 * Filter a schema definition before building.
		 *
		 * @param array  $def  Schema definition array.
		 * @param string $type Schema.org type name.
		 */
		return apply_filters( 'frl_schema_definition', $def, $type );
	}

	/**
	 * Build and enrich a single schema from its definition.
	 *
	 * Pipeline:
	 *   1. Check _if gate
	 *   2. Build base schema via recursive builder
	 *   3. Merge static properties from resolver
	 *   4. Merge term properties from builder
	 *   5. Merge person properties from builder
	 *   6. Strip empty properties
	 *
	 * @param array    $def     Schema definition array.
	 * @param int|null $post_id Post ID for post-aware resolution, or null.
	 * @return array|null Built and enriched schema array, or null.
	 */
	private function build_single( array $def, ?int $post_id ): ?array {
		// _if gate
		if ( ! empty( $def['_if'] ) && ! frl_get_option( $def['_if'] ) ) {
			return null;
		}

		try {
			$schema = frl_schema_generator_build( $post_id, $def );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG && function_exists( 'frl_log' ) ) {
				frl_log(
					'Schema build threw for {type}: {msg}',
					array(
						'type' => $def['@type'] ?? '?',
						'msg'  => $e->getMessage(),
					)
				);
			}
			return null;
		}

		if ( ! is_array( $schema ) || empty( $schema ) ) {
			return null;
		}

		$type = $schema['@type'] ?? '';

		// Translate keys matching FRL_SCHEMA_TRANSLATE_KEYS.
		if ( function_exists( 'frl_schema_resolver_resolve' ) ) {
			$schema = frl_schema_resolver_resolve( $schema, '', frl_schema_get_placeholders( $post_id ) );
		}

		// Lazy-load term/person maps on cache-miss singular builds (after modules/themes have loaded).
		if ( $post_id ) {
			if ( null === $this->term_map ) {
				$this->term_map = frl_schema_builder_get_term_map();
			}
			if ( null === $this->person_map ) {
				$this->person_map = frl_schema_builder_get_person_map();
			}
		}

		// Merge term properties (dynamic — resolved from WP taxonomy data)
		static $taxonomy_cache = array();
		if ( $post_id && ! empty( $this->term_map[ $type ] ) ) {
			$term_props = frl_schema_builder_build_term_properties( $post_id, $this->term_map[ $type ], $taxonomy_cache );
			if ( ! empty( $term_props ) ) {
				$schema = frl_schema_merge_properties( $schema, $term_props );
			}
		}

		// Merge person properties
		static $ref_cache = array();
		if ( $post_id && ! empty( $this->person_map[ $type ] ) ) {
			$person_props = frl_schema_builder_build_person_properties( $post_id, $this->person_map[ $type ], $ref_cache );
			if ( ! empty( $person_props ) ) {
				$schema = frl_schema_merge_properties( $schema, $person_props );
			}
		}

		// Final cleanup
		$schema = frl_schema_strip_empty( $schema );

		return ! empty( $schema ) ? $schema : null;
	}
}
