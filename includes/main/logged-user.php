<?php
// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Load post handlers for admin actions (only needed for logged users)
if ( frl_is_administrator_action() ) {
	require_once FRL_DIR_PATH . 'includes/helpers/functions-action-handlers.php';

	// Register the hook only when the function is available
	// Priority 12: after environment enforcement (10), before rewriter (15).
	add_action( 'init', 'frl_process_plugin_actions', 12, 0 );
}

add_action( 'wp_loaded', 'frl_load_logged_user_scripts', 10, 0 );
add_action( 'admin_bar_menu', 'frl_admin_bar_menu_render', 9999, 0 );
add_action( 'admin_notices', 'frl_display_all_admin_notices', 10, 0 );
add_action( 'wp_footer', 'frl_trace_logged_user_visits', 99, 0 );
add_action( 'admin_footer', 'frl_trace_logged_user_visits', 99, 0 );

/**
 * Enqueue scripts and styles for logged-in users.
 *
 * @return void
 */
function frl_load_logged_user_scripts() {
	$assets = array(
		'logged-user-css' => 'assets/css/shared-logged-user.css',
	);

	if ( frl_get_option( 'admin_theme_custom' ) ) {
		$assets['admin-theme-css'] = 'assets/css/admin-theme.css';
	}

	frl_enqueue_scripts( $assets, 'logged_user' );
}


/**
 * Add custom menus and handle node removals in the WordPress admin bar.
 *
 * @return void
 */
function frl_admin_bar_menu_render() {
	$show_custom_menu = (bool) ( frl_get_option( 'custom_ab_menu' ) && frl_has_access() );
	$remove_links     = (bool) frl_get_option( 'ab_remove_links' );

	if ( ! $show_custom_menu && ! $remove_links ) {
		return;
	}

	$user = frl_get_current_user();
	if ( ! $user ) {
		return;
	}
	$user_id = $user->ID;
	$lang    = frl_get_language();

	$cache_key = "{$lang}_adminbar_uid{$user_id}" . ( $show_custom_menu ? '' : '_removal_only' );

	// Cache menu configuration to avoid repeated processing
	$menu_data = frl_cache_remember(
		'admin',
		$cache_key,
		function () use ( $show_custom_menu ) {
			$data = array();

			if ( $show_custom_menu ) {
				$data = frl_admin_bar_add_menu_primary( $data );
				$data = frl_admin_bar_add_menu_secondary( $data );
				$data = frl_admin_bar_add_cpt_links( $data );
			}
			$data = frl_admin_bar_remove_menu( $data );

			if ( $show_custom_menu ) {
				/**
				 * Filter the admin bar menu data so modules can contribute items.
				 *
				 * @param array $data Menu data keyed by section (menu_primary, menu_secondary, cpt_*).
				 */
				$data = apply_filters( 'frl_admin_bar_menu_data', $data );
			}

			return $data;
		}
	);

	global $wp_admin_bar;

	frl_admin_bar_apply_data( $wp_admin_bar, $menu_data, $show_custom_menu );
}

/**
 * Apply cached menu data to the WordPress admin bar.
 *
 * @param WP_Admin_Bar $wp_admin_bar     The WordPress admin bar instance.
 * @param array        $menu_data        Cached menu configuration data.
 * @param bool         $show_custom_menu Whether to render plugin admin menus/tools.
 * @return void
 */
function frl_admin_bar_apply_data( $wp_admin_bar, array $menu_data, bool $show_custom_menu = true ) {
	if ( $show_custom_menu ) {
		// Add page-specific links (never cached, computed per-request)
		frl_admin_bar_add_page_tools( $wp_admin_bar );

		// Apply cached CPT group
		if ( ! empty( $menu_data['cpt_group'] ) ) {
			$wp_admin_bar->add_group(
				array(
					'id'     => $menu_data['cpt_group']['id'],
					'parent' => $menu_data['cpt_group']['parent'],
				)
			);
		}

		// Apply custom menu items (already verified truthy by caller)
		if ( ! empty( $menu_data['menu_secondary'] ) ) {
			foreach ( $menu_data['menu_secondary'] as $item ) {
				$wp_admin_bar->add_menu( $item );
			}
		}

		if ( ! empty( $menu_data['menu_primary'] ) ) {
			foreach ( $menu_data['menu_primary'] as $item ) {
				// Build action URL per request so cached menu items never bake stale REQUEST_URI.
				if ( isset( $item['_frl_action'] ) ) {
					$item['href'] = add_query_arg( FRL_PREFIX . '_action', $item['_frl_action'] );
					unset( $item['_frl_action'] );
				}
				$wp_admin_bar->add_menu( $item );
			}
		}

		// Apply cached CPT links (skip the group entry)
		foreach ( $menu_data as $key => $item ) {
			if ( str_starts_with( $key, 'cpt_' ) && $key !== 'cpt_group' ) {
				$wp_admin_bar->add_node( $item );
			}
		}
	}

	// Remove specified admin bar nodes
	if ( frl_get_option( 'ab_remove_links' ) ) {
		if ( ! empty( $menu_data['my_account_title'] ) ) {
			$my_account = $wp_admin_bar->get_node( 'my-account' );
			if ( isset( $my_account->title ) ) {
				$newtitle = str_replace( 'Howdy,', '', $my_account->title );
				$wp_admin_bar->add_node(
					array(
						'id'    => 'my-account',
						'title' => $newtitle,
					)
				);
			}
		}

		if ( ! empty( $menu_data['ab_remove_links_handles'] ) ) {
			foreach ( $menu_data['ab_remove_links_handles'] as $handle ) {
				if ( is_string( $handle ) ) {
					$wp_admin_bar->remove_node( $handle );
				}
			}
		}

		if ( ! frl_has_access() && ! empty( $menu_data['ab_remove_links_handles_user'] ) ) {
			foreach ( $menu_data['ab_remove_links_handles_user'] as $handle ) {
				if ( is_string( $handle ) ) {
					$wp_admin_bar->remove_node( $handle );
				}
			}
		}
	}
}

/**
 * Prepare primary admin bar menu items.
 *
 * @param array $data Data array to populate with menu items.
 * @return array Updated data array containing primary menu configuration.
 */
function frl_admin_bar_add_menu_primary( $data ) {
	// Check from transient log entries to determine if we should highlight the menu
	$log_count = frl_get_debug_log_count();
	$has_logs  = $log_count > 0;

	// Parent menu - add alert class if there are logs
	$parent_id    = FRL_PREFIX . '-menu-primary';
	$parent_class = $has_logs ? FRL_PREFIX . '-top-toolbar ' . FRL_PREFIX . '-has-logs' : FRL_PREFIX . '-top-toolbar';
	$alt_title    = frl_name();

	$data['menu_primary']['parent'] = array(
		'id'    => $parent_id,
		'title' => '<span class="' . FRL_PREFIX . '-plugin-logo">' . frl_name( 'Plugin' ) . '</span>',
		'href'  => FRL_PLUGIN_ADMIN_URL,
		'meta'  => array(
			'class' => $parent_class,
			'title' => $alt_title,
		),
	);

	// only for plugin admin
	if ( frl_has_access() ) {
		// Debug log entry count
		$data['menu_primary']['debug_log'] = array(
			'id'     => FRL_PREFIX . '-menu-child-debug-log',
			'href'   => FRL_PLUGIN_ADMIN_URL . '#tabs-developer',
			'parent' => $parent_id,
			'meta'   => array( 'class' => FRL_PREFIX . '-ab-debug-log' ),
		);

		if ( $log_count > 0 ) {
			$data['menu_primary']['debug_log']['title'] = '<span class="debug-log-text">' . __( 'Debug Log', 'fralenuvole' ) . '</span><span class="' . FRL_PREFIX . '-count-bubble">' . number_format_i18n( $log_count ) . '</span>';
		} else {
			// Still add the menu item but without count
			$data['menu_primary']['debug_log']['title'] = __( 'Debug Log', 'fralenuvole' );
		}
	}

	// Separator
	$data['menu_primary']['separator'] = array(
		'id'     => FRL_PREFIX . '-primary-separator',
		'parent' => $parent_id,
		'title'  => '',
		'meta'   => array( 'class' => FRL_PREFIX . '-ab-separator' ),
	);

	// Cache management links
	$cache_links = array(
		'clear_scripts_tags' => array(
			'title' => __( 'Clear CSS/JS Caches', 'fralenuvole' ),
			'alt'   => 'Clear Critical CSS and all Scripts Tags Caches',
			'caps'  => '',
		),
		'clear_shortcodes'   => array(
			'title' => __( 'Clear Shortcodes Caches', 'fralenuvole' ),
			'alt'   => 'Clear all Shortcodes Caches',
			'caps'  => '',
		),
		'clear_cache_light'  => array(
			'title' => __( 'Clear Caches (Light)', 'fralenuvole' ),
			'alt'   => 'Clear all plugin caches except Heavy Groups',
			'caps'  => 'superadmin',
		),
		'clear_cache_all'    => array(
			'title' => __( 'Clear Caches (All)', 'fralenuvole' ),
			'alt'   => 'Clear all plugin caches including: ' . implode( ', ', array_map( 'ucfirst', FRL_CACHE_HEAVY_GROUPS ) ),
			'caps'  => 'superadmin',
		),
	);

	foreach ( $cache_links as $action => $args ) {
		if ( ! frl_has_access( $args['caps'] ) ) {
			continue;
		}
		$title = $args['title'];
		$alt   = $args['alt'];

		$data['menu_primary'][ 'cache_' . $action ] = array(
			'id'          => FRL_PREFIX . '-menu-child-' . $action,
			'title'       => $title,
			'_frl_action' => $action,
			'parent'      => $parent_id,
			'meta'        => array(
				'class' => FRL_PREFIX . '-ab-' . $action,
				'title' => $alt,
			),
		);
	}

	return $data;
}

/**
	* Prepare secondary admin bar menu items.
 *
 * @param array $data Data array to populate with menu items.
 * @return array Updated data array containing secondary menu configuration.
 */
function frl_admin_bar_add_menu_secondary( $data ) {
	static $links_custom = null;

	$secondary_id                     = FRL_PREFIX . '-menu-secondary';
	$data['menu_secondary']['parent'] = array(
		'id'    => $secondary_id,
		'title' => '',
		'meta'  => array(
			'class'  => $secondary_id,
			'title'  => __( 'Website Links', 'fralenuvole' ),
			'target' => '_blank',
		),
	);

	// Custom submenu links
	if ( $links_custom === null ) {
		$links_custom = frl_textlist_to_array( frl_get_option( 'custom_ab_links' ) );
	}

	if ( frl_is_array_not_empty( $links_custom ) ) {
		foreach ( $links_custom as $key => $link ) {
			if ( frl_is_array_not_empty( $link ) && count( $link ) >= 2 ) {
				$data['menu_secondary'][ 'custom_submenu_' . $key ] = array(
					'id'     => FRL_PREFIX . '-menu-child-custom-' . $key,
					'title'  => $link[0],
					'href'   => $link[1],
					'parent' => $secondary_id,
					'meta'   => array( 'target' => ( str_contains( $link[1], 'wp-admin' ) ? '_self' : '_blank' ) ),
				);
			}
		}
	}

	return $data;
}

/**
 * Add PageSpeed and Schema Validator links to the admin bar.
 *
 * These links are page-specific and must be computed per-request (never cached).
 *
 * @param WP_Admin_Bar $wp_admin_bar The WordPress admin bar instance.
 * @return void
 */
function frl_admin_bar_add_page_tools( $wp_admin_bar ) {
	$request_path = isset( $_SERVER['REQUEST_URI'] ) ? parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) : '';
	$current_url  = trailingslashit( frl_is_admin() ? home_url() : home_url( $request_path ) );

	$parent_id = FRL_PREFIX . '-menu-primary';
	$wp_admin_bar->add_menu(
		array(
			'id'     => FRL_PREFIX . '-menu-child-pagespeed',
			'title'  => __( 'PageSpeed' ),
			'href'   => 'https://pagespeed.web.dev/report?url=' . $current_url,
			'parent' => $parent_id,
			'meta'   => array( 'target' => '_blank' ),
		)
	);

	$wp_admin_bar->add_menu(
		array(
			'id'     => FRL_PREFIX . '-menu-child-schema',
			'title'  => __( 'Schema Validator' ),
			'href'   => 'https://validator.schema.org/?hl=en-US#url=' . $current_url,
			'parent' => $parent_id,
			'meta'   => array( 'target' => '_blank' ),
		)
	);
}

/**
 * Add Custom Post Type (CPT) links to the cached menu data.
 *
 * CPT links are static (from FRL_ADMINBAR_CPT_LIST constant) and safe to cache per-user.
 *
 * @param array $data The cached menu data array.
 * @return array Updated data array containing CPT group and link entries.
 */
function frl_admin_bar_add_cpt_links( $data ) {
	$cpt_list     = FRL_ADMINBAR_CPT_LIST;
	$cpt_group_id = FRL_PREFIX . '-cpt-menu-group';

	$data['cpt_group'] = array(
		'id'     => $cpt_group_id,
		'parent' => 'new-content',
	);

	foreach ( $cpt_list as $key => $value ) {
		if ( frl_has_access( $value['access'] ) ) {
			$href                  = str_starts_with( $value['href'], '/' ) || str_starts_with( $value['href'], 'http' )
				? $value['href']
				: admin_url( $value['href'] );
			$data[ 'cpt_' . $key ] = array(
				'id'     => 'cpt-menu-' . $key,
				'title'  => $value['title'],
				'parent' => $cpt_group_id,
				'href'   => $href,
			);
		}
	}

	return $data;
}

/**
 * Prepare data for admin bar node removals.
 *
 * @param array $data Data array to populate with removal handles.
 * @return array Updated data array.
 */
function frl_admin_bar_remove_menu( $data ) {
	// Skip if feature is not enabled
	if ( ! frl_get_option( 'ab_remove_links' ) ) {
		return $data;
	}

	// Data preparation
	$data['my_account_title'] = true;

	$raw_handles                     = frl_get_option( 'ab_remove_links_handles' ) ?? '';
	$option_handles                  = array_unique(
		array_filter(
			array_map( 'trim', explode( "\n", $raw_handles ) )
		)
	);
	$data['ab_remove_links_handles'] = array_merge( $option_handles, array( 'wp-logo', 'search' ) );

	$handles_user_raw    = frl_get_option( 'ab_remove_links_handles_user' );
	$handles_user_parsed = frl_textlist_to_array( $handles_user_raw );

	// Convert nested array back to flat array since these are simple strings
	$data['ab_remove_links_handles_user'] = array_map(
		function ( $item ) {
			return is_array( $item ) ? $item[0] : $item;
		},
		$handles_user_parsed
	);

	return $data;
}

/**
 * Get the number of non-Info, non-ignored entries in the debug log.
 *
 * Capped to the last 100KB since this runs on every admin-bar render.
 * Delegates to frl_get_debug_log_count_cached() for filemtime()-based
 * invalidation.
 *
 * @return int Total count of non-ignored, non-Info log entries (last 100KB).
 */
function frl_get_debug_log_count() {
	return frl_get_debug_log_count_cached( 'debug_log_count_fast', 100 * 1024 );
}

/**
 * Track and store the last 10 unique page visits for logged-in users.
 *
 * Visits are tracked in user meta and deduplicated if the same URL is visited within 5 minutes.
 *
 * @return void
 */
function frl_trace_logged_user_visits() {
	// Check for specific actions and option gating BEFORE hitting the visits cache.
	// Note: clear_visits is handled by frl_post_clear_visits via admin-post.php.
	if ( isset( $_GET['refresh_visits'] ) ) {
		return; // Don't track visits initiated by refresh button.
	}

	if ( ! frl_is_logged_in() || ! frl_get_option( 'logged_user_visits' ) ) {
		return;
	}

	// Fast-path transient deduplication before user-meta reads.
	$user_id = get_current_user_id();
	if ( $user_id && ! empty( $_SERVER['REQUEST_URI'] ) ) {
		$request_hash = md5( ( $_SERVER['HTTP_HOST'] ?? '' ) . $_SERVER['REQUEST_URI'] );
		$dedup_key    = 'visit_dedup_' . $user_id . '_' . $request_hash;
		if ( frl_cache_get( 'visits', $dedup_key ) ) {
			return;
		}
	}

	// Skip invalid page requests, administrator actions, 404s, or attachment pages.
	if (
		! frl_is_valid_page_request() ||
		frl_is_administrator_action() ||
		( function_exists( 'is_404' ) && is_404() ) ||
		( function_exists( 'is_attachment' ) && is_attachment() )
	) {
		return;
	}

	// Perform the main query check *here*, where it's reliable
	if ( ! is_main_query() ) {
		// Don't track visits for secondary queries (like AJAX calls within a page)
		return;
	}

	// --- All checks passed, proceed with tracking ---
	// Get basic user info
	$user    = frl_get_current_user();
	$user_id = $user->ID;

	// Get the current full URL
	$current_url  = frl_is_https() ? 'https' : 'http';
	$current_url .= '://';
	if ( isset( $_SERVER['HTTP_HOST'] ) ) {
		$current_url .= $_SERVER['HTTP_HOST'];
	}
	if ( isset( $_SERVER['REQUEST_URI'] ) ) {
		$current_url .= $_SERVER['REQUEST_URI'];
	}

	// Skip if URL couldn't be determined (should rarely happen)
	if ( empty( $current_url ) ) { // @phpstan-ignore-line emptyFunctionResult
		return;
	}

	// Get existing visit data from user meta
	$visits = frl_get_user_meta( $user_id, 'user_visits' ) ?: array();

	// Check for duplicates (same user, same URL, within 5 minutes — parse stored site-local time via wp_timezone()).
	$tz     = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
	$cutoff = time() - 300;
	foreach ( $visits as $visit ) {
		if (
			is_array( $visit ) &&
			isset( $visit['page'], $visit['timestamp'] ) &&
			$visit['page'] === $current_url
		) {
			$visit_dt = date_create_immutable_from_format( 'Y-m-d H:i:s', (string) $visit['timestamp'], $tz );
			if ( false !== $visit_dt && $visit_dt->getTimestamp() > $cutoff ) {
				// Already tracked this page recently
				return;
			}
		}
	}

	// Add current visit with full URL
	array_unshift(
		$visits,
		array(
			'page'      => $current_url, // Store the full URL
			'timestamp' => current_time( 'mysql' ),
		)
	);

	// Keep only the last 10 visits
	$visits = array_slice( $visits, 0, 10 );

	// Store in user meta
	frl_update_user_meta( $user_id, 'user_visits', $visits );

	// Set transient deduplication flag for fast-path on next request (5 min TTL)
	if ( isset( $dedup_key ) ) {
		frl_cache_set( 'visits', $dedup_key, true, 300 );
	}
}
