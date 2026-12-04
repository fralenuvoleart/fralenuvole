<?php
/**
 * Invariant: Per-language edit permissions register positive edit_{post_type}_lang_{slug}
 * caps on administrator, enforce implicit opt-in via map_meta_cap and REST insert guard,
 * and expose Copy blocks only on readable language-locked posts.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/wp-stub.php';

// Minimal stubs needed by language-permissions.php beyond wp-stub.php.
$GLOBALS['frl_test_users']       = array();
$GLOBALS['frl_test_posts']       = array();
$GLOBALS['frl_test_post_langs']  = array();
$GLOBALS['frl_test_post_types']  = array( 'page', 'post', 'attachment', 'wp_block' );
$GLOBALS['frl_test_current_uid'] = 0;
$GLOBALS['frl_test_admin_caps']  = array( 'manage_options' => true );
$GLOBALS['frl_test_add_cap_log'] = array();

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public $message;
		public $data;
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() {
			return $this->code;
		}
	}
}

if ( ! function_exists( 'frl_is_multilingual_plugin_active' ) ) {
	function frl_is_multilingual_plugin_active(): bool {
		return true;
	}
}

if ( ! function_exists( 'pll_get_post_types' ) ) {
	function pll_get_post_types( $args = array(), $output = 'names' ) {
		return $GLOBALS['frl_test_post_types'];
	}
}

if ( ! function_exists( 'get_role' ) ) {
	function get_role( $role ) {
		if ( 'administrator' !== $role ) {
			return null;
		}
		return new class() {
			public function has_cap( $cap ) {
				return ! empty( $GLOBALS['frl_test_admin_caps'][ $cap ] );
			}
			public function add_cap( $cap ) {
				$GLOBALS['frl_test_admin_caps'][ $cap ] = true;
				$GLOBALS['frl_test_add_cap_log'][]      = $cap;
			}
		};
	}
}

if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $user_id ) {
		return $GLOBALS['frl_test_users'][ $user_id ] ?? false;
	}
}

if ( ! function_exists( 'is_super_admin' ) ) {
	function is_super_admin( $user_id = false ) {
		return false;
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) $GLOBALS['frl_test_current_uid'];
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return (string) $text;
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'user_can' ) ) {
	function user_can( $user_id, $cap, ...$args ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return false;
		}
		if ( 'read_post' === $cap ) {
			$post = get_post( (int) ( $args[0] ?? 0 ) );
			return $post && 'publish' === $post->post_status && ! empty( $user->allcaps['read'] );
		}
		return ! empty( $user->allcaps[ $cap ] );
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $action = -1 ) {
		return 'nonce_' . md5( (string) $action );
	}
}

// Configure active languages and post types in wp-stub.
$GLOBALS['frl_test']['languages']  = array( 'en', 'ru' );
$GLOBALS['frl_test']['language']   = 'en';
$GLOBALS['frl_test']['post_types'] = array(
	'page' => (object) array( 'cap' => (object) array( 'edit_posts' => 'edit_pages' ) ),
	'post' => (object) array( 'cap' => (object) array( 'edit_posts' => 'edit_posts' ) ),
);

// Site-specific post types allowed for per-language edit caps (multi-site override lives in config-base.php).
if ( ! defined( 'FRL_LANG_CAP_POST_TYPES' ) ) {
	define( 'FRL_LANG_CAP_POST_TYPES', array( 'page', 'post', 'service', 'lp', 'team-member', 'university' ) );
}
$GLOBALS['frl_test']['posts_by_id'] = array(
	10 => (object) array(
		'ID'           => 10,
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_content' => '<!-- wp:paragraph --><p>English page</p><!-- /wp:paragraph -->',
	),
	20 => (object) array(
		'ID'           => 20,
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_content' => '<!-- wp:paragraph --><p>Russian page</p><!-- /wp:paragraph -->',
	),
	30 => (object) array(
		'ID'           => 30,
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_content' => '<!-- wp:paragraph --><p>English post</p><!-- /wp:paragraph -->',
	),
	40 => (object) array(
		'ID'           => 40,
		'post_type'    => 'page',
		'post_status'  => 'trash',
		'post_content' => 'Trashed page',
	),
);

$GLOBALS['frl_test_users'] = array(
	1 => (object) array(
		'ID'      => 1,
		'allcaps' => array(
			'manage_options'    => true,
			'edit_pages'        => true,
			'read'              => true,
			'edit_page_lang_ru' => true,
		),
	),
	2 => (object) array(
		'ID'      => 2,
		'allcaps' => array(
			'edit_pages' => true,
			'edit_posts' => true,
			'read'       => true,
		),
	),
	3 => (object) array(
		'ID'      => 3,
		'allcaps' => array(
			'edit_pages'        => true,
			'edit_posts'        => true,
			'read'              => true,
			'edit_page_lang_ru' => true,
		),
	),
	4 => (object) array(
		'ID'      => 4,
		'allcaps' => array(
			'read'              => true,
			'edit_page_lang_ru' => true,
		),
	),
);

require dirname( __DIR__, 2 ) . '/includes/main/language-permissions.php';

// 1. Syncing caps adds all post_type × language caps to administrator once, then caches via hash.
frl_lang_perms_sync_admin_caps();
frl_test_ok(
	! empty( $GLOBALS['frl_test_admin_caps']['edit_page_lang_en'] )
	&& ! empty( $GLOBALS['frl_test_admin_caps']['edit_page_lang_ru'] )
	&& ! empty( $GLOBALS['frl_test_admin_caps']['edit_post_lang_en'] )
	&& ! empty( $GLOBALS['frl_test_admin_caps']['edit_post_lang_ru'] ),
	'sync_admin_caps registers edit_{post_type}_lang_{slug} on administrator'
);
frl_test_ok(
	empty( $GLOBALS['frl_test_admin_caps']['edit_attachment_lang_en'] )
	&& empty( $GLOBALS['frl_test_admin_caps']['edit_attachment_lang_ru'] ),
	'sync_admin_caps never registers caps for excluded post types'
);
$first_sync_count = count( $GLOBALS['frl_test_add_cap_log'] );
frl_lang_perms_sync_admin_caps();
frl_test_same( $first_sync_count, count( $GLOBALS['frl_test_add_cap_log'] ), 'second sync is a no-op when hash matches' );

// 2. Administrator always bypasses language limits.
frl_test_ok( frl_lang_perms_user_can_edit_lang( 1, 'page', 'en' ), 'admin can edit en page even without edit_page_lang_en' );
frl_test_ok( frl_lang_perms_user_can_edit_lang( 1, 'page', 'ru' ), 'admin can edit ru page' );

// 3. Implicit opt-in: user with NO edit_page_lang_* cap remains unrestricted.
frl_test_ok( frl_lang_perms_user_can_edit_lang( 2, 'page', 'en' ), 'untouched editor can edit en page' );
frl_test_ok( frl_lang_perms_user_can_edit_lang( 2, 'page', 'ru' ), 'untouched editor can edit ru page' );

// 4. Restricted user (has edit_page_lang_ru only): allowed on ru pages, denied on en pages, unrestricted on posts.
frl_test_ok( frl_lang_perms_user_can_edit_lang( 3, 'page', 'ru' ), 'restricted editor can edit ru page' );
frl_test_ok( ! frl_lang_perms_user_can_edit_lang( 3, 'page', 'en' ), 'restricted editor is denied en page' );
frl_test_ok( frl_lang_perms_user_can_edit_lang( 3, 'post', 'en' ), 'restricted page editor stays unrestricted on posts' );

// 5. map_meta_cap enforcement for edit_post, delete_post, publish_post.
$GLOBALS['frl_test']['language'] = 'en';
$denied_edit                     = frl_lang_perms_map_meta_cap( array( 'edit_others_pages' ), 'edit_post', 3, array( 10 ) );
frl_test_same( array( 'do_not_allow' ), $denied_edit, 'map_meta_cap denies edit_post on disallowed language' );

$denied_delete = frl_lang_perms_map_meta_cap( array( 'delete_others_pages' ), 'delete_post', 3, array( 10 ) );
frl_test_same( array( 'do_not_allow' ), $denied_delete, 'map_meta_cap denies delete_post on disallowed language' );

$denied_publish = frl_lang_perms_map_meta_cap( array( 'publish_pages' ), 'publish_post', 3, array( 10 ) );
frl_test_same( array( 'do_not_allow' ), $denied_publish, 'map_meta_cap denies publish_post on disallowed language' );

$allowed_admin = frl_lang_perms_map_meta_cap( array( 'edit_others_pages' ), 'edit_post', 1, array( 10 ) );
frl_test_same( array( 'edit_others_pages' ), $allowed_admin, 'map_meta_cap allows admin on en page' );

$GLOBALS['frl_test']['language'] = 'ru';
$allowed_ru                      = frl_lang_perms_map_meta_cap( array( 'edit_others_pages' ), 'edit_post', 3, array( 20 ) );
frl_test_same( array( 'edit_others_pages' ), $allowed_ru, 'map_meta_cap allows restricted editor on ru page' );

// 6. REST insert guard blocks creating a page in a disallowed language and allows permitted language.
$GLOBALS['frl_test_current_uid'] = 3;
$rest_en_req                     = new class() {
	public function get_param( $key ) {
		return 'lang' === $key ? 'en' : null;
	}
};
$rest_ru_req                     = new class() {
	public function get_param( $key ) {
		return 'lang' === $key ? 'ru' : null;
	}
};
$prepared                        = (object) array( 'post_type' => 'page' );

$res_en = frl_lang_perms_guard_rest_insert( $prepared, $rest_en_req );
frl_test_ok( $res_en instanceof WP_Error && 'frl_lang_forbidden' === $res_en->get_error_code(), 'REST guard blocks disallowed en page insert' );

$res_ru = frl_lang_perms_guard_rest_insert( $prepared, $rest_ru_req );
frl_test_ok( ! ( $res_ru instanceof WP_Error ), 'REST guard allows permitted ru page insert' );

// 7. Copy blocks row action only appears for readable language-locked posts for users who can edit that post type.
$GLOBALS['frl_test']['language'] = 'en';
$GLOBALS['frl_test_current_uid'] = 3;
$actions_locked                  = frl_lang_perms_add_copy_blocks_action( array( 'view' => '<a>View</a>' ), $GLOBALS['frl_test']['posts_by_id'][10] );
frl_test_ok( isset( $actions_locked['frl_copy_blocks'] ), 'Copy blocks shown on language-locked published page' );

$actions_trash = frl_lang_perms_add_copy_blocks_action( array(), $GLOBALS['frl_test']['posts_by_id'][40] );
frl_test_ok( ! isset( $actions_trash['frl_copy_blocks'] ), 'Copy blocks hidden on trashed page' );

$GLOBALS['frl_test_current_uid'] = 4;
$actions_no_edit_cap             = frl_lang_perms_add_copy_blocks_action( array(), $GLOBALS['frl_test']['posts_by_id'][10] );
frl_test_ok( ! isset( $actions_no_edit_cap['frl_copy_blocks'] ), 'Copy blocks hidden for user without edit_pages cap' );

$GLOBALS['frl_test']['language'] = 'ru';
$GLOBALS['frl_test_current_uid'] = 3;
$actions_editable                = frl_lang_perms_add_copy_blocks_action( array(), $GLOBALS['frl_test']['posts_by_id'][20] );
frl_test_ok( ! isset( $actions_editable['frl_copy_blocks'] ), 'Copy blocks hidden on editable ru page' );

// 8. Option exists in config/config-options.php under administration tab with default 0.
$config_src = file_get_contents( dirname( __DIR__, 2 ) . '/config/config-options.php' );
frl_test_ok(
	is_string( $config_src ) && str_contains( $config_src, "'post_lang_edit_caps'" ),
	'post_lang_edit_caps option registered in config/config-options.php'
);

frl_test_done();
