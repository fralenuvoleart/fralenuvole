<?php
/**
 * Invariant: Core bootstrap, lifecycle upgrades, options autoload/defaults,
 * access control, admin settings import/export, custom robots.txt, error
 * handling, webhooks, and module file-path safety.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/wp-stub.php';
require __DIR__ . '/lib/assert.php';

if ( ! defined( 'FRL_MODULES_PATH' ) ) {
	define( 'FRL_MODULES_PATH', FRL_TEST_PLUGIN_DIR . 'modules/' );
}
if ( ! defined( 'FRL_MODULES_CONFIG_FILENAME' ) ) {
	define( 'FRL_MODULES_CONFIG_FILENAME', 'config-options-' );
}
if ( ! function_exists( 'frl_log' ) ) {
	function frl_log( $message, $context = array(), $force_email = false ) {}
}
require_once FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions-modules.php';
if ( ! function_exists( 'get_admin_url' ) ) {
	function get_admin_url() {
		return 'https://example.com/wp-admin/';
	}
}
if ( ! function_exists( 'plugin_dir_url' ) ) {
	function plugin_dir_url( $file ) {
		return 'https://example.com/wp-content/plugins/fralenuvole/';
	}
}
require_once FRL_TEST_PLUGIN_DIR . 'config/config-base.php';
require_once FRL_TEST_PLUGIN_DIR . 'config/config-fields.php';
require_once FRL_TEST_PLUGIN_DIR . 'admin/helpers/functions-admin.php';

frl_test_reset();

// --- Module path safety, admin nonce access & numeric media basenames ---
// 3. Module path traversal guards reject .., /, and \.
foreach ( array( '..', '../etc', 'foo/bar', 'foo\\bar', 'foo..bar', '' ) as $bad_key ) {
	frl_test_same(
		false,
		frl_modules_module_get_file_path( $bad_key ),
		'frl_modules_module_get_file_path rejects unsafe key: ' . var_export( $bad_key, true )
	);
	frl_test_same(
		false,
		frl_modules_module_get_config_file_path( $bad_key ),
		'frl_modules_module_get_config_file_path rejects unsafe key: ' . var_export( $bad_key, true )
	);
}

// 5. Source-level contract: frl_verify_admin_action_nonce() enforces frl_has_access() + FRL_PLUGIN_ACCESS.
$ac_src = file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions-access-control.php' );
frl_test_ok( is_string( $ac_src ), 'functions-access-control.php readable' );
preg_match( '/function frl_verify_admin_action_nonce\(.*?\n\}/s', (string) $ac_src, $ac_match );
frl_test_ok( ! empty( $ac_match[0] ), 'frl_verify_admin_action_nonce() body found' );
frl_test_ok(
	str_contains( $ac_match[0], 'frl_has_access()' ),
	'frl_verify_admin_action_nonce() checks frl_has_access()'
);
frl_test_ok(
	str_contains( $ac_match[0], 'FRL_PLUGIN_ACCESS' ),
	'frl_verify_admin_action_nonce() passes FRL_PLUGIN_ACCESS to frl_verify_simple_nonce()'
);

// 6. Source-level contract: frl_get_file_nicename() preserves purely numeric basenames.
$media_src = file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/main/media.php' );
frl_test_ok( is_string( $media_src ), 'includes/main/media.php readable' );
preg_match( '/function frl_get_file_nicename\(.*?\n\}/s', (string) $media_src, $nicename_match );
frl_test_ok( ! empty( $nicename_match[0] ), 'frl_get_file_nicename() body found' );
frl_test_ok(
	str_contains( $nicename_match[0], "\$stripped !== ''" ),
	'frl_get_file_nicename() keeps purely numeric basenames non-empty'
);

// --- Core options, environment defaults, MU bootstrap, RUM sync & admin export ---
// 5. ADMIN-2: frl_normalize_html_content() does not double-strip intentional backslashes.
$raw_js = '<script>const re = /\d+\n/;</script>';
frl_test_same( $raw_js, frl_normalize_html_content( $raw_js, false ), 'ADMIN-2: intentional backslashes preserved on save' );

// 6. ROOT-1: FRL_PLUGIN_ADMIN_URL points to options-general.php.
frl_test_ok(
	str_contains( FRL_PLUGIN_ADMIN_URL, 'options-general.php?page=' . FRL_NAME ),
	'ROOT-1: FRL_PLUGIN_ADMIN_URL targets options-general.php'
);

// 7. ROOT-7: FRL_FIELD_ATTRIBUTES includes sanitize_callback.
frl_test_ok(
	array_key_exists( 'sanitize_callback', FRL_FIELD_ATTRIBUTES ),
	'ROOT-7: FRL_FIELD_ATTRIBUTES retains sanitize_callback'
);

// 8. ROOT-4 & S1-4: Production default config enables custom_robots_txt, while baseline and RU subdomain disable it.
require_once FRL_TEST_PLUGIN_DIR . 'config/environment/config-defaults.php';
require_once FRL_TEST_PLUGIN_DIR . 'config/environment/config-environment.php';
frl_test_same(
	false,
	FRL_ENV_DEFAULT['plugin_options']['enable_custom_robots'] ?? null,
	'S1-4: FRL_ENV_DEFAULT baseline sets enable_custom_robots to false'
);
frl_test_same(
	false,
	FRL_ENV_PBS_RU_SUBDOMAIN['plugin_options']['enable_custom_robots'] ?? null,
	'S1-4: FRL_ENV_PBS_RU_SUBDOMAIN disables enable_custom_robots'
);
frl_test_same(
	true,
	FRL_ENV_DEFAULT_PRODUCTION['plugin_options']['enable_custom_robots'] ?? null,
	'ROOT-4: FRL_ENV_DEFAULT_PRODUCTION enables enable_custom_robots'
);
frl_test_ok(
	! str_contains( FRL_ENV_DEFAULT_PRODUCTION['plugin_options']['custom_robots_txt'] ?? '', "\t" ),
	'ROOT-4: custom_robots_txt has no leading tab indentation'
);

// 9. ROOT-5 & ROOT-6: frl-mu-plugin.php guards with is_file() and zz-cache-flush-logger.php is removed.
$mu_src = file_get_contents( FRL_TEST_PLUGIN_DIR . 'assets/mu/frl-mu-plugin.php' );
frl_test_ok( is_string( $mu_src ) && str_contains( $mu_src, 'is_file(' ), 'ROOT-5: frl-mu-plugin.php guards bootstrap with is_file()' );
frl_test_ok( ! file_exists( FRL_TEST_PLUGIN_DIR . 'assets/mu/zz-cache-flush-logger.php' ), 'ROOT-6: zz-cache-flush-logger.php deleted' );

// 10. CORE__DEBUGGER-2 & CORE__DEBUGGER-3: RUM sync never calls frl_get_option('debugger_rum', true) and hooks add_option_.
$rum_src = file_get_contents( FRL_TEST_PLUGIN_DIR . 'core/debugger/rum/rum.php' );
frl_test_ok( is_string( $rum_src ) && ! str_contains( $rum_src, "frl_get_option( 'debugger_rum', true )" ), 'CORE__DEBUGGER-3: rum.php never bypasses option cache on frontend' );
frl_test_ok( is_string( $rum_src ) && str_contains( $rum_src, "add_action( 'add_option_'" ), 'CORE__DEBUGGER-2: rum.php hooks add_option_ for first-time option creation' );

// 14. ADMIN__HELPERS-2: frl_prepare_settings_for_export() preserves '0' and HTML indentation.
require_once FRL_TEST_PLUGIN_DIR . 'admin/helpers/functions-admin-import-export.php';
$exported = frl_prepare_settings_for_export(
	array(
		'zero_val' => '0',
		'html_val' => "  <div>\r\n    <span>ok</span>\r\n  </div>",
	)
);
frl_test_same( '0', $exported[ frl_prefix( 'zero_val' ) ], 'ADMIN__HELPERS-2: string "0" is preserved on export' );
frl_test_same( "  <div>\n    <span>ok</span>\n  </div>", $exported[ frl_prefix( 'html_val' ) ], 'ADMIN__HELPERS-2: indentation preserved and CRLF normalized' );

// 18. S1-1: frl_is_html_document_request() checks non-HTML query types, while visits and RUM exclude 404/attachment.
$ac_full_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions-access-control.php' );
preg_match( '/function frl_is_html_document_request\(\): bool \{.*?\n\}/s', $ac_full_src, $html_doc_match );
frl_test_ok(
	! empty( $html_doc_match[0] ) && str_contains( $html_doc_match[0], 'is_feed' ) && ! str_contains( $html_doc_match[0], 'is_404' ),
	'S1-1: frl_is_html_document_request() checks non-HTML feeds/robots/favicons/trackbacks instead of is_404()'
);
$logged_user_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/main/logged-user.php' );
frl_test_ok(
	str_contains( $logged_user_src, "is_404() ) ||\n\t\t( function_exists( 'is_attachment' ) && is_attachment() )" ),
	'S1-1: frl_trace_logged_user_visits() excludes 404 and attachment requests'
);
frl_test_ok(
	is_string( $rum_src ) && str_contains( $rum_src, 'is_404()' ) && str_contains( $rum_src, 'is_attachment()' ),
	'S1-1: frl_debug_rum_is_active() excludes 404 and attachment requests'
);

// 19. S1-2: frl_log() mutates $safe_payload variable in place instead of passing an array literal by reference.
$err_log_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions-error-log.php' );
frl_test_ok(
	str_contains( $err_log_src, '$safe_payload = array( $message, $context );' ) &&
	str_contains( $err_log_src, 'frl_sanitize_for_serialization( $safe_payload );' ) &&
	! str_contains( $err_log_src, '? frl_sanitize_for_serialization(' ),
	'S1-2: frl_log() passes variable $safe_payload by reference and preserves mutated array'
);

// 20. S1-3: frl_errors_handle_doing_it_wrong() skips do_action inside wp-includes/functions.php and scans for FRL_DIR_PATH.
$err_handler_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'core/debugger/error-handler.php' );
preg_match( '/function frl_errors_handle_doing_it_wrong\(.*?\n\}/s', $err_handler_src, $diw_match );
frl_test_ok(
	! empty( $diw_match[0] ) &&
	str_contains( $diw_match[0], "array( 'do_action', '_doing_it_wrong' )" ) &&
	1 === substr_count( $diw_match[0], 'break;' ),
	'S1-3: frl_errors_handle_doing_it_wrong() skips wp-includes/functions.php do_action frame and only breaks on FRL_DIR_PATH'
);

// 21. S1-4: frl_append_custom_robots() and frl_append_custom_robots_tsf() skip custom Allow rules when blog_public = 0.
$GLOBALS['frl_test']['valid_page_request'] = false;
require_once FRL_TEST_PLUGIN_DIR . 'public/public.php';
$GLOBALS['frl_test']['valid_page_request'] = true;
frl_test_set_option( 'frl_enable_custom_robots', '1' );
frl_test_set_option( 'frl_custom_robots_txt', "User-agent: ClaudeBot\nAllow: /" );
frl_test_set_option( 'blog_public', 0 );
frl_test_same(
	"User-agent: *\nDisallow: /\n",
	frl_append_custom_robots( "User-agent: *\nDisallow: /\n", false ),
	'S1-4: frl_append_custom_robots() does not append custom rules when $is_public is false'
);
frl_test_same(
	array(),
	frl_append_custom_robots_tsf( array(), '/' ),
	'S1-4: frl_append_custom_robots_tsf() does not append custom rules when blog_public is 0'
);
frl_test_set_option( 'blog_public', 1 );
frl_test_ok(
	str_contains( frl_append_custom_robots( "User-agent: *\nDisallow:\n", true ), 'Allow: /' ),
	'S1-4: frl_append_custom_robots() appends custom rules when $is_public is true'
);

// 24. SLICE4-1: frl_admin_bar_menu_render() scopes non-admin cache key with _removal_only and gates filter.
frl_test_ok(
	str_contains( $logged_user_src, '( $show_custom_menu ? \'\' : \'_removal_only\' )' ) &&
	str_contains( $logged_user_src, "if ( \$show_custom_menu ) {\n\t\t\t\t/**" ),
	'SLICE4-1: adminbar cache key separates removal-only entries while preserving admin key for clear_debug_log()'
);

// 27. H1 + M6: upgrade runner runs migrations on version bump; missing option read does not write DB.
$lifecycle_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/plugin-lifecycle.php' );
frl_test_ok(
	str_contains( $lifecycle_src, "add_action( 'admin_init', 'frl_run_upgrades', 5, 0 );" ) &&
	str_contains( $lifecycle_src, 'frl_migrate_rewriter_option_names();' ) &&
	str_contains( $lifecycle_src, '_frl_upgrade_lock' ),
	'H1: frl_run_upgrades() is hooked on admin_init with atomic lock and runs migrations'
);
$options_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions-options.php' );
frl_test_ok(
	str_contains( $options_src, 'function frl_resolve_missing_option_default(' ) &&
	! str_contains( $options_src, 'frl_set_missing_option_default(' ),
	'M6: missing option read returns in-memory default without DB write'
);

// 28. H5: PHP-enabled HTML options bypass the 1-week html cache and execute per request.
$public_src  = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'public/public.php' );
$html_fn_pos = strpos( $public_src, 'function frl_get_html_option(' );
$html_fn_src = false !== $html_fn_pos ? substr( $public_src, $html_fn_pos, 700 ) : '';
$php_pos     = strpos( $html_fn_src, 'frl_process_php_string(' );
$cache_pos   = strpos( $html_fn_src, 'frl_cache_remember(' );
frl_test_ok(
	false !== $php_pos && false !== $cache_pos && $php_pos < $cache_pos,
	'H5: frl_get_html_option() evaluates PHP-enabled HTML before frl_cache_remember(html)'
);

// 29. M1, M2, M3: anonymous EM skip, normalized host matching, SCRIPT_NAME login fallback.
$em_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'core/environment/class-environment-manager.php' );
frl_test_ok(
	str_contains( $em_src, '! is_user_logged_in()' ) &&
	! str_contains( $em_src, '? 60 : 300' ),
	'M1: enforce_environment_settings() skips anonymous requests before frl_has_access() and drops dead 300s branch'
);
$ac_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions-access-control.php' );
frl_test_ok(
	str_contains( $ac_src, 'function frl_normalize_host(' ) &&
	str_contains( $ac_src, "basename( \$_SERVER['SCRIPT_NAME'] ?? '' )" ),
	'M2 & M3: host check normalizes HTTP_HOST and frl_is_admin() falls back to SCRIPT_NAME before $pagenow'
);

// 30. H2, H4/M11, M4, M10: no persistent user/cap/link/version caches; identity block marker cached.
$fn_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions.php' );
$cm_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'core/cache/class-cache-manager.php' );
frl_test_ok(
	! str_contains( $fn_src, "frl_cache_remember(\n\t\t'admin'," ) &&
	! str_contains( $ac_src, "frl_cache_remember(\n\t\t'admin'," ) &&
	! str_contains( $cm_src, 'with_auth_preservation' ),
	'H2: user/caps use per-request static only and with_auth_preservation() is removed'
);
$util_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/helpers/utilities.php' );
frl_test_ok(
	! str_contains( $util_src, "frl_cache_remember(\n\t\t\$group,\n\t\t\$key," ),
	'M4: frl_get_assets_versions() uses direct per-request stat() instead of persistent cache'
);

$opt_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions-options.php' );
$mod_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions-modules.php' );
frl_test_ok(
	! str_contains( $opt_src, "remove_all_filters( 'pre_option_'" ) &&
	str_contains( $mod_src, "frl_normalize_autoload( 'no' )" ) &&
	str_contains( $mod_src, "\$option_config['autoload'] ?? 'no'" ),
	'M7: duplicate pre_option closure write-through removed and module options default autoload to no'
);
$wh_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'includes/helpers/functions-webhook.php' );
frl_test_ok(
	str_contains( $wh_src, "wp_cache_add( 'dedup_'" ) &&
	str_contains( $wh_src, "add_option( \$option_name, \$expires_at, '', false )" ) &&
	str_contains( $wh_src, '_frl_webhook_failed' ),
	'M9: webhook dedup uses atomic wp_cache_add/add_option lock and persists failed payloads to _frl_webhook_failed'
);

$cc_src  = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'core/cache/cache-cleanup.php' );
$err_src = (string) file_get_contents( FRL_TEST_PLUGIN_DIR . 'core/debugger/error-handler.php' );
frl_test_ok(
	str_contains( $lifecycle_src, "frl_get_uploads_location( 'backups' )" ) &&
	str_contains( $cc_src, "add_filter( 'wp_update_attachment_metadata'" ) &&
	str_contains( $err_src, 'E_USER_ERROR | E_RECOVERABLE_ERROR' ) &&
	str_contains( $wh_src, 'wp_remote_post(' ) &&
	! str_contains( $wh_src, 'curl_init(' ),
	'L4/L6/L7/L10: uploads backups dir, add_filter on attachment metadata, fatal E_USER_ERROR pass-through, wp_remote_post webhook'
);

frl_test_ok(
	! str_contains( $opt_src, "'config_options_defaults'" ) &&
	! str_contains( $opt_src, "'runtime_options_defaults'" ) &&
	! str_contains( $opt_src, "'config_options_fields_flat'" ),
	'L9: constant-derived option loaders use per-request static only (no Redis/transient trips)'
);

frl_test_ok(
	! str_contains( $fn_src, 'static $current_user = null;' ),
	'Regression #2: frl_get_current_user() delegates to wp_get_current_user() without latching early WP_User(0)'
);

frl_test_done();
