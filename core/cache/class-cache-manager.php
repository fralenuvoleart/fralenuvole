<?php

/**
 * Core cache manager: runtime (LRU), persistent (object cache/transients),
 * batch loading and dependency cascading.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-cache-diagnostics.php';
require_once __DIR__ . '/trait-cache-batch.php';

class Frl_Cache_Manager {

	use Frl_Cache_Diagnostics_Trait;
	use Frl_Cache_Batch_Trait;

	/** Cache key prefix. */
	const PREFIX = FRL_CACHE_PREFIX;

	/** Sentinel key marking a wrapped falsey value in persistent storage. */
	private const FALSEY_SENTINEL = '__frl_falsey__';

	/** Dedicated object-cache group storing per-group generation counters. */
	private const GENERATION_GROUP = 'frl_cache_gen';

	// public by design: cache traits reference these cross-file (Intelephense cannot
	// resolve private host props from trait scope); the facade is the ONLY external accessor.
	public static array $runtime_cache = array();
	private static array $key_cache    = array();
	public static array $group_keys    = array(); // Index of keys per group for efficient clearing
	public static array $loaded_groups = array(); // Tracks which groups have been fully loaded this request

	/** Safety cap on per-request runtime cache entries (O(1) reset for long CLI/cron jobs). */
	private static int $max_runtime_items = 4096;

	/** Per-request memo of object-cache generation counters (group => int). */
	private static array $group_generations = array();

	/** Groups persisted across requests. */
	private static array $persistent_groups = FRL_CACHE_PERSISTENT_GROUPS;

	/** Default TTL per group (seconds). */
	private static array $default_ttls = FRL_CACHE_TTL;

	private static array $cache_dependencies = FRL_CACHE_DEPENDENCIES;

	/** Groups cleared this request (dedup). */
	private static array $groups_cleared = array();

	/** Flag: batch transient deletion already performed this request. */
	private static bool $transients_batch_deleted = false;

	/** Recursion depth of clear_group_with_dependencies() (cascade guard). */
	private static int $cascade_depth = 0;

	/** O(1) lookup maps. */
	private static array $persistent_groups_map = array();
	private static array $language_groups_map   = array();
	private static array $heavy_groups_map      = array();

	/**
	 * Initialize lookup maps and auto-preload.
	 *
	 * @return void
	 */
	public static function init() {
		// Initialize lookup maps for O(1) performance
		self::$persistent_groups_map = array_flip( self::$persistent_groups );
		self::$language_groups_map   = array_flip( FRL_CACHE_LANGUAGE_GROUPS );
		self::$heavy_groups_map      = array_flip( FRL_CACHE_HEAVY_GROUPS );

		// Auto-preload cache groups when cache manager is first loaded
		self::auto_preload();
	}

	/**
	 * Preload groups for current context (admin/frontend).
	 *
	 * When object cache is not functional and transients are in use,
	 * batches all group queries into a single DB query to avoid
	 * 5-6 separate LIKE scans on wp_options per cold-cache request.
	 *
	 * @return bool True if preloaded, false if skipped (e.g., during AJAX).
	 */
	public static function auto_preload() {
		// Skip preloading during AJAX requests to prevent potential issues.
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return false;
		}

		$groups_to_preload = frl_is_admin()
			? FRL_CACHE_PRELOAD_BACKEND_GROUPS
			: FRL_CACHE_PRELOAD_FRONTEND_GROUPS;

		// When all groups are persistent and object cache is not functional,
		// batch them into a single DB query instead of N separate LIKE scans.
		$all_persistent = true;
		foreach ( $groups_to_preload as $group ) {
			if ( ! isset( self::$persistent_groups_map[ $group ] ) || isset( self::$loaded_groups[ $group ] ) ) {
				$all_persistent = false;
				break;
			}
		}

		if ( $all_persistent && ! self::is_object_cache_truly_functional() ) {
			self::batch_preload_transients( $groups_to_preload );
			return true;
		}

		// On a functional object cache, preload_multi() cannot enumerate a group's
		// keys — it would only hydrate the empty per-request runtime index and load
		// nothing. Keys warm lazily on first access, so skip the no-op loop entirely.
		if ( self::is_object_cache_truly_functional() ) {
			return true;
		}

		// Transient path with mixed groups: per-group preload still issues real queries.
		foreach ( $groups_to_preload as $group ) {
			self::preload_multi( $group );
		}

		return true;
	}

	/**
	 * Check if caching is bypassed (disable_plugin, disable_cache, nocache/core mode).
	 *
	 * @return bool True if caching should be bypassed.
	 */
	private static function should_bypass() {
		static $should_bypass = null;

		if ( $should_bypass !== null ) {
			return $should_bypass;
		}

		// Combine checks: for disable_plugin or disable_cache
		// Calls directly get_option to avoid circularity with frl_get_option
		$disable_plugin = ( get_option( 'frl_disable_plugin', '0' ) === '1' );
		$disable_cache  = ( get_option( 'frl_disable_cache', '0' ) === '1' );

		$nocache_url = ( defined( 'FRL_MODE' ) && FRL_MODE === 'nocache' );
		$core_mode   = ( defined( 'FRL_MODE' ) && FRL_MODE === 'core' );

		if ( $disable_plugin || $disable_cache || $nocache_url || $core_mode ) {
			$should_bypass = true;
		} else {
			$should_bypass = false;
		}

		return $should_bypass;
	}

	/**
	 * Whether to use transients for a persistent group when object cache is not functional.
	 *
	 * @param string $group Cache group name.
	 * @return bool True if transient fallback should be used.
	 */
	private static function use_transient_fallback( string $group ): bool {
		return ! self::is_object_cache_truly_functional() && isset( self::$persistent_groups_map[ $group ] );
	}

	/**
	 * Check if a plugin is active site-wide or network-wide (cached per request).
	 *
	 * @param string $plugin_path Plugin path relative to plugins directory.
	 * @return bool True if plugin is globally active.
	 */
	private static function _is_plugin_globally_active( $plugin_path ) {
		return frl_is_thirdparty_plugin_active( $plugin_path );
	}

	/**
	 * Check if a recognized object cache (Litespeed, Docket, Redis, Memcached) is functional.
	 *
	 * @return bool True if object cache is functional.
	 */
	public static function is_object_cache_truly_functional() {
		static $is_truly_functional = null;

		if ( $is_truly_functional !== null ) {
			return $is_truly_functional;
		}

		if ( self::is_bypass_active() ) {
			$is_truly_functional = false;
			return $is_truly_functional;
		}

		if ( ! wp_using_ext_object_cache() ) {
			$is_truly_functional = false;
			return $is_truly_functional;
		}

		$provider_details    = self::get_provider_details();
		$is_truly_functional = $provider_details['is_effectively_functional'];
		return $is_truly_functional;
	}

	/**
	 * Alias for should_bypass().
	 *
	 * @return bool True if caching is bypassed.
	 */
	public static function is_bypass_active() {
		// Simply return the result of the internal check
		return self::should_bypass();
	}

	/**
	 * Generate a cache key. Adds language prefix for language-specific groups.
	 *
	 * @param string $group Cache group name.
	 * @param string|array $key Cache key (string or array to be hashed).
	 * @param string|null $language Language code for language groups; null = current language.
	 * @return string Generated cache key.
	 */
	private static function generate_key( $group, $key, $language = null ) {
		// Process array keys first to avoid duplication
		if ( is_array( $key ) ) {
			$key_str = json_encode( $key );
			// json_encode() returns false on invalid UTF-8; fall back to
			// serialize() so distinct keys don't all collapse to md5('').
			if ( $key_str === false ) {
				$key_str = serialize( $key );
			}
			// Bound the hash memo: unlike $runtime_cache it is not LRU-pruned,
			// so cap it to avoid unbounded growth in long-running processes.
			if ( count( self::$key_cache ) > self::$max_runtime_items ) {
				self::$key_cache = array();
			}
			if ( ! isset( self::$key_cache[ $key_str ] ) ) {
				// Use faster hashing if available
				if ( function_exists( 'xxh3_hash64' ) ) {
					/** @disregard P1010 Undefined type */
					self::$key_cache[ $key_str ] = dechex( xxh3_hash64( $key_str ) );
				} else {
					self::$key_cache[ $key_str ] = md5( $key_str ); // Fallback
				}
			}
			$key = self::$key_cache[ $key_str ];
		}

		$prefix = $group;
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && self::is_object_cache_truly_functional() ) {
			$prefix .= '_g' . self::get_group_generation( (string) $group );
		}

		// For language-specific groups, add language prefix (O(1) lookup)
		if ( isset( self::$language_groups_map[ $group ] ) ) {
			$lang = $language ?? frl_get_language();
			return $prefix . '_' . $lang . '_' . $key;
		}

		// Standard key generation for other groups
		return $prefix . '_' . $key;
	}

	/**
	 * Get the current generation counter for an object-cache group.
	 *
	 * @param string $group Cache group name.
	 * @return int Positive generation counter.
	 */
	private static function get_group_generation( string $group ): int {
		if ( isset( self::$group_generations[ $group ] ) ) {
			return self::$group_generations[ $group ];
		}

		$gen = wp_cache_get( $group, self::GENERATION_GROUP );
		if ( ! is_numeric( $gen ) || (int) $gen < 1 ) {
			wp_cache_add( $group, 1, self::GENERATION_GROUP, 0 );
			$gen = wp_cache_get( $group, self::GENERATION_GROUP );
		}

		self::$group_generations[ $group ] = ( is_numeric( $gen ) && (int) $gen >= 1 ) ? (int) $gen : 1;
		return self::$group_generations[ $group ];
	}

	/**
	 * Increment a group's generation counter in O(1), invalidating all prior keys in that group.
	 *
	 * @param string $group Cache group name.
	 * @return int New generation counter.
	 */
	private static function bump_group_generation( string $group ): int {
		$next = function_exists( 'wp_cache_incr' ) ? wp_cache_incr( $group, 1, self::GENERATION_GROUP ) : false;
		if ( false === $next || ! is_numeric( $next ) || (int) $next < 2 ) {
			$current = self::$group_generations[ $group ] ?? 1;
			$next    = $current + 1;
			wp_cache_set( $group, $next, self::GENERATION_GROUP, 0 );
		}

		self::$group_generations[ $group ] = (int) $next;
		return self::$group_generations[ $group ];
	}

	/**
	 * Store a value in per-request runtime memory with an O(1) safety cap (no per-read LRU).
	 *
	 * @param string      $cache_key Generated cache key.
	 * @param mixed       $value     Value to store.
	 * @param string|null $group     Cache group (extracted from key if null).
	 * @return void
	 */
	private static function set_runtime( $cache_key, $value, $group = null ): void {
		if ( count( self::$runtime_cache ) >= self::$max_runtime_items && ! isset( self::$runtime_cache[ $cache_key ] ) ) {
			self::$runtime_cache = array();
			self::$group_keys    = array();
			self::$loaded_groups = array();
		}

		self::$runtime_cache[ $cache_key ] = $value;

		if ( $group === null ) {
			$parts = explode( '_', $cache_key, 2 );
			$group = $parts[0] ?? 'default';
		}
		self::$group_keys[ $group ][ $cache_key ] = 1;
	}

	/**
	 * Remove an item from per-request runtime memory and its group index.
	 *
	 * @param string      $cache_key Generated cache key.
	 * @param string|null $group     Cache group (extracted from key if null).
	 * @return void
	 */
	private static function remove_runtime_item( $cache_key, $group = null ): void {
		unset( self::$runtime_cache[ $cache_key ] );

		if ( $group === null ) {
			$parts = explode( '_', $cache_key, 2 );
			$group = $parts[0] ?? 'default';
		}
		if ( isset( self::$group_keys[ $group ] ) ) {
			unset( self::$group_keys[ $group ][ $cache_key ] );
			if ( empty( self::$group_keys[ $group ] ) ) {
				unset( self::$group_keys[ $group ] );
			}
		}
	}

	/**
	 * Read an item from per-request runtime memory (O(1), zero array mutations).
	 *
	 * @param string $cache_key Generated cache key.
	 * @return mixed|null Cached value or null on miss.
	 */
	private static function get_runtime( $cache_key ) {
		return self::$runtime_cache[ $cache_key ] ?? null;
	}

	/**
		* Wrap a value for persistent storage so a cached falsey value (false or null)
		* is distinguishable from a cache miss — the object cache and get_transient()
		* both return false for a miss. Only falsey values are wrapped, so the common
		* case is unchanged.
		*
		* @param mixed $value Value to store.
		* @return mixed Wrapped value.
		*/
	private static function wrap_transient_value( $value ) {
		if ( $value === false || $value === null ) {
			return array( self::FALSEY_SENTINEL => $value );
		}
		return $value;
	}

	/**
		* Unwrap a value read from persistent storage (transients or object cache).
		*
		* @param mixed $value Value read from storage.
		* @return mixed Unwrapped value.
		*/
	private static function unwrap_transient_value( $value ) {
		if ( is_array( $value ) && count( $value ) === 1 && array_key_exists( self::FALSEY_SENTINEL, $value ) ) {
			return $value[ self::FALSEY_SENTINEL ];
		}
		return $value;
	}

	/**
	 * Set a value in cache (runtime and persistent).
	 *
	 * @param string       $group    Cache group name.
	 * @param string|array $key      Cache key.
	 * @param mixed        $value    Value to cache.
	 * @param int|null     $ttl      Time to live in seconds (uses group default if null).
	 * @param string|null  $language Explicit language for language-scoped groups (null = current language).
	 * @return bool True on success.
	 */
	public static function set( $group, $key, $value, $ttl = null, ?string $language = null ) {
		if ( self::should_bypass() ) {
			return true;
		}

		$cache_key = self::generate_key( $group, $key, $language );

		// Sanitize lazily (only on failure) — identical output, no wasted work
		// on the common case where $value already serializes fine.
		try {
			serialize( $value );
		} catch ( \Throwable $e ) {
			if ( function_exists( 'frl_sanitize_for_serialization' ) ) {
				frl_sanitize_for_serialization( $value );
			} else {
				// Skip caching unserializable values when sanitizer unavailable
				return true;
			}
		}

		// Store in runtime cache
		self::set_runtime( $cache_key, $value, $group );

		// Get TTL
		$ttl = $ttl ?? ( self::$default_ttls[ $group ] ?? self::$default_ttls['default'] );

		// Store in persistent cache
		if ( self::is_object_cache_truly_functional() ) {
			return wp_cache_set( $cache_key, self::wrap_transient_value( $value ), self::PREFIX . $group, $ttl );
		}

		if ( self::use_transient_fallback( $group ) ) {
			return set_transient( self::PREFIX . $cache_key, self::wrap_transient_value( $value ), $ttl );
		}

		return true;
	}

	/**
	 * Check runtime + persistent cache layers for an existing value (no callback generation).
	 *
	 * Callers MUST verify should_bypass() themselves before calling this — extracted so that
	 * get() and remember() can share the lookup logic without each re-checking should_bypass()
	 * (already confirmed false by the caller) on every invocation.
	 *
	 * @param string $group Cache group name.
	 * @param string|array $key Original cache key (pre-generate_key()), needed for is_array() check.
	 * @param string $cache_key Pre-generated cache key.
	 * @return mixed|null Cached value, or null if not found in any layer.
	 */
	private static function get_cached_value( $group, $key, $cache_key ) {
		// Check runtime cache
		$data = self::get_runtime( $cache_key );
		if ( $data !== null ) {
			return $data;
		}

		// Handle batch loading for persistent groups (transient fallback).
		// If the entire group was already preloaded this request, a runtime miss is a real miss.
		if ( self::use_transient_fallback( $group ) ) {
			if ( isset( self::$loaded_groups[ $group ] ) ) {
				return null;
			}
			$data = get_transient( self::PREFIX . $cache_key );
			if ( $data !== false ) {
				$data = self::unwrap_transient_value( $data );
				self::set_runtime( $cache_key, $data, $group );
				return $data;
			}
		} elseif ( self::is_object_cache_truly_functional() ) {
			// Object cache for all data when available. Use $found so a cached
			// falsey value (false) is not mistaken for a miss. $found is null on
			// drop-ins that don't implement it — fall back to the legacy
			// false-check so those backends are not treated as permanent misses.
			$found = null;
			$data  = wp_cache_get( $cache_key, self::PREFIX . $group, false, $found );
			if ( true === $found || ( null === $found && false !== $data ) ) {
				$data = self::unwrap_transient_value( $data );
				self::set_runtime( $cache_key, $data, $group );
				return $data;
			}
		}

		return null;
	}

	/**
	 * Get a value from cache, optionally generating it via callback.
	 *
	 * @param string        $group    Cache group name.
	 * @param string|array  $key      Cache key.
	 * @param callable|null $callback Callback to generate value if not found.
	 * @param int|null      $ttl      Time to live in seconds (uses group default if null).
	 * @param string|null   $language Explicit language for language-scoped groups (null = current language).
	 * @return mixed|null Cached value, callback result, or null.
	 */
	public static function get( $group, $key, $callback = null, $ttl = null, ?string $language = null ) {
		$cache_key = self::generate_key( $group, $key, $language );

		// Early bypass check
		if ( self::should_bypass() ) {
			return is_callable( $callback ) ? $callback() : null;
		}

		$data = self::get_cached_value( $group, $key, $cache_key );
		if ( $data !== null ) {
			return $data;
		}

		// Generate new value if needed
		if ( ! is_callable( $callback ) ) {
			return null;
		}

		$data = $callback();
		if ( $data === null ) {
			return null;
		}

		// Store via self::set() so closure sanitization & serialization rules match set()/remember().
		self::set( $group, $key, $data, $ttl, $language );

		return $data;
	}

	/**
	 * Read a language-group key under an explicit language (no callback, no write).
	 *
	 * @param string $group Cache group name.
	 * @param string|array $key Cache key.
	 * @param string $language Language code.
	 * @return mixed|null Cached value, or null on miss/bypass.
	 */
	public static function get_in_language( string $group, $key, string $language ) {
		if ( self::should_bypass() ) {
			return null;
		}

		return self::get_cached_value( $group, $key, self::generate_key( $group, $key, $language ) );
	}

	/**
	 * Remember a value in cache with callback generation and locking.
	 *
	 * @param string       $group    Cache group name.
	 * @param string|array $key      Cache key.
	 * @param callable     $callback Callback to generate value if not found.
	 * @param int|null     $ttl      Time to live in seconds (uses group default if null).
	 * @param string|null  $language Explicit language for language-scoped groups (null = current language).
	 * @return mixed|null Cached/generated value, or null if callback not callable.
	 */
	public static function remember( $group, $key, $callback, $ttl = null, ?string $language = null ) {
		// Early bypass check
		if ( self::should_bypass() ) {
			return is_callable( $callback ) ? $callback() : null;
		}

		// Check cache first. Uses the shared lookup helper directly (rather than self::get())
		// since should_bypass() was already confirmed false above — avoids re-evaluating it
		// a second time on every remember() call, which is the hottest cache entry point.
		$cache_key = self::generate_key( $group, $key, $language );
		$value     = self::get_cached_value( $group, $key, $cache_key );
		if ( $value !== null ) {
			return $value;
		}

		// No stampede lock. With the previous $max_attempts = 1 the lock never
		// serialized anything (a failed wp_cache_add() fell straight through to
		// generation) while still costing two object-cache round-trips per miss.
		// All remember() callbacks are idempotent reads, so concurrent
		// double-execution during a rare race window wastes CPU but cannot
		// corrupt data. This is the accepted tradeoff for every backend.
		$value = $callback();
		if ( $value !== null ) {
			self::set( $group, $key, $value, $ttl, $language );
		}
		return $value;
	}

	/**
	 * Delete a cached item.
	 *
	 * @param string $group Cache group name.
	 * @param string|array $key Cache key.
	 * @return array Stats about what was cleared.
	 */
	public static function delete( $group, $key ) {
		return self::clear_group_with_dependencies( $group, $key, false );
	}

	/**
	 * Delete multiple specific keys from a group in one batch.
	 *
	 * Collapses N per-key wp_cache_delete() round-trips into a single
	 * wp_cache_delete_multiple() call (WP 6.0+; per-key fallback otherwise).
	 * Runtime entries and the options-group static caches are cleared too.
	 *
	 * @param string $group Cache group name.
	 * @param array<int,string> $keys Original (pre-generate_key) keys.
	 * @param bool|array<int,string> $languages Language groups only: false = current language,
	 *                                         true = every active language plus the current one,
	 *                                         array = exactly those language codes.
	 * @return int Number of keys cleared.
	 */
	public static function clear_keys( string $group, array $keys, bool|array $languages = false ): int {
		if ( empty( $keys ) ) {
			return 0;
		}

		$lang_list = array( null );
		if ( $languages !== false && isset( self::$language_groups_map[ $group ] ) ) {
			if ( is_array( $languages ) ) {
				$lang_list = array_values( array_unique( $languages ) );
			} else {
				// The active list can omit the current language, so add it.
				$lang_list = frl_get_active_languages();
				$current   = frl_get_language();
				if ( ! in_array( $current, $lang_list, true ) ) {
					$lang_list[] = $current;
				}
			}
		}

		$cache_keys = array();
		foreach ( $keys as $key ) {
			foreach ( $lang_list as $language ) {
				$cache_keys[] = self::generate_key( $group, $key, $language );
			}
		}

		if ( self::is_object_cache_truly_functional() ) {
			if ( function_exists( 'wp_cache_delete_multiple' ) ) {
				wp_cache_delete_multiple( $cache_keys, self::PREFIX . $group );
			} else {
				foreach ( $cache_keys as $cache_key ) {
					wp_cache_delete( $cache_key, self::PREFIX . $group );
				}
			}
		} elseif ( self::use_transient_fallback( $group ) ) {
			foreach ( $cache_keys as $cache_key ) {
				delete_transient( self::PREFIX . $cache_key );
			}
		}

		foreach ( $cache_keys as $cache_key ) {
			if ( isset( self::$runtime_cache[ $cache_key ] ) ) {
				self::remove_runtime_item( $cache_key, $group );
			}
		}

		if ( $group === 'options' && in_array( 'all_options', $keys, true ) ) {
			$stats = array(
				'runtime'      => 0,
				'persistent'   => 0,
				'wordpress'    => 0,
				'dependencies' => array(),
			);
			self::reset_options_caches( $stats );
		}

		return count( $cache_keys );
	}

	/**
	 * Delete transients from database.
	 *
	 * @param string|null $prefix Optional prefix to target specific transients.
	 * @return array{transients: int} Stats with number of transients deleted.
	 */
	private static function delete_transients_from_db( $prefix = null ) {
		if ( frl_is_already_running( __METHOD__ ) ) {
			return array( 'transients' => 0 );
		}

		global $wpdb;
		$stats = array( 'transients' => 0 );

		try {
			// Ensure no pending results are lingering
			frl_flush_db();

			// Prepare patterns
			if ( $prefix ) {
				$like_pattern_transient = $wpdb->esc_like( '_transient_' . $prefix ) . '%';
				$like_pattern_timeout   = $wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%';
			} else {
				$like_pattern_transient = $wpdb->esc_like( '_transient_' ) . '%';
				$like_pattern_timeout   = $wpdb->esc_like( '_transient_timeout_' ) . '%';
			}

			// Exclude admin notices from deletion
			$exclude_pattern = $wpdb->esc_like( '_transient_' . FRL_PREFIX . '_admin_notices' );

			// Select matching option names first so we both count main transients and evict WP's 'options' cache.
			$select_query = $wpdb->prepare(
				"SELECT option_name FROM $wpdb->options
                WHERE (option_name LIKE %s OR option_name LIKE %s)
                AND option_name NOT LIKE %s",
				$like_pattern_transient,
				$like_pattern_timeout,
				$exclude_pattern . '%'
			);
			$option_names = $wpdb->get_col( $select_query );
			$option_names = is_array( $option_names ) ? $option_names : array();
			$count        = 0;
			foreach ( $option_names as $opt_name ) {
				if ( ! str_starts_with( (string) $opt_name, '_transient_timeout_' ) ) {
					++$count;
				}
			}

			// Delete transients and their timeouts
			$delete_query = $wpdb->prepare(
				"DELETE FROM $wpdb->options
                WHERE (option_name LIKE %s OR option_name LIKE %s)
                AND option_name NOT LIKE %s",
				$like_pattern_transient,
				$like_pattern_timeout,
				$exclude_pattern . '%'
			);

			// Use direct wpdb query for DELETE operations but with error checking
			frl_flush_db();
			$delete_result = $wpdb->query( $delete_query );

			if ( $wpdb->last_error ) {
				frl_log( 'FRL Cache DB Error in delete_transients: {error}', array( 'error' => $wpdb->last_error ) );
				frl_log( 'FRL Cache Delete Query: {query}', array( 'query' => $delete_query ) );
				return array( 'transients' => 0 );
			}

			// Evict deleted rows from WP's in-memory 'options' cache so same-request reads never see stale values.
			if ( ! empty( $option_names ) ) {
				if ( function_exists( 'wp_cache_delete_multiple' ) ) {
					wp_cache_delete_multiple( $option_names, 'options' );
				} else {
					foreach ( $option_names as $opt_name ) {
						wp_cache_delete( $opt_name, 'options' );
					}
				}
			}

			// Store accurate count (only main transients, not timeouts)
			$stats['transients'] = (int) $count;

			return $stats;
		} catch ( Exception $e ) {
			frl_log( 'FRL Cache Exception in delete_transients_from_db: {error}', array( 'error' => $e->getMessage() ) );
			return array( 'transients' => 0 );
		} finally {
			frl_is_already_running( __METHOD__, true );
		}
	}

	/**
	 * Clear transients from database.
	 *
	 * @param string|null $group The cache group, or null for all.
	 * @return array Stats with transients cleared.
	 */
	public static function clear_transients( $group = null ) {
		if ( frl_is_already_running( __METHOD__ ) ) {
			return array( 'transients' => 0 );
		}

		try {
			$prefix = self::PREFIX;
			if ( $group ) {
				$prefix .= $group . '_';
			}

			$stats = self::delete_transients_from_db( $prefix );

			// Clear the runtime static cache used by frl_get_transient/frl_set_transient
			$runtime_transient_cache = &frl_transients_static_cache();
			if ( $group === null ) {
				$runtime_transient_cache     = array();
				$stats['runtime_transients'] = 'all';
				// Also clear 'all_transients' key cache
				// which stores the result of frl_get_all_plugin_transients().
				self::clear_group_with_dependencies( 'staticdata', 'all_transients' );
			} else {
				// For specific $group DB deletions, frl_transients_static_cache() (global static) is not cleared here.
				// Individual frl_delete_transient() calls manage their entries.
				$stats['runtime_transients'] = 'group ' . $group . ' DB clear; frl_transients_static_cache() not reset for subgroup';
			}

			return $stats;
		} finally {
			frl_is_already_running( __METHOD__, true );
		}
	}

	/**
	 * Clear all website transients from the database.
	 *
	 * @return array{transients: int} Stats with transients cleared.
	 */
	public static function clear_all_website_transients() {
		$stats = self::delete_transients_from_db();

		return $stats;
	}

	/**
	 * Purge an entire cache group.
	 *
	 * @param string $group Cache group name.
	 * @return array Stats about what was cleared.
	 */
	public static function purge_group( $group ) {
		return self::clear_group_with_dependencies( $group, null, false );
	}

	/**
	 * Purge multiple cache groups in one batch (O(1) generation bump per group on object cache).
	 *
	 * @param string[] $groups Cache groups to purge (without dependencies).
	 * @return array{runtime: int, persistent: int, wordpress: int, groups: array} Aggregated stats.
	 */
	public static function purge_groups( array $groups ): array {
		$stats = array(
			'runtime'    => 0,
			'persistent' => 0,
			'wordpress'  => 0,
			'groups'     => array(),
		);

		if ( empty( $groups ) ) {
			return $stats;
		}

		// Reset per-cascade cleared map so earlier single-group clears never block this batch.
		self::$groups_cleared = array();

		foreach ( $groups as $group ) {
			$group_stats = self::clear_group_with_dependencies( $group, null, false );

			$stats['runtime']    += $group_stats['runtime'];
			$stats['persistent'] += $group_stats['persistent'];
			$stats['wordpress']  += $group_stats['wordpress'];

			$stats['groups'][ $group ] = $group_stats;
		}

		return $stats;
	}

	/**
	 * Purge all cache groups.
	 *
	 * @return array|array{runtime: int, persistent: int, WordPress: int, key_cache: int, transients: int, object_cache: int, groups: array} Cache clearing stats, or empty array if already running.
	 */
	public static function purge_all() {
		$guard = __METHOD__;

		if ( frl_is_already_running( $guard ) ) {
			return array();
		}

		try {
			// Reset the cleared groups tracker for this batch operation
			self::$groups_cleared = array();

			$stats = array(
				'runtime'      => 0,
				'persistent'   => 0,
				'wordpress'    => 0,
				'key_cache'    => count( self::$key_cache ),
				'transients'   => 0,     // Add missing key expected by logged-user.php
				'object_cache' => 0,    // Add missing key expected by logged-user.php
			);

			// 1. Start with a clean slate - clear all runtime variables
			self::$runtime_cache = array();
			self::$key_cache     = array();
			self::$group_keys    = array();
			self::$loaded_groups = array();

			// Perform a single batch transient deletion when running on DB transients (no object cache).
			if ( ! self::is_object_cache_truly_functional() ) {
				$transient_stats                = self::delete_transients_from_db( self::PREFIX );
				$stats['transients']            = $transient_stats['transients'];
				self::$transients_batch_deleted = true;
			}

			// 3. Flush each cache group (O(1) generation bump on object cache; runtime/options reset everywhere)
			foreach ( array_keys( self::$default_ttls ) as $group ) {
				if ( $group === 'default' ) {
					continue;
				}
				$group_stats = self::clear_group_with_dependencies( $group, null, false );

				$stats['runtime'] += $group_stats['runtime'];

				if ( self::is_object_cache_truly_functional() ) {
					$stats['persistent']   += $group_stats['persistent'];
					$stats['object_cache'] += $group_stats['persistent'];
				} else {
					$stats['persistent'] += $group_stats['persistent'];
				}

				$stats['wordpress'] += $group_stats['wordpress'];

				$stats['groups'][ $group ] = $group_stats;
			}

			self::$transients_batch_deleted = false;

			return $stats;
		} finally {
			frl_is_already_running( $guard, true );
		}
	}

	/**
	 * Hydrate a result array from the runtime cache for all known keys of a group.
	 *
	 * Shared by get_multi()'s "already loaded" and "object cache, keys unknown"
	 * paths, which both need to rebuild a [key => value] map from the group's
	 * tracked cache keys and whatever currently lives in the runtime cache.
	 *
	 * @param string $group Cache group name.
	 * @return array Associative array of found values keyed by the unprefixed key.
	 */
	private static function hydrate_result_from_group_keys( string $group ): array {
		$result           = array();
		$group_prefix     = $group . '_';
		$prefix_len       = strlen( $group_prefix );
		$group_cache_keys = self::$group_keys[ $group ] ?? array();

		foreach ( array_keys( $group_cache_keys ) as $cache_key ) {
			if ( isset( self::$runtime_cache[ $cache_key ] ) ) {
				$key            = substr( $cache_key, $prefix_len );
				$result[ $key ] = self::$runtime_cache[ $cache_key ];
			}
		}

		return $result;
	}

	/**
	 * Get multiple values from cache.
	 *
	 * @param string $group Cache group name.
	 * @param array|null $keys Array of keys to fetch, or null to fetch all keys in group.
	 * @param bool $return_values Whether to build and return the values array (default true).
	 * @return array|null Associative array of found values, or null if $return_values is false.
	 */
	public static function get_multi( $group, $keys = null, $return_values = true ) {
		if ( self::should_bypass() ) {
			return $return_values ? array() : null;
		}

		$result = array();

		// If $keys is null, retrieve all keys for the group
		if ( $keys === null ) {
			// Check if we've already loaded all keys for this group in this request
			if ( isset( self::$loaded_groups[ $group ] ) ) {
				if ( $return_values ) {
					$result = self::hydrate_result_from_group_keys( $group );
				}
				return $return_values ? $result : null;
			}

			// For persistent groups
			if ( isset( self::$persistent_groups_map[ $group ] ) ) {
				// Transient case - can query the database
				if ( ! self::is_object_cache_truly_functional() ) {
					global $wpdb;
					$prefix         = '_transient_' . self::PREFIX . $group . '_';
					$timeout_prefix = '_transient_timeout_' . self::PREFIX . $group . '_';

					// Ensure clean database state
					frl_flush_db();

					// Query all transients for this group, INCLUDING TIMEOUT VALUES
					$query = $wpdb->prepare(
						"SELECT option_name, option_value
                         FROM $wpdb->options
                         WHERE option_name LIKE %s OR option_name LIKE %s",
						$wpdb->esc_like( $prefix ) . '%',
						$wpdb->esc_like( $timeout_prefix ) . '%'
					);

						$db_results = self::safe_db_query( $query, null, 'load_all_group_transients' );
					if ( $db_results === null ) {
						return $return_values ? $result : null;
					}

						// Prepare arrays for both values and WordPress's option cache
						$wp_cache   = array();
						$transients = array();
						$timeouts   = array();

						// Separate transient values from timeout values
					foreach ( $db_results as $row ) {
						// Add all results to WordPress option cache
						$wp_cache[ $row->option_name ] = $row->option_value;

						// Organize by value or timeout
						if ( str_starts_with( $row->option_name, $timeout_prefix ) ) {
							$key              = str_replace( $timeout_prefix, '', $row->option_name );
							$timeouts[ $key ] = $row->option_value;
						} else {
							$key                = str_replace( $prefix, '', $row->option_name );
							$transients[ $key ] = self::unwrap_transient_value( maybe_unserialize( $row->option_value ) );
						}
					}

						// Drop rows whose timeout has passed; get_transient() would treat them as misses.
					$now = time();
					foreach ( $transients as $key => $value ) {
						if ( isset( $timeouts[ $key ] ) && (int) $timeouts[ $key ] < $now ) {
							unset( $transients[ $key ] );
						}
					}

						// Store values in our result (not including timeout values)
					if ( $return_values ) {
						foreach ( $transients as $key => $value ) {
							$result[ $key ] = $value;

							// Key already carries group + language: generate_key() would prefix them twice.
							self::set_runtime( $group . '_' . $key, $value, $group );
						}
					} else {
						// Still populate runtime cache if not returning values
						foreach ( $transients as $key => $value ) {
							self::set_runtime( $group . '_' . $key, $value, $group );
						}
					}

						// Inject into WordPress option cache - both values and timeouts
					if ( ! empty( $wp_cache ) ) {
						wp_cache_add_multiple( $wp_cache, 'options' );
					}

						// Mark this group as fully loaded
						self::$loaded_groups[ $group ] = true;
				} else {
					// Object cache case: keys cannot be enumerated from the object
					// cache, so only the runtime cache can be hydrated. Do NOT mark
					// the group as fully loaded — that flag means "the complete set
					// was loaded" (transient path only); setting it here would make
					// later get_multi($group, null) calls return a partial set as if
					// it were complete.
					if ( $return_values ) {
						$result = self::hydrate_result_from_group_keys( $group );
					}
				}
			}

			return $return_values ? $result : null;
		}

		// Original behavior for non-null $keys
		if ( empty( $keys ) ) {
			return $return_values ? array() : null;
		}

		// --- Step 1: Pre-generate keys and check runtime cache ---
		$missing_keys_map = array(); // [original_key => generated_cache_key]
		foreach ( $keys as $key ) {
			$cache_key = self::generate_key( $group, $key );
			$data      = self::get_runtime( $cache_key );

			if ( $data !== null ) {
				if ( $return_values ) {
					$result[ $key ] = $data;
				}
			} else {
				$missing_keys_map[ $key ] = $cache_key;
			}
		}

		if ( empty( $missing_keys_map ) ) {
			return $return_values ? $result : null;
		}

		// --- Step 2: Batch load from Object Cache if functional ---
		if ( self::is_object_cache_truly_functional() ) {
			$generated_keys = array_values( $missing_keys_map );
			$wp_cache_group = self::PREFIX . $group;

			// Use wp_cache_get_multiple for modern WP, fallback to sequential for older versions
			$batch_results = function_exists( 'wp_cache_get_multiple' )
				? wp_cache_get_multiple( $generated_keys, $wp_cache_group )
				: array_combine( $generated_keys, array_map( fn( $k ) => wp_cache_get( $k, $wp_cache_group ), $generated_keys ) );

			foreach ( $missing_keys_map as $original_key => $cache_key ) {
				$data = $batch_results[ $cache_key ] ?? false;
				if ( $data !== false ) {
					// Unwrap the falsey sentinel so a cached false matches the transient path.
					$data = self::unwrap_transient_value( $data );
					if ( $return_values ) {
						$result[ $original_key ] = $data;
					}
					self::set_runtime( $cache_key, $data, $group );
					unset( $missing_keys_map[ $original_key ] );
				}
			}
		}

		// --- Step 3: Batch load from Transients (with chunking) if fallback enabled ---
		if ( ! empty( $missing_keys_map ) && self::use_transient_fallback( $group ) ) {
			global $wpdb;
			frl_flush_db();

			$missing_original_keys = array_keys( $missing_keys_map );
			$chunks                = array_chunk( $missing_original_keys, 100 );

			foreach ( $chunks as $chunk ) {
				$all_db_keys          = array();
				$chunk_generated_keys = array();

				foreach ( $chunk as $original_key ) {
					$cache_key                             = $missing_keys_map[ $original_key ];
					$chunk_generated_keys[ $original_key ] = $cache_key;
					$all_db_keys[]                         = '_transient_' . self::PREFIX . $cache_key;
					$all_db_keys[]                         = '_transient_timeout_' . self::PREFIX . $cache_key;
				}

				$placeholders = implode( ',', array_fill( 0, count( $all_db_keys ), '%s' ) );
				$query        = $wpdb->prepare(
					"SELECT option_name, option_value FROM $wpdb->options WHERE option_name IN ($placeholders)",
					$all_db_keys
				);

				$db_results         = self::safe_db_query( $query, array(), 'batch_load_transients', OBJECT_K );
				$wp_cache_to_inject = array();

				foreach ( $chunk as $original_key ) {
					$cache_key = $chunk_generated_keys[ $original_key ];
					$t_key     = '_transient_' . self::PREFIX . $cache_key;
					$to_key    = '_transient_timeout_' . self::PREFIX . $cache_key;

					if ( isset( $db_results[ $t_key ] ) ) {
						// Expired but not yet purged: treat as a miss.
						if ( isset( $db_results[ $to_key ] ) && (int) $db_results[ $to_key ]->option_value < time() ) {
							continue;
						}
						$value = self::unwrap_transient_value( maybe_unserialize( $db_results[ $t_key ]->option_value ) );
						if ( $return_values ) {
							$result[ $original_key ] = $value;
						}
						self::set_runtime( $cache_key, $value, $group );
						$wp_cache_to_inject[ $t_key ] = $db_results[ $t_key ]->option_value;

						if ( isset( $db_results[ $to_key ] ) ) {
							$wp_cache_to_inject[ $to_key ] = $db_results[ $to_key ]->option_value;
						}
					}
				}

				if ( ! empty( $wp_cache_to_inject ) ) {
					wp_cache_add_multiple( $wp_cache_to_inject, 'options' );
				}
			}
		}

		return $return_values ? $result : null;
	}

	/**
	 * Preload multiple cache keys without returning their values.
	 *
	 * @param string $group Cache group name.
	 * @param array|null $keys Array of keys to preload, or null to preload all.
	 * @return void
	 */
	public static function preload_multi( $group, $keys = null ) {
		self::get_multi( $group, $keys, false );
	}

	/**
	 * Clear cache group with its dependencies.
	 *
	 * @param string $group Cache group name.
	 * @param string|null $key Optional specific key to clear (null clears entire group).
	 * @param bool $include_dependencies Whether to clear dependent caches too.
	 * @return array{runtime: int, persistent: int, wordpress: int, dependencies: array} Stats about what was cleared.
	 */
	public static function clear_group_with_dependencies(
		string $group,
		?string $key = null,
		bool $include_dependencies = true
	) {
		// Warn if group is not recognized in any configuration array
		if ( ! isset( self::$default_ttls[ $group ] ) && ! isset( self::$persistent_groups_map[ $group ] ) ) {
			if ( function_exists( 'frl_log' ) ) {
				frl_log( "Cache: unrecognized group '{group}' — using defaults", array( 'group' => $group ) );
			}
		}

		// Only track full group clears (not single-key clears)
		if ( $key === null ) {
			if ( isset( self::$groups_cleared[ $group ] ) ) {
				// Already cleared this group in this request
				return array(
					'runtime'      => 0,
					'persistent'   => 0,
					'wordpress'    => 0,
					'dependencies' => array(),
				);
			}
			self::$groups_cleared[ $group ] = true;
		}

		$stats = array(
			'runtime'      => 0,
			'persistent'   => 0,
			'wordpress'    => 0,
			'dependencies' => array(),
		);

		++self::$cascade_depth;

		try {
			// 1. Clear persistent storage (transients or object cache)
			if ( $key !== null ) {
				// Clear specific key
				$cache_key = self::generate_key( $group, $key );
				// Clear from all storage mechanisms
				if ( self::is_object_cache_truly_functional() ) {
					wp_cache_delete( $cache_key, self::PREFIX . $group );
					++$stats['persistent'];
				} elseif ( self::use_transient_fallback( $group ) ) {
					delete_transient( self::PREFIX . $cache_key );
					++$stats['persistent'];
				}

				// Clear from runtime cache
				if ( isset( self::$runtime_cache[ $cache_key ] ) ) {
					self::remove_runtime_item( $cache_key, $group );
					++$stats['runtime'];
				}
			} else {
				// Clear entire group
				$stats['persistent'] += self::purge_group_storage( $group );
				$stats['runtime']    += self::purge_group_runtime( $group );

				// Also clear the group's "fully loaded" status
				if ( isset( self::$loaded_groups[ $group ] ) ) {
					unset( self::$loaded_groups[ $group ] );
					++$stats['runtime'];
				}
			}

			// 2. Handle WordPress built-in caches (for common cases)
			if ( $group === 'options' ) {
				self::reset_options_caches( $stats );
			}

			// 3. Handle dependencies only for full-group clears
			if ( $key === null && $include_dependencies && isset( self::$cache_dependencies[ $group ] ) ) {
				foreach ( self::$cache_dependencies[ $group ] as $dependent_group ) {
					$stats['dependencies'][ $dependent_group ] = self::clear_group_with_dependencies(
						$dependent_group,
						null,
						true
					);
				}
			}
		} finally {
			--self::$cascade_depth;
			if ( self::$cascade_depth === 0 ) {
				self::$groups_cleared = array();
			}
		}

		return $stats;
	}

	/**
	 * Clear persistent storage for a group.
	 *
	 * On object cache (Redis/Memcached/APCu), bumps the group's generation counter
	 * in O(1) without scanning or blocking. On DB transients, deletes rows physically
	 * so wp_options does not accumulate dead entries.
	 *
	 * @param string $group Cache group name.
	 * @return int Number of items cleared (1 on generation bump, row count on transients).
	 */
	private static function purge_group_storage( $group ) {
		if ( self::is_object_cache_truly_functional() ) {
			self::bump_group_generation( (string) $group );
			return 1;
		}

		if ( self::use_transient_fallback( $group ) ) {
			if ( self::$transients_batch_deleted ) {
				return 0;
			}
			$result = self::clear_transients( $group );
			return $result['transients'];
		}

		return 0;
	}

	/**
	 * Resolve the active Redis backend for keyspace operations.
	 *
	 * Abstracts the two supported Redis drop-ins so flush/count/measure share
	 * one detection path:
	 *   - "dropin": the Till Krüss "Redis Object Cache" drop-in
	 *     (redis_instance()/build_key()/redis_status()).
	 *   - "ocp": Object Cache Pro (RedisCachePro\ObjectCaches\ObjectCacheInterface),
	 *     which exposes client()/config() instead.
	 *
	 * @return array{client: object, flavor: string, version: string, prefix: string, cluster: bool}|null
	 */
	private static function get_redis_backend(): ?array {
		global $wp_object_cache;

		if ( ! is_object( $wp_object_cache ) ) {
			return null;
		}

		// Flavor A — Till Krüss "Redis Object Cache" drop-in.
		if ( method_exists( $wp_object_cache, 'redis_instance' )
			&& method_exists( $wp_object_cache, 'build_key' )
			&& method_exists( $wp_object_cache, 'redis_status' )
			&& $wp_object_cache->redis_status()
		) {
			$client = $wp_object_cache->redis_instance();
			if ( ! is_object( $client ) || ! method_exists( $client, 'eval' ) ) {
				return null;
			}

			return array(
				'client'  => $client,
				'flavor'  => 'dropin',
				'version' => method_exists( $wp_object_cache, 'redis_version' )
					? (string) $wp_object_cache->redis_version()
					: '',
				'prefix'  => '',
				'cluster' => false,
			);
		}

		// Flavor B — Object Cache Pro. Detected by API shape (client()/config())
		// plus a Redis class name, so there is no hard dependency on OCP namespaces.
		if ( method_exists( $wp_object_cache, 'client' )
			&& method_exists( $wp_object_cache, 'config' )
			&& str_contains( strtolower( (string) get_class( $wp_object_cache ) ), 'redis' )
		) {
			$client = $wp_object_cache->client();
			if ( ! is_object( $client ) ) {
				return null;
			}

			$config = $wp_object_cache->config();
			if ( ! is_object( $config ) ) {
				return null;
			}

			return array(
				'client'  => $client,
				'flavor'  => 'ocp',
				'version' => '',
				'prefix'  => (string) ( $config->prefix ?? '' ),
				'cluster' => (bool) ( $config->cluster ?? false ),
			);
		}

		return null;
	}

	/**
	 * Build the literal Redis key prefix for a cache group's current generation.
	 *
	 * @param array  $backend Backend descriptor from get_redis_backend().
	 * @param string $group   Plugin cache group (without FRL prefix).
	 * @return string Literal Redis key prefix (including current generation).
	 */
	private static function redis_group_prefix( array $backend, string $group ): string {
		global $wp_object_cache;

		$gen_prefix = $group . '_g' . self::get_group_generation( $group ) . '_';

		if ( 'ocp' === $backend['flavor'] ) {
			$group_seg = str_replace( ':', '-', self::PREFIX . $group );
			if ( ! empty( $backend['cluster'] ) ) {
				$group_seg = '{' . $group_seg . '}';
			}
			$blog    = is_multisite() ? get_current_blog_id() . ':' : '';
			$literal = str_replace( ' ', '-', $backend['prefix'] . ':' . $blog . $group_seg . ':' . $gen_prefix );
			return strtolower( ltrim( $literal, ':' ) );
		}

		// Drop-in: build_key() supplies its own salt/blog prefix.
		return substr( $wp_object_cache->build_key( $gen_prefix . '*', self::PREFIX . $group ), 0, -1 );
	}

	/**
	 * Resolve the Redis server version for the active backend.
	 *
	 * @param array $backend Backend descriptor from get_redis_backend().
	 * @return string Version string, or '' when unknown.
	 */
	private static function redis_backend_version( array $backend ): string {
		if ( '' !== $backend['version'] ) {
			return $backend['version'];
		}

		if ( 'ocp' === $backend['flavor'] ) {
			try {
				$info = $backend['client']->info( 'server' );
				if ( is_array( $info ) && isset( $info['redis_version'] ) ) {
					return (string) $info['redis_version'];
				}
			} catch ( \Throwable $e ) {
				// Ignore — callers fall back to STRLEN-based sizing.
			}
		}

		return '';
	}

	/**
	 * Non-blocking chunked Redis SCAN over the active generation of each group.
	 *
	 * Uses iterative PHP scan() with COUNT 500 so Redis serves other clients between
	 * chunks (never a blocking Lua EVAL). Used only by admin Cache Dashboard diagnostics.
	 *
	 * @param string[] $groups   Cache groups to scan.
	 * @param callable $on_match Callback( string $group, string $redis_key, object $redis, array $backend ): void.
	 * @param string   $op_label Human-readable operation label for failure logs.
	 * @return bool True if scan completed, false if unavailable or failed.
	 */
	private static function scan_redis_groups( array $groups, callable $on_match, string $op_label ): bool {
		if ( empty( $groups ) || ! self::is_object_cache_truly_functional() ) {
			return false;
		}

		$provider = self::get_provider_details();
		if ( ! str_contains( strtolower( (string) ( $provider['slug'] ?? '' ) ), 'redis' ) ) {
			return false;
		}

		$backend = self::get_redis_backend();
		if ( $backend === null ) {
			return false;
		}

		$redis = $backend['client'];
		if ( ! method_exists( $redis, 'scan' ) ) {
			return false;
		}

		$is_predis = is_a( $redis, 'Predis\Client' );

		try {
			foreach ( array_values( $groups ) as $group ) {
				$prefix  = self::redis_group_prefix( $backend, (string) $group );
				$pattern = $prefix . '*';
				$cursor  = $is_predis ? '0' : null;
				$guard   = 0;

				do {
					if ( $is_predis ) {
						$resp   = $redis->scan( $cursor, array( 'MATCH' => $pattern, 'COUNT' => 500 ) );
						$cursor = is_array( $resp ) && isset( $resp[0] ) ? (string) $resp[0] : '0';
						$keys   = is_array( $resp ) && isset( $resp[1] ) && is_array( $resp[1] ) ? $resp[1] : array();
					} else {
						$keys = $redis->scan( $cursor, $pattern, 500 );
						if ( false === $keys ) {
							$keys = array();
						}
					}

					foreach ( $keys as $redis_key ) {
						if ( is_string( $redis_key ) && str_starts_with( $redis_key, $prefix ) ) {
							$on_match( (string) $group, $redis_key, $redis, $backend );
						}
					}

					++$guard;
				} while ( ( $is_predis ? '0' !== $cursor : 0 !== (int) $cursor ) && $guard < 5000 );
			}
		} catch ( \Throwable $e ) {
			frl_log(
				'FRL Cache: ' . $op_label . ' failed, falling back: {error}',
				array( 'error' => $e->getMessage() ),
				false
			);
			return false;
		}

		return true;
	}

	/**
	 * Count active-generation persistent cache keys per group on Redis (non-blocking chunked SCAN).
	 *
	 * @param string[] $groups Cache groups to count.
	 * @return array<string,int>|null Map of group => key count, or null if unavailable.
	 */
	public static function count_groups_redis( array $groups ): ?array {
		$counts = array_fill_keys( array_values( $groups ), 0 );

		$ok = self::scan_redis_groups(
			$groups,
			static function ( string $group ) use ( &$counts ): void {
				++$counts[ $group ];
			},
			'Redis group count'
		);

		return $ok ? $counts : null;
	}

	/**
	 * Measure active-generation persistent cache size per group on Redis (non-blocking chunked SCAN).
	 *
	 * @param string[] $groups Cache groups to measure.
	 * @return array<string,int>|null Map of group => bytes, or null if unavailable.
	 */
	public static function measure_groups_redis( array $groups ): ?array {
		$sizes           = array_fill_keys( array_values( $groups ), 0 );
		$use_memory_call = null;

		$ok = self::scan_redis_groups(
			$groups,
			static function ( string $group, string $redis_key, object $redis, array $backend ) use ( &$sizes, &$use_memory_call ): void {
				if ( null === $use_memory_call ) {
					$version         = ( 'ocp' === $backend['flavor'] ) ? '' : self::redis_backend_version( $backend );
					$use_memory_call = ( '' !== $version && version_compare( $version, '4.0.0', '>=' ) && method_exists( $redis, 'rawCommand' ) );
				}

				$bytes = 0;
				if ( $use_memory_call ) {
					$res   = $redis->rawCommand( 'MEMORY', 'USAGE', $redis_key );
					$bytes = is_numeric( $res ) ? (int) $res : 0;
				} elseif ( method_exists( $redis, 'strlen' ) ) {
					$res   = $redis->strlen( $redis_key );
					$bytes = is_numeric( $res ) ? (int) $res : 0;
				}
				$sizes[ $group ] += $bytes;
			},
			'Redis group size measurement'
		);

		return $ok ? $sizes : null;
	}

	/**
		* Clear runtime cache for a group.
	 *
	 * @param string $group Cache group name.
	 * @return int Number of items cleared.
	 */
	private static function purge_group_runtime( $group ) {
		if ( ! isset( self::$group_keys[ $group ] ) ) {
			return 0;
		}

		$count = count( self::$group_keys[ $group ] );
		$keys  = array_keys( self::$group_keys[ $group ] );

		foreach ( $keys as $cache_key ) {
			unset( self::$runtime_cache[ $cache_key ] );
		}

		// Remove the entire group index at once
		unset( self::$group_keys[ $group ] );

		return $count;
	}

	/**
	 * Reset WordPress and plugin option caches.
	 *
	 * @param array &$stats Stats array to update with cleared counts.
	 * @return void
	 */
	private static function reset_options_caches( &$stats ) {
		// If already reset in this request, skip redundant operations.
		// __CLASS__ is valid here (method of this class). If switching to
		// __METHOD__, first confirm no other method reuses __CLASS__ as a guard key.
		if ( frl_is_already_running( __CLASS__ ) ) {
			return;
		}

		// Reset the static cache in frl_get_option only for options group.
		// Intentionally NOT clearing wp_cache_delete('alloptions', 'options')
		// because that invalidates WordPress's entire autoloaded-options cache,
		// forcing wp_load_alloptions() to re-read every option from wp_options
		// on the very next page load — a site-wide performance hit.
		// Our plugin's options are cached in the frl_cache_* Redis group (cleared
		// above by clear_group_with_dependencies), and frl_get_option has its own
		// static cache reset below. WordPress's alloptions cache belongs to WP
		// core; clearing it is unnecessary and harmful.
		++$stats['wordpress'];

		// Reset the static cache in frl_get_option only for options group
		frl_get_option( '__reset__' );
		++$stats['runtime'];

		// No pre_option_frl_* filter removal needed here — frl_update_option()
		// already calls remove_all_filters() before each write, and
		// frl_get_plugin_options_db() reads directly from $wpdb.

		// If reset_options_caches are called multiple times
		// for the 'options' group in a single request, the operations
		// wp_cache_delete('alloptions', 'options') and frl_get_option('__reset__') are idempotent and relatively cheap, with minimal impact.
		frl_is_already_running( __CLASS__, true );
	}

	/**
	 * Safe database query wrapper with error handling and fallback.
	 *
	 * @param string $query The SQL query to execute.
	 * @param mixed $fallback Fallback value to return on error.
	 * @param string $operation Description of operation for logging.
	 * @param string $output Optional output type (OBJECT, ARRAY_A, ARRAY_N, OBJECT_K).
	 * @return mixed Query results or fallback on error.
	 */
	public static function safe_db_query( $query, $fallback = array(), $operation = 'cache_query', $output = OBJECT ) {
		global $wpdb;

		// Execute query with output type (callers handle frl_flush_db() strategically)
		$results = $wpdb->get_results( $query, $output );

		// Check for database errors
		if ( $wpdb->last_error ) {
			frl_log(
				'FRL Cache DB Error in {operation}: {error}',
				array(
					'operation' => $operation,
					'error'     => $wpdb->last_error,
				)
			);
			frl_log( 'FRL Cache Query: {query}', array( 'query' => $query ) );
			return $fallback;
		}

		// Check for null results (connection issues, etc.)
		if ( $results === null ) {
			frl_log( 'FRL Cache DB Warning in {operation}: Query returned null', array( 'operation' => $operation ) );
			return $fallback;
		}

		return $results;
	}

	/**
	 * Safe database variable query wrapper.
	 *
	 * @param string $query The SQL query to execute.
	 * @param mixed $fallback Fallback value to return on error.
	 * @param string $operation Description of operation for logging.
	 * @return mixed Query result or fallback on error.
	 */
	public static function safe_db_get_var( $query, $fallback = 0, $operation = 'cache_var_query' ) {
		global $wpdb;

		// Execute query (callers handle frl_flush_db() strategically)
		$result = $wpdb->get_var( $query );

		// Check for database errors
		if ( $wpdb->last_error ) {
			frl_log(
				'FRL Cache DB Error in {operation}: {error}',
				array(
					'operation' => $operation,
					'error'     => $wpdb->last_error,
				)
			);
			frl_log( 'FRL Cache Query: {query}', array( 'query' => $query ) );
			return $fallback;
		}

		return $result;
	}

	/**
	 * Purge cache lightly, excluding heavy groups and dependencies.
	 *
	 * @return array{runtime: int, persistent: int, wordpress: int, transients: int, object_cache: int, skipped_groups: array, groups?: array}|array{} Cache clearing stats.
	 */
	public static function purge_light() {
		if ( frl_is_already_running( __METHOD__ ) ) {
			return array();
		}

		try {
			// Reset the cleared groups tracker for this batch operation
			self::$groups_cleared = array();

			$stats = array(
				'runtime'        => 0,
				'persistent'     => 0,
				'wordpress'      => 0,
				'transients'     => 0,
				'object_cache'   => 0,
				'skipped_groups' => FRL_CACHE_HEAVY_GROUPS,
			);

			// Same split as purge_all(): one counter per storage backend.
			$object_cache = self::is_object_cache_truly_functional();

			// Get all defined groups from TTL config (excluding the 'default' fallback TTL scalar).
			$all_groups = array_diff( array_keys( self::$default_ttls ), array( 'default' ) );

			foreach ( $all_groups as $group ) {
				// Skip heavy groups
				if ( isset( self::$heavy_groups_map[ $group ] ) ) {
					continue;
				}

				// Clear group WITHOUT dependencies
				$group_stats = self::clear_group_with_dependencies( $group, null, false );

				// Aggregate statistics
				$stats['runtime']    += $group_stats['runtime'];
				$stats['persistent'] += $group_stats['persistent'];
				$stats['wordpress']  += $group_stats['wordpress'];

				if ( $object_cache ) {
					$stats['object_cache'] += $group_stats['persistent'];
				} else {
					$stats['transients'] += $group_stats['persistent'];
				}

				// Store group-specific stats too
				$stats['groups'][ $group ] = $group_stats;
			}

			// Explicitly clear key caches if needed, but not full runtime
			self::$key_cache = array();

			return $stats;
		} finally {
			frl_is_already_running( $guard, true );
		}
	}

	/**
	 * Get runtime cache data for display purposes.
	 *
	 * @return array{runtime_cache: array, key_cache: array, group_keys: array, lru: array, loaded_groups: array, groups_cleared: array, max_runtime_items: int} Runtime cache data.
	 */
	public static function get_runtime_cache_data() {
		return array(
			'runtime_cache'     => self::$runtime_cache,
			'key_cache'         => self::$key_cache,
			'group_keys'        => self::$group_keys,
			'lru'               => array( 'access_order' => array_keys( self::$runtime_cache ) ),
			'loaded_groups'     => self::$loaded_groups,
			'groups_cleared'    => self::$groups_cleared,
			'max_runtime_items' => self::$max_runtime_items,
		);
	}
}
