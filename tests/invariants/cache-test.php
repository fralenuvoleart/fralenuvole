<?php
/**
 * Invariant: Cache subsystem contracts — key generation, language-group scoping,
 * group config consistency, O(1) generation purges, and translated-meta cleanup.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/wp-stub.php';
require __DIR__ . '/lib/assert.php';

// --- Cache key generation contract ---
require FRL_TEST_PLUGIN_DIR . 'config/config-cache.php';
require FRL_TEST_PLUGIN_DIR . 'core/cache/class-cache-manager.php';

frl_test_reset();

$state              = &frl_test_state();
$state['language']  = 'it';
$state['languages'] = array( 'en', 'it' );

$language_groups = new ReflectionProperty( Frl_Cache_Manager::class, 'language_groups_map' );
$language_groups->setAccessible( true );
$language_groups->setValue( null, array_flip( FRL_CACHE_LANGUAGE_GROUPS ) );

$generate_key = new ReflectionMethod( Frl_Cache_Manager::class, 'generate_key' );
$generate_key->setAccessible( true );

frl_test_ok( in_array( 'permalinks', FRL_CACHE_LANGUAGE_GROUPS, true ), 'permalinks is a language group' );
frl_test_ok( ! in_array( 'rewriter', FRL_CACHE_LANGUAGE_GROUPS, true ), 'rewriter is not a language group' );

// 1. A language-group writer uses the current language.
$written = $generate_key->invoke( null, 'permalinks', 'abc', null );
frl_test_same( 'permalinks_it_abc', $written, 'language-group key uses the current language' );

// 2. A clearer that passes the language explicitly matches the writer's key.
$cleared = $generate_key->invoke( null, 'permalinks', 'abc', 'it' );
frl_test_same( $written, $cleared, 'explicit-language clear key equals the writer key' );

// 3. Another language is a different entry.
$other = $generate_key->invoke( null, 'permalinks', 'abc', 'en' );
frl_test_same( 'permalinks_en_abc', $other, 'other language uses its own prefix' );
frl_test_ok( $written !== $other, 'languages never share a key' );

// 4. A non-language group ignores the language argument.
$non_language = $generate_key->invoke( null, 'rewriter', 'k', 'en' );
frl_test_same( 'rewriter_k', $non_language, 'non-language group ignores the language argument' );

// 5. Hierarchical paths are hashed, so "a/b" and "ab" cannot collide.
$path_slug = $generate_key->invoke( null, 'shortcodes', array( 'a/b' ), null );
$flat_slug = $generate_key->invoke( null, 'shortcodes', array( 'ab' ), null );
frl_test_ok( $path_slug !== $flat_slug, 'hashed array keys keep "a/b" and "ab" distinct' );
frl_test_same(
	$generate_key->invoke( null, 'shortcodes', array( 'a/b' ), null ),
	$path_slug,
	'array-key hashing is stable'
);

// --- Translated-meta cache invalidation ---
require FRL_TEST_PLUGIN_DIR . 'core/cache/cache-cleanup.php';

frl_test_reset();

$state              = &frl_test_state();
$state['languages'] = array( 'en', 'it' );
$state['language']  = 'en';
frl_test_set_option( 'frl_translation_version', 3 );

/**
 * Reset recorded cache operations.
 *
 * @return void
 */
function frl_test_reset_cache_calls(): void {
	$state                     = &frl_test_state();
	$state['clears']           = array();
	$state['clear_keys_calls'] = array();
}

// 1. No tracking list in any language: zero deletes.
frl_test_reset_cache_calls();
frl_clear_tracked_meta_cache( 'post', 5 );
frl_test_same( 0, count( $state['clear_keys_calls'] ), 'no tracked list issues no key deletes' );
frl_test_same( 0, count( $state['clears'] ), 'no tracked list issues no group clears' );

// 2. A list cached under another language is found and unioned.
$state['cache']['metafields|it|translation_postmeta_keys_5'] = array( 'field_a', 'field_b' );
frl_test_reset_cache_calls();
frl_clear_tracked_meta_cache( 'post', 5 );
frl_test_same( 1, count( $state['clear_keys_calls'] ), 'one batch clear per tracked object' );
frl_test_same(
	array( 'translation_postmeta_keys_5', 'translation_postmeta_5_field_a_3', 'translation_postmeta_5_field_b_3' ),
	$state['clear_keys_calls'][0][1],
	'clears the list and every tracked data key'
);
frl_test_same( array( 'en', 'it' ), $state['clear_keys_calls'][0][2], 'clears in every active language' );

// 3. Overlapping lists across languages are de-duplicated.
$state['cache']['metafields|en|translation_postmeta_keys_5'] = array( 'field_a' );
$state['cache']['metafields|it|translation_postmeta_keys_5'] = array( 'field_a', 'field_c' );
frl_test_reset_cache_calls();
frl_clear_tracked_meta_cache( 'post', 5 );
frl_test_same(
	array( 'translation_postmeta_keys_5', 'translation_postmeta_5_field_a_3', 'translation_postmeta_5_field_c_3' ),
	$state['clear_keys_calls'][0][1],
	'overlapping language lists are unioned without duplicates'
);

// 4. A list stored under a language that is no longer active is unreachable
// from the per-object clear (by design), so deleting the language purges the
// whole group instead.
$state['cache'] = array( 'metafields|fr|translation_postmeta_keys_5' => array( 'field_a' ) );
frl_test_reset_cache_calls();
frl_clear_tracked_meta_cache( 'post', 5 );
frl_test_same( 0, count( $state['clear_keys_calls'] ), 'removed language is not reachable per object' );

frl_clear_metafields_on_language_delete( 12, 34, 'language' );
frl_test_same( 1, count( $state['clears'] ), 'deleting a language purges the metafields group' );
frl_test_same( array( 'metafields', null, true ), $state['clears'][0], 'purge clears the whole group across languages' );

// 5. Deleting any other term leaves metafields alone.
frl_test_reset_cache_calls();
frl_clear_metafields_on_language_delete( 12, 34, 'category' );
frl_test_same( 0, count( $state['clears'] ), 'deleting a non-language term does not purge metafields' );

// --- Cache configuration & manager invariants ---
// 4. Cache config consistency: every heavy & language group is in persistent groups and has a TTL.
frl_test_ok( in_array( 'shortcodes', FRL_CACHE_HEAVY_GROUPS, true ), 'FRL_CACHE_HEAVY_GROUPS contains shortcodes' );
frl_test_ok( ! in_array( 'shortodes', FRL_CACHE_HEAVY_GROUPS, true ), 'FRL_CACHE_HEAVY_GROUPS has no shortodes typo' );

foreach ( FRL_CACHE_HEAVY_GROUPS as $group ) {
	frl_test_ok(
		in_array( $group, FRL_CACHE_PERSISTENT_GROUPS, true ),
		"heavy group '{$group}' is listed in FRL_CACHE_PERSISTENT_GROUPS"
	);
	frl_test_ok(
		isset( FRL_CACHE_TTL[ $group ] ),
		"heavy group '{$group}' has a TTL in FRL_CACHE_TTL"
	);
}
foreach ( FRL_CACHE_LANGUAGE_GROUPS as $group ) {
	frl_test_ok(
		in_array( $group, FRL_CACHE_PERSISTENT_GROUPS, true ),
		"language group '{$group}' is listed in FRL_CACHE_PERSISTENT_GROUPS"
	);
}

// 11. CORE__CACHE-7: dead atomic_clear_group() removed from Frl_Cache_Manager.
$cm_src = file_get_contents( FRL_TEST_PLUGIN_DIR . 'core/cache/class-cache-manager.php' );
frl_test_ok( is_string( $cm_src ) && ! str_contains( $cm_src, 'function atomic_clear_group' ), 'CORE__CACHE-7: dead atomic_clear_group() removed' );

// Explicit $language cache API scoping.
frl_cache_set( 'translations', 'lang_scope_key', 'val_en', null, 'en' );
frl_cache_set( 'translations', 'lang_scope_key', 'val_ru', null, 'ru' );
frl_test_same( 'val_en', frl_cache_get( 'translations', 'lang_scope_key', null, 'en' ), 'Cache API: explicit $language isolates en key' );
frl_test_same( 'val_ru', frl_cache_get( 'translations', 'lang_scope_key', null, 'ru' ), 'Cache API: explicit $language isolates ru key' );

// 31. H3 & M8: O(1) generation-counter purges on object cache, non-blocking scan, negative cache & no LRU.
frl_test_ok(
	! str_contains( $cm_src, 'flush_groups_redis' ) &&
	! str_contains( $cm_src, 'eval_redis_group_scan' ) &&
	str_contains( $cm_src, 'bump_group_generation' ) &&
	str_contains( $cm_src, 'scan_redis_groups' ),
	'H3: Redis purges use O(1) generation counters and dashboard uses non-blocking chunked scan()'
);
frl_test_ok(
	! str_contains( $cm_src, 'Frl_Cache_Lru_Trait' ) &&
	str_contains( $cm_src, 'if ( isset( self::$loaded_groups[ $group ] ) )' ),
	'M8: per-read LRU removed and $loaded_groups acts as negative cache for preloaded transient groups'
);

frl_test_ok(
	! str_contains( $cm_src, 'frl_is_already_running( $guard, true )' ) &&
	str_contains( $cm_src, '(?:_g\d+)?_' ),
	'Regressions #1/#5: purge_light releases __METHOD__ guard; hydrate_result_from_group_keys strips _gN_ prefix'
);

frl_test_done();
