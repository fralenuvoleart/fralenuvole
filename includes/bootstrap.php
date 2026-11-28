<?php
/**
 * Plugin bootstrap.
 *
 * Handles constant definitions, core service loading, and initial system setup.
 *
 * @package Fralenuvole
 */

// Exit if accessed directly. ABSPATH is always defined by WordPress core (wp-load.php)
// before any MU-plugin or regular plugin file executes.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Debug modes via 'frlmode' URL parameter:
 * - disable: Disables the plugin entirely.
 * - core:    Mimics 'disable_plugin' option behavior.
 * - nocache: Bypasses the plugin's cache system.
 * - migrate: Applies Environment Manager Config to current environment.
 *            INTENTIONAL BY DESIGN: unauthenticated anonymous recovery switch — do NOT gate behind login/caps.
 */
if ( isset( $_GET['frlmode'] ) && ! defined( 'FRL_MODE' ) ) {
	define( 'FRL_MODE', sanitize_key( $_GET['frlmode'] ) );
}

// Stop loading if plugin is disabled via FRL_MODE
if ( defined( 'FRL_MODE' ) && FRL_MODE === 'disable' ) {
	return;
}

/**
 * Core plugin constants.
 */

// Load required settings and functions
require_once dirname( __DIR__ ) . '/config/config.php';
require_once FRL_DIR_PATH . 'includes/helpers/functions.php';

require_once FRL_DIR_PATH . 'core/cache/class-cache-manager.php';
Frl_Cache_Manager::init();

require_once FRL_DIR_PATH . 'core/cache/class-cache-operations.php';

require_once FRL_DIR_PATH . 'core/debugger/error-handler.php';
frl_errors_init();

// Page-load RUM beacon; inactive unless the debugger_rum option is on (checked at hook time).
require_once FRL_DIR_PATH . 'core/debugger/rum/rum.php';

// Register rewriter CLI commands for WP-CLI
if ( defined( 'WP_CLI' ) && WP_CLI && ! get_option( frl_prefix( 'disable_rewriter' ), '0' ) ) { // @phpstan-ignore-line alwaysFalse
	require_once FRL_DIR_PATH . 'core/rewriter/cli/class-rewriter-cli.php';
}
