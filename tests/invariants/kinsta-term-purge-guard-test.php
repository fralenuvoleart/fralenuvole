<?php
/**
 * Invariant: frl_thirdparty_guard_kinsta_term_purges replaces Kinsta's
 * unconditional edited_term/delete_term full purges so non-public taxonomies
 * (like Polylang's post_translations updated on post save) never trigger a full
 * cache wipe, while public taxonomies (like category) still purge normally.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/wp-stub.php';

if ( ! defined( 'FRL_DIR_PATH' ) ) {
	define( 'FRL_DIR_PATH', FRL_TEST_PLUGIN_DIR );
}
if ( ! defined( 'FRL_THEMEKIT_STYLE_PRIORITY' ) ) {
	define(
		'FRL_THEMEKIT_STYLE_PRIORITY',
		array(
			'modules' => 20,
		)
	);
}

require_once FRL_TEST_PLUGIN_DIR . 'modules/thirdparty/thirdparty.php';

/**
 * Minimal Kinsta Cache_Purge double counting full purge calls.
 */
class Frl_Test_Kinsta_Cache_Purge {
	public int $full_purges = 0;

	public function purge_complete_caches(): void {
		++$this->full_purges;
	}
}

$purge                   = new Frl_Test_Kinsta_Cache_Purge();
$GLOBALS['kinsta_cache'] = (object) array(
	'kinsta_cache_purge' => $purge,
);

$GLOBALS['frl_test']['taxonomies'] = array(
	'post_translations' => (object) array(
		'name'   => 'post_translations',
		'public' => false,
	),
	'term_translations' => (object) array(
		'name'   => 'term_translations',
		'public' => false,
	),
	'language'          => (object) array(
		'name'   => 'language',
		'public' => false,
	),
	'category'          => (object) array(
		'name'   => 'category',
		'public' => true,
	),
);

// Simulate Kinsta registering its unconditional term hooks at init/5.
add_action( 'edited_term', array( $purge, 'purge_complete_caches' ), 10 );
add_action( 'delete_term', array( $purge, 'purge_complete_caches' ), 10 );

// Run init so our guard (init/20) swaps the callbacks.
do_action( 'init' );

// 1. Non-public taxonomies and unknown taxonomies must NOT trigger full purges.
do_action( 'edited_term', 101, 101, 'post_translations' );
do_action( 'delete_term', 102, 102, 'post_translations' );
do_action( 'edited_term', 103, 103, 'term_translations' );
do_action( 'edited_term', 104, 104, 'language' );
do_action( 'edited_term', 105, 105, 'nonexistent_tax' );
frl_test_same( 0, $purge->full_purges, 'Non-public and unknown taxonomy edits must not trigger full Kinsta purges' );

// 2. Public taxonomies MUST still trigger full purges.
do_action( 'edited_term', 32, 32, 'category' );
frl_test_same( 1, $purge->full_purges, 'Public category edit must still trigger full Kinsta purge' );

do_action( 'delete_term', 32, 32, 'category' );
frl_test_same( 2, $purge->full_purges, 'Public category delete must still trigger full Kinsta purge' );

// 3. Missing $kinsta_cache global is a safe no-op.
unset( $GLOBALS['kinsta_cache'] );
frl_thirdparty_guard_kinsta_term_purges();
frl_thirdparty_kinsta_purge_public_term_only( 32, 32, 'category' );
frl_test_same( 2, $purge->full_purges, 'Missing kinsta_cache global must be a safe no-op' );

frl_test_done();
