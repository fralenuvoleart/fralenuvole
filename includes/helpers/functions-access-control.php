<?php

/**
 * Fralenuvole User Authentication & Access Control
 *
 * This file contains the core helper functions for user access controls.
 *
 * @package Fralenuvole
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks if the current user has the required access capability.
 *
 * Uses standard WordPress capability checks via current_user_can().
 *
 * @param string $capability The capability to check for. Defaults to FRL_PLUGIN_ACCESS.
 * @return bool True if the user has access, false otherwise.
 */
function frl_has_access( $capability = FRL_PLUGIN_ACCESS ) {
	// INTENTIONAL BY DESIGN: ?frlmode=migrate is an unauthenticated anonymous recovery switch.
	// Do NOT gate behind auth/capabilities or flag as a bug — anonymous access is required when login/host state is broken.
	if ( defined( 'FRL_MODE' ) && FRL_MODE === 'migrate' ) {
		return true;
	}

	// Standard loading: current_user_can is available
	if ( ! function_exists( 'current_user_can' ) ) {
		return false;
	}

	$capability = $capability ?: FRL_PLUGIN_ACCESS;
	$user       = frl_get_current_user();

	if ( $user->ID === 0 ) {
		return false;
	}

	if ( $user->ID === FRL_PLUGIN_SUPERADMIN_ID ) {
		return true;
	}

	// Only user ID 1 can pass; 'superadmin' is never given to anyone else.
	if ( $capability === 'superadmin' ) {
		return false;
	}

	// Per-request static only: never persist capabilities across requests so demotions take effect immediately.
	static $cap_cache = array();
	$cache_key        = $user->ID . '|' . $capability;
	if ( ! array_key_exists( $cache_key, $cap_cache ) ) {
		$cap_cache[ $cache_key ] = $user->has_cap( $capability );
	}

	return $cap_cache[ $cache_key ];
}

/**
 * ===================================================================
 * CORE FUNCTIONS: Context Detection (frl_is_* functions
 * ===================================================================
*/

/**
 * Enhanced version of is_admin() that handles common edge cases.
 *
 * Detects admin contexts including admin-post.php, admin-originated AJAX,
 * and login/registration pages.
 *
 * @return bool True if the current request is considered an admin request.
 */
function frl_is_admin() {
	static $is_admin = null;
	if ( $is_admin !== null ) {
		return $is_admin;
	}

	$include_login = true;
	$include_post  = true;

	$is_standard_admin_constant = defined( 'WP_ADMIN' ) && WP_ADMIN;

	$current_url = $_SERVER['REQUEST_URI'] ?? '';
	// Support subdirectory installations
	$is_request_targeting_admin_area = str_contains( $current_url, '/wp-admin/' );

	$is_true_admin_page_load = $is_standard_admin_constant && $is_request_targeting_admin_area;

	if ( $is_true_admin_page_load ) {
		$is_admin = true;
		return $is_admin;
	}

	$is_admin_post = $include_post && str_contains( $current_url, 'admin-post.php' );
	if ( $is_admin_post ) {
		$is_admin = true;
		return $is_admin;
	}

	$is_ajax = frl_is_doing_ajax();
	if ( $is_ajax ) {
		$referer = frl_wp_get_referer();
		// Avoid admin_url() filters for performance
		if ( ! empty( $referer ) && str_contains( $referer, '/wp-admin/' ) ) {
			$is_admin = true;
			return $is_admin;
		}
		// is_string(): ?action[]=x would otherwise reach str_starts_with() as an array.
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : '';
		if ( str_starts_with( $action, 'admin_' ) || str_starts_with( $action, 'settings_' ) ) {
			$is_admin = true;
			return $is_admin;
		}
		$is_admin = false;
		return $is_admin;
	}

	if ( $include_login ) {
		global $pagenow;
		// Fall back to SCRIPT_NAME when $pagenow is not set yet (e.g. MU-plugin load before vars.php).
		$current_page  = ! empty( $pagenow ) ? $pagenow : basename( $_SERVER['SCRIPT_NAME'] ?? '' );
		$login_pages   = array( 'wp-login.php', 'wp-register.php' );
		$is_login_page = in_array( $current_page, $login_pages, true );
		if ( $is_login_page ) {
			$is_admin = true;
			return $is_admin;
		}
	}

	$is_admin = false;
	return $is_admin;
}

/**
 * Checks if the current request is for a specific admin page.
 *
 * @param string $page The page slug or filename to check for.
 * @param string $param The URL parameter to check against. Defaults to 'page'.
 * @return bool True if the current page matches the specified page.
 */
function frl_is_admin_page( $page, $param = 'page' ) {
	// Ensure we are in admin area
	if ( ! frl_is_admin() ) {
		return false;
	}

	global $pagenow;

	// Handle filename-based pages (e.g. post.php, edit.php, index.php, etc.)
	if ( is_string( $page ) && str_contains( $page, '.php' ) ) {
		// $pagenow may not be set yet during early hooks (muplugins_loaded),
		// because wp-includes/vars.php loads after muplugins_loaded fires.
		// Fall back to the script filename from the request.
		$current_page = $pagenow;
		if ( empty( $current_page ) ) {
			$current_page = basename( $_SERVER['SCRIPT_NAME'] ?? '' );
		}
		return $current_page === $page;
	}

	// Handle page slug-based screens (e.g. admin.php?page=my-plugin-slug)
	return isset( $_GET[ $param ] ) && $_GET[ $param ] === $page;
}

/**
 * Checks if the current screen is a post edit or post creation screen.
 *
 * Detects post.php (edit) and post-new.php (add new) screens.
 * Useful for gating logic that only needs to run on post editing interfaces.
 *
 * @return bool True if on a post edit or post creation screen, false otherwise.
 */
function frl_is_post_edit_screen(): bool {
	global $pagenow;
	// $pagenow is set early (unlike the current screen, which admin_menu and heartbeat_settings can precede).
	return is_admin() && in_array( $pagenow, array( 'post.php', 'post-new.php' ), true );
}

/**
 * Checks if the current request is a media library / gallery upload.
 *
 * Covers the three standard WordPress media-upload entry points: the media
 * modal (async-upload.php?action=upload-attachment), the media-new.php form,
 * and the REST /wp/v2/media endpoint used by the block editor and
 * programmatic uploads. Used to gate filename sanitization to media uploads
 * only, excluding plugin/theme installs.
 *
 * @return bool True if the current request is a media upload, false otherwise.
 */
function frl_is_media_upload_request(): bool {
	static $is_media_upload = null;
	if ( $is_media_upload !== null ) {
		return $is_media_upload;
	}

	// Media modal / featured image / classic editor uploader.
	if ( isset( $_REQUEST['action'] ) && 'upload-attachment' === $_REQUEST['action'] ) {
		$is_media_upload = true;
		return $is_media_upload;
	}

	// media-new.php form upload.
	global $pagenow;
	if ( 'media-new.php' === $pagenow ) {
		$is_media_upload = true;
		return $is_media_upload;
	}

	// REST media endpoint (block editor, media library, programmatic uploads).
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST && isset( $GLOBALS['wp'] ) ) {
		$route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
		if ( is_string( $route ) && str_starts_with( $route, '/wp/v2/media' ) ) {
			$is_media_upload = true;
			return $is_media_upload;
		}
	}

	$is_media_upload = false;
	return $is_media_upload;
}

/**
 * Checks if the current user is logged in.
 *
 * @return bool True if the user is logged in.
 */
function frl_is_logged_in() {
	// Use cached current user
	return frl_get_current_user()->ID > 0;
}

/**
 * Checks if a specific function or process has already run during the current request.
 *
 * Useful for preventing duplicate execution of initialization logic.
 *
 * @param string $function_key Unique identifier for the function (e.g., __FUNCTION__).
 * @param bool $reset Whether to reset the initialization state. Defaults to false.
 * @return bool True if already initialized, false otherwise.
 */
function frl_is_already_running( $function_key, $reset = false ) {
	static $initialized = array();

	if ( $reset ) {
		$initialized[ $function_key ] = false;
		return $initialized[ $function_key ];
	}

	if ( isset( $initialized[ $function_key ] ) && $initialized[ $function_key ] ) {
		return true; // Already initialized
	}

	$initialized[ $function_key ] = true;
	return false; // First initialization
}

/**
 * Checks if the current request is within the plugin's context.
 *
 * Detects if the user is on the plugin settings page or if the request is
 * an admin action prefixed with the plugin's prefix.
 *
 * @return bool True if in plugin context, false otherwise.
 */
function frl_is_plugin_context() {
	static $is_plugin_context = null;
	if ( $is_plugin_context !== null ) {
		return $is_plugin_context;
	}

	if ( isset( $_GET['page'] ) && $_GET['page'] === FRL_NAME ) {
		$is_plugin_context = true;
		return $is_plugin_context;
	}

	if ( ! frl_is_admin() ) {
		$is_plugin_context = false;
		return $is_plugin_context;
	}

	$action            = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : '';
	$is_plugin_context = str_starts_with( $action, frl_prefix() );
	return $is_plugin_context;
}

/**
 * Checks if a given URL corresponds to a homepage.
 *
 * A URL is considered a homepage if its path is the root ('/') or a two-letter
 * language code (e.g., '/en/').
 *
 * @param string $url The URL to check.
 * @return bool True if the URL is a homepage, false otherwise.
 */
function frl_is_homepage_url( $url ) {
	if ( empty( $url ) || ! is_string( $url ) ) {
		return false;
	}

	$path = wp_parse_url( $url, PHP_URL_PATH );

	// Root URL
	if ( empty( $path ) || $path === '/' ) {
		return true;
	}

	// Handle both '/en' and '/en/'
	$trimmed_path = trim( $path, '/' );

	// Language-specific homepage (e.g., /en)
	if ( strlen( $trimmed_path ) === 2 && strpos( $trimmed_path, '/' ) === false ) {
		return true;
	}

	return false;
}

/**
 * Checks if the current request is valid for standard page processing and tracking.
 *
 * Returns false for CLI, REST API, CRON, invalid environment hosts, heartbeat AJAX,
 * log manager requests, or non-HTML document requests.
 *
 * @return bool True if the request is valid for processing, false otherwise.
 */
function frl_is_valid_page_request(): bool {
	static $is_valid = null;
	if ( $is_valid !== null ) {
		return $is_valid;
	}

	if ( frl_is_cli_request() ) {
		$is_valid = false;
		return false;
	}
	if ( frl_is_rest_api_request() ) {
		$is_valid = false;
		return false;
	}
	if ( frl_is_cron_job_request() ) {
		$is_valid = false;
		return false;
	}
	if ( ! frl_is_valid_environment_host() ) {
		$is_valid = false;
		return false;
	}
	if ( frl_is_heartbeat_ajax_request() ) {
		$is_valid = false;
		return false;
	}
	if ( frl_is_log_manager_request() ) {
		$is_valid = false;
		return false;
	}

	// Only memoize query-dependent HTML/404/attachment/REST_REQUEST checks after 'wp' has run.
	$wp_ready = function_exists( 'did_action' ) && did_action( 'wp' ) > 0;

	if ( ! frl_is_html_document_request() ) {
		if ( $wp_ready ) {
			$is_valid = false;
		}
		return false;
	}

	if ( frl_is_administrator_action() ) {
		if ( $wp_ready ) {
			$is_valid = true;
		}
		return true;
	}
	if ( frl_is_doing_ajax() ) {
		$is_valid = false;
		return false;
	}

	if ( $wp_ready ) {
		$is_valid = true;
	}
	return true;
}

/**
 * Checks if the current request is a valid frontend page request.
 *
 * Ensures frontend-specific logic only runs during standard page views,
 * skipping admin, REST, CLI, AJAX, or cron requests.
 *
 * @return bool True if it's a valid frontend page request, false otherwise.
 */
function frl_is_valid_frontend_page_request(): bool {
	// A request is a valid frontend request if it is not in the admin backend
	// AND it passes all the general validation checks.
	return ! frl_is_admin() && frl_is_valid_page_request();
}

/**
 * Checks if the current request is an administrator action.
 *
 * Covers admin-post.php requests and AJAX requests with an 'action'
 * parameter, provided the user has FRL_PLUGIN_ACCESS.
 *
 * Note: regular admin page loads with ?action=edit (e.g. post.php) are
 * NOT administrator actions — only admin-post.php and AJAX qualify.
 *
 * @return bool True if the request is an administrator action, false otherwise.
 */
function frl_is_administrator_action() {
	static $is_action = null;
	if ( $is_action !== null ) {
		return $is_action;
	}

	// Check admin-post.php
	$current_url = $_SERVER['REQUEST_URI'] ?? '';
	if ( str_contains( $current_url, 'admin-post.php' ) ) {
		$is_action = true;
		return $is_action;
	}

	// Plugin's own prefixed actions (?frl_action=...) are administrator
	// actions even on normal page loads (adminbar cache/rewrite links).
	$action_param = frl_prefix( 'action' );
	if ( isset( $_REQUEST[ $action_param ] ) && frl_has_access() ) {
		$is_action = true;
		return $is_action;
	}

	// Check for core's generic 'action' parameter in AJAX requests only.
	// Regular page loads with ?action= (e.g. post.php?action=edit) are
	// normal page views, not administrator actions.
	if ( frl_is_doing_ajax() ) {
		if ( isset( $_REQUEST['action'] ) && frl_has_access() ) {
			$is_action = true;
			return $is_action;
		}
	}

	$is_action = false;
	return $is_action;
}

/**
 * Checks if the current request is an AJAX request.
 *
 * @return bool True if the current request is an AJAX request.
 */
function frl_is_doing_ajax() {
	// Cache result
	static $is_ajax = null;
	if ( $is_ajax !== null ) {
		return $is_ajax;
	}

	// Use wp_doing_ajax() or fallback to constant
	if ( function_exists( 'wp_doing_ajax' ) ) {
		$is_ajax = wp_doing_ajax();
	} else {
		$is_ajax = defined( 'DOING_AJAX' ) && DOING_AJAX;
	}

	return $is_ajax;
}

/**
 * Checks if the current request is a CLI request.
 *
 * @internal
 * @return bool True if CLI, false otherwise.
 */
function frl_is_cli_request(): bool {
	return PHP_SAPI === 'cli';
}

/**
 * Checks if the current request is a REST API request.
 *
 * @internal
 * @return bool True if REST API, false otherwise.
 */
function frl_is_rest_api_request(): bool {
	$current_url_for_rest_check = $_SERVER['REQUEST_URI'] ?? '';
	if ( str_starts_with( $current_url_for_rest_check, '/wp-json/' ) ) {
		return true; // Detected by URI
	}
	return defined( 'REST_REQUEST' ) && REST_REQUEST;
}

/**
 * Checks if the current request is a CRON job.
 *
 * @internal
 * @return bool True if CRON job, false otherwise.
 */
function frl_is_cron_job_request(): bool {
	if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
		return true; // Cron request
	}
	return function_exists( 'wp_doing_cron' ) && wp_doing_cron();
}

/**
 * Checks if the current request is a WordPress Heartbeat AJAX request.
 *
 * @internal
 * @return bool True if Heartbeat AJAX, false otherwise.
 */
function frl_is_heartbeat_ajax_request(): bool {
	$is_wp_doing_ajax = function_exists( 'wp_doing_ajax' ) && wp_doing_ajax();
	$request_action   = $_REQUEST['action'] ?? 'NOT_SET';

	if ( $is_wp_doing_ajax && $request_action === 'heartbeat' ) {
		return true;
	}
	return false;
}

/**
 * Normalize a host string for environment-map comparison (lowercase, no port, no leading www.).
 *
 * @param string $host Raw host string (e.g. HTTP_HOST or map key).
 * @return string Normalized host.
 */
function frl_normalize_host( string $host ): string {
	$host = strtolower( trim( $host ) );
	$host = (string) preg_replace( '/:\d+$/', '', $host );
	return (string) preg_replace( '/^www\./', '', $host );
}

/**
 * Checks if the current request's hostname is valid and mapped in the environment configuration.
 *
 * Normalizes HTTP_HOST (case, port, leading www.) to match Frl_Environment_Config::build_domain_config().
 *
 * @internal
 * @return bool True if the host is valid and mapped, false otherwise.
 */
function frl_is_valid_environment_host(): bool {
	$current_host = $_SERVER['HTTP_HOST'] ?? '';
	if ( '' === $current_host || ! defined( 'FRL_ENV_MAP' ) || ! is_array( FRL_ENV_MAP ) ) {
		return false;
	}

	static $normalized_map = null;
	if ( null === $normalized_map ) {
		$normalized_map = array();
		foreach ( array_keys( FRL_ENV_MAP ) as $map_host ) {
			$normalized_map[ frl_normalize_host( (string) $map_host ) ] = true;
		}
	}

	return isset( $normalized_map[ frl_normalize_host( (string) $current_host ) ] );
}

/**
 * Checks if the current request is an HTML document request.
 *
 * @internal
 * @return bool True if document, false otherwise.
 */
function frl_is_html_document_request(): bool {
	global $wp_query;
	if ( isset( $wp_query ) ) {
		if (
			( function_exists( 'is_feed' ) && is_feed() ) ||
			( function_exists( 'is_robots' ) && is_robots() ) ||
			( function_exists( 'is_favicon' ) && is_favicon() ) ||
			( function_exists( 'is_trackback' ) && is_trackback() )
		) {
			return false;
		}
	}
	return true;
}

/**
 * Checks if the current request is a log manager AJAX request.
 *
 * @internal
 * @return bool True if log manager AJAX, false otherwise.
 */
function frl_is_log_manager_request(): bool {
	if ( isset( $_REQUEST['action'] ) ) {
		$action = $_REQUEST['action'];
		if (
			$action === 'frl_post_ajax_debug_log_refresh' ||
			$action === 'frl_post_ajax_debug_log_clear' ||
			$action === 'frl_post_ajax_debug_log_download'
		) {
			return true;
		}
	}
	return false;
}

/**
 * Checks if the current save_post action is a real post save that should trigger
 * cache clearing and other post-save side effects.
 *
 * Returns false for autosaves, revisions, auto-drafts, and trash operations.
 *
 * @param int $post_id Post ID.
 * @return bool True if this is a real post save (not autosave/revision/auto-draft/trash).
 */
function frl_is_post_save_action( $post_id ): bool {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return false;
	}
	if ( wp_is_post_revision( $post_id ) ) {
		return false;
	}
	if ( wp_is_post_autosave( $post_id ) ) {
		return false;
	}
	$status = get_post_status( $post_id );
	if ( in_array( $status, array( 'auto-draft', 'trash', 'inherit' ), true ) ) {
		return false;
	}
	return true;
}

/**
 * Checks if a third-party plugin is active (site-wide or network-wide).
 *
 * Cached via frl_cache_remember in the 'options' group with WEEK_IN_SECONDS TTL;
 * invalidated via frl_purge_active_plugins_cache() on activated_plugin/deactivated_plugin.
 *
 * @param string $plugin_path Plugin path relative to plugins directory, e.g. 'mwai/mwai.php'.
 * @return bool True if the plugin is active (site-wide or network-wide).
 */
function frl_is_thirdparty_plugin_active( string $plugin_path ): bool {
	$active_plugins = frl_cache_remember(
		'options',
		'thirdparty_active_plugins',
		function () {
			return array(
				'site'    => (array) get_option( 'active_plugins', array() ),
				'network' => is_multisite()
					? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) )
					: array(),
			);
		},
		WEEK_IN_SECONDS
	);

	if ( in_array( $plugin_path, $active_plugins['site'], true ) ) {
		return true;
	}
	if ( in_array( $plugin_path, $active_plugins['network'], true ) ) {
		return true;
	}
	return false;
}

/*
 * Nonce verification helpers.
 *
 * Live here (not in admin/) because frl_process_plugin_actions() runs on the
 * frontend too: the ?frl_action= dispatcher validates nonces there.
 */
/**
 * Verify the nonce for a specific plugin action.
 *
 * @param string $action_name The action name to verify the nonce for.
 * @return bool True if the nonce is valid, false otherwise.
 */
function frl_verify_plugin_action_nonce( $action_name ) {
	return frl_verify_simple_nonce(
		$action_name,                               // Will be converted to (frl_prefix($action_name) = frl_action_name)
		frl_prefix( $action_name ) . '_nonce',       // Field name matches frl_render_action_button format
		'GET',                                      // Data source
		FRL_PLUGIN_ACCESS,                          // Capability check
		false                                       // Return bool, don't die
	);
}

/**
 * Verify admin action nonce
 *
 * @param string $nonce_field Nonce field name
 * @param string $nonce_action Nonce action name
 * @param string $redirect_url_base Base URL for redirect
 * @param array $redirect_args Additional redirect arguments
 * @return bool True if nonce is valid
 */
function frl_verify_admin_action_nonce( $nonce_field = '_wpnonce', $nonce_action = FRL_PREFIX . '_save_options', $redirect_url_base = '', $redirect_args = array() ) {
	// Check capability before saving plugin options.
	if ( ! frl_has_access() ) {
		wp_die( __( 'You do not have sufficient permissions to access this page.', 'fralenuvole' ) );
	}

	// Verify nonce + capability.
	$verified = frl_verify_simple_nonce(
		$nonce_action,    // Use the full action as-is
		$nonce_field,
		'POST',
		FRL_PLUGIN_ACCESS,
		false,            // Don't die, let us handle errors
		true              // raw_action = true (don't prefix)
	);

	if ( ! $verified ) {
		// Custom error handling with admin notices and redirects
		frl_add_admin_notice(
			__( 'Security check failed. The form may have expired. Please try again.', 'fralenuvole' ),
			'error',
			30
		);

		// Redirect if URL provided
		if ( ! empty( $redirect_url_base ) ) {
			$redirect_url = add_query_arg(
				array_merge( array( 'error' => 'nonce' ), $redirect_args ),
				$redirect_url_base
			);

			frl_safe_redirect( $redirect_url );
			exit;
		}

		// Otherwise, just die
		wp_die( __( 'Security check failed. Please go back and try again.', 'fralenuvole' ) );
	}

	return true;
}

/**
 * Shared core nonce-verification logic.
 *
 * Extracted from frl_verify_simple_nonce() and frl_verify_dynamic_nonce() — both
 * functions previously duplicated this exact sequence (pick superglobal by
 * source, check the nonce field exists, verify it, then check capability).
 * Centralizing it here means a future fix/hardening change only needs to be
 * made in one place.
 *
 * @param string $nonce_action Fully-built nonce action string to verify against.
 * @param string $nonce_field Field name containing the nonce.
 * @param string $source Data source: 'GET', 'POST', or 'REQUEST'.
 * @param string|null $cap Required capability for access, or null to skip the check.
 * @param bool $should_die Whether to call wp_die() on failure.
 * @param string $missing_message Message used when the nonce field itself is missing.
 * @param string $invalid_message Message used when the nonce fails verification.
 * @param string $cap_message Message used when the capability check fails.
 * @return bool True if verified, false if $should_die is false and verification failed.
 */
function _frl_verify_nonce_core( $nonce_action, $nonce_field, $source, $cap, $should_die, $missing_message, $invalid_message, $cap_message ) {
	// Get the appropriate superglobal
	switch ( strtoupper( $source ) ) {
		case 'GET':
			$data = $_GET;
			break;
		case 'POST':
			$data = $_POST;
			break;
		case 'REQUEST':
		default:
			$data = $_REQUEST;
			break;
	}

	// Check if nonce field exists
	if ( ! isset( $data[ $nonce_field ] ) ) {
		if ( $should_die ) {
			wp_die( $missing_message );
		}
		return false;
	}

	// Verify the nonce
	$nonce_verified = wp_verify_nonce( sanitize_text_field( $data[ $nonce_field ] ), $nonce_action );

	if ( ! $nonce_verified ) {
		if ( $should_die ) {
			wp_die( $invalid_message );
		}
		return false;
	}

	// Check capability if required
	if ( $cap !== null && ! frl_has_access( $cap ) ) {
		if ( $should_die ) {
			wp_die( $cap_message );
		}
		return false;
	}

	return true;
}

/**
 * Verify a simple static nonce with an optional capability check.
 *
 * Helper for standard nonce verification patterns with static action names and managing error handling (either returning false or calling wp_die()).
 *
 * @param string $action Action name (will be prefixed with the plugin prefix unless $raw_action is true).
 * @param string $nonce_field Field name containing the nonce (default: 'nonce').
 * @param string $source Data source: 'GET', 'POST', or 'REQUEST' (default: 'GET').
 * @param string|null $cap Required capability for access (default: FRL_PLUGIN_ACCESS).
 * @param bool $should_die Whether to call wp_die() on failure (default: true).
 * @param bool $raw_action Whether to use $action as-is without prefixing (default: false).
 * @return bool True if verified, false if $should_die is false and verification failed.
 */
function frl_verify_simple_nonce( $action, $nonce_field = 'nonce', $source = 'GET', $cap = FRL_PLUGIN_ACCESS, $should_die = true, $raw_action = false ) {
	$nonce_action = $raw_action ? $action : frl_prefix( $action );

	return _frl_verify_nonce_core(
		$nonce_action,
		$nonce_field,
		$source,
		$cap,
		$should_die,
		__( 'Security check failed: Nonce not found.', 'fralenuvole' ),
		__( 'Security check failed.', 'fralenuvole' ),
		__( 'You do not have sufficient permissions to access this page.', 'fralenuvole' )
	);
}

/**
 * Verify dynamic nonce
 *
 * @param string $pattern Nonce pattern
 * @param array $replacements Replacements for pattern
 * @param string $nonce_field Nonce field name
 * @param string $source Source of nonce (REQUEST, GET, POST)
 * @param string|null $cap Required capability
 * @param bool $should_die Whether to die on failure
 * @return bool True if nonce is valid
 */
function frl_verify_dynamic_nonce( $pattern, $replacements = array(), $nonce_field = '_wpnonce', $source = 'REQUEST', $cap = null, $should_die = true ) {
	// Build the nonce action by replacing placeholders
	$nonce_action = $pattern;
	foreach ( $replacements as $key => $value ) {
		$nonce_action = str_replace( '{' . $key . '}', $value, $nonce_action );
	}

	return _frl_verify_nonce_core(
		$nonce_action,
		$nonce_field,
		$source,
		$cap,
		$should_die,
		__( 'Security check failed: Nonce not found.', 'fralenuvole' ),
		__( 'Security check failed.', 'fralenuvole' ),
		__( 'You do not have permission to perform this action.', 'fralenuvole' )
	);
}
