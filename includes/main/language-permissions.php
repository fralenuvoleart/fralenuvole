<?php
/**
 * Per-language post editing permissions and Copy Blocks row action.
 *
 * Registers positive per-post-type × language capabilities
 * (`edit_{post_type}_lang_{slug}`) on the administrator role so any role
 * manager (e.g. User Role Editor) discovers them without plugin-specific hooks.
 *
 * Implicit opt-in: administrators always bypass; non-admin users holding none
 * of a post type's language caps remain unrestricted; users holding one or more
 * can edit, publish, delete, and create only in those languages.
 *
 * @package Fralenuvole
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', 'frl_lang_perms_init', 20, 0 );

/**
 * Bootstrap language edit permissions when enabled and a multilingual plugin is active.
 *
 * @return void
 */
function frl_lang_perms_init(): void {
	if ( ! frl_get_option( 'post_lang_edit_caps', 0 ) ) {
		return;
	}

	if ( ! frl_is_multilingual_plugin_active() ) {
		return;
	}

	frl_lang_perms_sync_admin_caps();

	add_filter( 'map_meta_cap', 'frl_lang_perms_map_meta_cap', 20, 4 );
	add_action( 'load-post-new.php', 'frl_lang_perms_guard_post_new', 10, 0 );

	foreach ( frl_lang_perms_get_post_types() as $post_type ) {
		add_filter( "rest_pre_insert_{$post_type}", 'frl_lang_perms_guard_rest_insert', 20, 2 );
	}

	if ( is_admin() ) {
		add_filter( 'post_row_actions', 'frl_lang_perms_add_copy_blocks_action', 20, 2 );
		add_filter( 'page_row_actions', 'frl_lang_perms_add_copy_blocks_action', 20, 2 );
		add_action( 'admin_footer-edit.php', 'frl_lang_perms_print_copy_blocks_script', 20, 0 );
		add_action( 'wp_ajax_frl_copy_post_blocks', 'frl_lang_perms_ajax_copy_blocks', 10, 0 );
	}
}

/**
 * Build the capability name for a post type and language slug.
 *
 * @param string $post_type Post type slug.
 * @param string $lang      Language slug.
 * @return string
 */
function frl_lang_perms_cap_name( string $post_type, string $lang ): string {
	return 'edit_' . $post_type . '_lang_' . $lang;
}

/**
 * Build the capability prefix for a post type.
 *
 * @param string $post_type Post type slug.
 * @return string
 */
function frl_lang_perms_cap_prefix( string $post_type ): string {
	return 'edit_' . $post_type . '_lang_';
}

/**
 * Return post types subject to per-language permissions.
 *
 * @return array<int, string>
 */
function frl_lang_perms_get_post_types(): array {
	$types = defined( 'FRL_LANG_CAP_POST_TYPES' ) && is_array( FRL_LANG_CAP_POST_TYPES )
		? FRL_LANG_CAP_POST_TYPES
		: array();

	// Always intersect with Polylang's translatable set, so only translatable post types are exposed.
	if ( function_exists( 'pll_get_post_types' ) ) {
		$pll = pll_get_post_types( array(), 'names' );
		if ( is_array( $pll ) ) {
			$types = array_values( array_intersect( $types, $pll ) );
		}
	}

	// Fall back to all UI post types when the constant is not configured.
	if ( empty( $types ) ) {
		$all = get_post_types( array( 'show_ui' => true ), 'names' );
		return array_values( array_filter( array_map( 'strval', is_array( $all ) ? $all : array() ) ) );
	}

	return array_values( array_filter( array_map( 'strval', $types ) ) );
}

/**
 * Sync generated language capabilities onto the administrator role when the set changes.
 *
 * @return void
 */
function frl_lang_perms_sync_admin_caps(): void {
	$post_types = frl_lang_perms_get_post_types();
	$languages  = frl_get_active_languages();

	if ( empty( $post_types ) || empty( $languages ) ) {
		return;
	}

	$caps = array();
	foreach ( $post_types as $post_type ) {
		foreach ( $languages as $lang ) {
			$lang = sanitize_key( (string) $lang );
			if ( '' !== $lang ) {
				$caps[] = frl_lang_perms_cap_name( $post_type, $lang );
			}
		}
	}

	if ( empty( $caps ) ) {
		return;
	}

	sort( $caps );
	$hash        = md5( implode( ',', $caps ) );
	$option_name = frl_prefix( 'lang_perms_caps_hash' );

	if ( get_option( $option_name, '' ) === $hash ) {
		return;
	}

	$admin_role = get_role( 'administrator' );
	if ( ! $admin_role ) {
		return;
	}

	foreach ( $caps as $cap ) {
		if ( ! $admin_role->has_cap( $cap ) ) {
			$admin_role->add_cap( $cap );
		}
	}

	update_option( $option_name, $hash, false );
}

/**
 * Determine whether a user may edit content of a given post type in a given language.
 *
 * @param int    $user_id   WordPress user ID.
 * @param string $post_type Post type slug.
 * @param string $lang      Language slug.
 * @return bool
 */
function frl_lang_perms_user_can_edit_lang( int $user_id, string $post_type, string $lang ): bool {
	if ( $user_id <= 0 || '' === $lang ) {
		return true;
	}

	if ( function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) ) {
		return true;
	}

	$user = get_userdata( $user_id );
	if ( ! $user || ! isset( $user->allcaps ) || ! is_array( $user->allcaps ) ) {
		return true;
	}

	if ( ! empty( $user->allcaps['manage_options'] ) ) {
		return true;
	}

	if ( ! in_array( $post_type, frl_lang_perms_get_post_types(), true ) ) {
		return true;
	}

	$prefix        = frl_lang_perms_cap_prefix( $post_type );
	$has_any_limit = false;

	foreach ( $user->allcaps as $cap_key => $granted ) {
		if ( $granted && is_string( $cap_key ) && str_starts_with( $cap_key, $prefix ) ) {
			$has_any_limit = true;
			break;
		}
	}

	// Implicit opt-in: users without any language cap for this post type are unrestricted.
	if ( ! $has_any_limit ) {
		return true;
	}

	$required_cap = frl_lang_perms_cap_name( $post_type, sanitize_key( $lang ) );
	return ! empty( $user->allcaps[ $required_cap ] );
}

/**
 * Enforce language edit permissions on post meta capabilities.
 *
 * @param array  $caps    Required primitive capabilities.
 * @param string $cap     Meta capability being checked.
 * @param int    $user_id User ID.
 * @param array  $args    Additional arguments (post ID at index 0).
 * @return array
 */
function frl_lang_perms_map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
	if ( ! in_array( $cap, array( 'edit_post', 'delete_post', 'publish_post' ), true ) ) {
		return $caps;
	}

	if ( in_array( 'do_not_allow', $caps, true ) ) {
		return $caps;
	}

	$post_id = isset( $args[0] ) ? (int) $args[0] : 0;
	if ( $post_id <= 0 ) {
		return $caps;
	}

	$post = get_post( $post_id );
	if ( ! $post ) {
		return $caps;
	}

	$lang = frl_get_language( $post_id, 'post' );
	if ( '' === $lang ) {
		return $caps;
	}

	if ( ! frl_lang_perms_user_can_edit_lang( $user_id, (string) $post->post_type, $lang ) ) {
		return array( 'do_not_allow' );
	}

	return $caps;
}

/**
 * Resolve target language for a new post request in wp-admin.
 *
 * @return string
 */
function frl_lang_perms_resolve_request_lang(): string {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only capability check on post-new.php.
	if ( ! empty( $_GET['new_lang'] ) ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return sanitize_key( wp_unslash( $_GET['new_lang'] ) );
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only capability check.
	if ( ! empty( $_POST['post_lang_choice'] ) ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return sanitize_key( wp_unslash( $_POST['post_lang_choice'] ) );
	}

	return sanitize_key( frl_get_default_language() );
}

/**
 * Block opening post-new.php for a disallowed language (e.g. Polylang's "+" translation link).
 *
 * @return void
 */
function frl_lang_perms_guard_post_new(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Standard WP post-new.php query parameter.
	$post_type = ! empty( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : 'post';
	$lang      = frl_lang_perms_resolve_request_lang();

	if ( ! frl_lang_perms_user_can_edit_lang( get_current_user_id(), $post_type, $lang ) ) {
		wp_die(
			esc_html__( 'You are not allowed to create content in this language.', 'fralenuvole' ),
			'',
			array( 'response' => 403 )
		);
	}
}

/**
 * Block REST API post creation/updates in a disallowed language.
 *
 * @param stdClass|WP_Error $prepared_post Prepared post object.
 * @param WP_REST_Request   $request       REST request.
 * @return stdClass|WP_Error
 */
function frl_lang_perms_guard_rest_insert( $prepared_post, $request ) {
	if ( is_wp_error( $prepared_post ) || ! is_object( $prepared_post ) ) {
		return $prepared_post;
	}

	$post_type = isset( $prepared_post->post_type ) ? (string) $prepared_post->post_type : '';
	if ( '' === $post_type ) {
		return $prepared_post;
	}

	$lang = '';
	if ( ! empty( $prepared_post->ID ) ) {
		$lang = frl_get_language( (int) $prepared_post->ID, 'post' );
	}

	if ( '' === $lang && is_object( $request ) && method_exists( $request, 'get_param' ) ) {
		$param_lang = $request->get_param( 'lang' );
		if ( is_string( $param_lang ) && '' !== $param_lang ) {
			$lang = sanitize_key( $param_lang );
		}
	}

	if ( '' === $lang ) {
		$lang = frl_lang_perms_resolve_request_lang();
	}

	if ( ! frl_lang_perms_user_can_edit_lang( get_current_user_id(), $post_type, $lang ) ) {
		return new WP_Error(
			'frl_lang_forbidden',
			__( 'You are not allowed to edit content in this language.', 'fralenuvole' ),
			array( 'status' => 403 )
		);
	}

	return $prepared_post;
}

/**
 * Check whether a post is locked by language permissions for a user who can otherwise read/edit that post type.
 *
 * @param int     $user_id User ID.
 * @param WP_Post $post    Post object.
 * @return bool
 */
function frl_lang_perms_can_copy_locked_post( int $user_id, $post ): bool {
	if ( ! $post || ! isset( $post->ID, $post->post_type, $post->post_status ) ) {
		return false;
	}

	if ( 'trash' === $post->post_status ) {
		return false;
	}

	$lang = frl_get_language( (int) $post->ID, 'post' );
	if ( '' === $lang ) {
		return false;
	}

	if ( frl_lang_perms_user_can_edit_lang( $user_id, (string) $post->post_type, $lang ) ) {
		return false;
	}

	$post_type_obj = get_post_type_object( (string) $post->post_type );
	if ( ! $post_type_obj || empty( $post_type_obj->cap->edit_posts ) ) {
		return false;
	}

	if ( ! user_can( $user_id, $post_type_obj->cap->edit_posts ) ) {
		return false;
	}

	return user_can( $user_id, 'read_post', (int) $post->ID );
}

/**
 * Add a "Copy blocks" row action on posts locked by language permissions.
 *
 * @param array   $actions Existing row actions.
 * @param WP_Post $post    Current post object.
 * @return array
 */
function frl_lang_perms_add_copy_blocks_action( array $actions, $post ): array {
	if ( ! frl_lang_perms_can_copy_locked_post( get_current_user_id(), $post ) ) {
		return $actions;
	}

	$post_id = (int) $post->ID;
	$nonce   = wp_create_nonce( 'frl_copy_blocks_' . $post_id );

	$actions['frl_copy_blocks'] = sprintf(
		'<a href="#" class="frl-copy-blocks" data-post-id="%d" data-nonce="%s">%s</a>',
		$post_id,
		esc_attr( $nonce ),
		esc_html__( 'Copy blocks', 'fralenuvole' )
	);

	return $actions;
}

/**
 * AJAX handler returning raw post_content for a language-locked post the user may read.
 *
 * @return void
 */
function frl_lang_perms_ajax_copy_blocks(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified immediately below via check_ajax_referer().
	$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;

	if ( $post_id <= 0 ) {
		wp_send_json_error( array( 'message' => 'Invalid post ID.' ), 400 );
	}

	check_ajax_referer( 'frl_copy_blocks_' . $post_id, 'nonce' );

	$post = get_post( $post_id );
	if ( ! $post || ! frl_lang_perms_can_copy_locked_post( get_current_user_id(), $post ) ) {
		wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
	}

	wp_send_json_success( array( 'content' => (string) $post->post_content ) );
}

/**
 * Output minimal inline JS on edit.php to handle the "Copy blocks" row action.
 *
 * @return void
 */
function frl_lang_perms_print_copy_blocks_script(): void {
	$copied_label = esc_js( __( 'Copied', 'fralenuvole' ) );
	$failed_label = esc_js( __( 'Copy failed', 'fralenuvole' ) );
	?>
<script>
document.addEventListener('click', function (e) {
	var link = e.target.closest('a.frl-copy-blocks');
	if (!link) {
		return;
	}
	e.preventDefault();
	var originalText = link.textContent;
	var body = new URLSearchParams({
		action: 'frl_copy_post_blocks',
		post_id: link.dataset.postId || '',
		nonce: link.dataset.nonce || ''
	});
	fetch(window.ajaxurl, {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
		body: body.toString()
	})
		.then(function (r) { return r.json(); })
		.then(function (res) {
			if (!res || !res.success || typeof res.data.content !== 'string') {
				throw new Error('denied');
			}
			if (navigator.clipboard && navigator.clipboard.writeText) {
				return navigator.clipboard.writeText(res.data.content);
			}
			var ta = document.createElement('textarea');
			ta.value = res.data.content;
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild(ta);
			ta.select();
			document.execCommand('copy');
			document.body.removeChild(ta);
		})
		.then(function () {
			link.textContent = '<?php echo $copied_label; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped with esc_js() above. ?>';
			setTimeout(function () { link.textContent = originalText; }, 2000);
		})
		.catch(function () {
			link.textContent = '<?php echo $failed_label; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped with esc_js() above. ?>';
			setTimeout(function () { link.textContent = originalText; }, 2000);
		});
});
</script>
	<?php
}
