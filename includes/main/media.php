<?php
/**
 * Media features
 * - Custom image sizes
 * - Custom avatars
 *
 * @package Fralenuvole
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Priority 12: after environment enforcement (10), before rewriter (15).
add_action( 'init', 'frl_add_image_sizes', 12, 0 );
add_action( 'init', 'frl_enable_custom_avatar', 12, 0 );
add_filter( 'image_size_names_choose', 'frl_add_image_size_names_choice', 10, 1 );
// Registered in includes/main/media.php so REST /wp/v2/media (Block Editor) uploads execute them.
add_filter( 'sanitize_file_name', 'frl_get_file_nicename', 10, 1 );
add_action( 'add_attachment', 'frl_update_image_metadata', 10, 1 );
add_filter( 'upload_mimes', 'frl_enable_mime_support', 10, 1 );

/**
 * Register custom image sizes based on plugin options.
 *
 * @return void
 */
function frl_add_image_sizes() {
	if ( ! frl_get_option( 'image_sizes' ) ) {
		return;
	}

	static $added = false;
	if ( $added ) {
		return;
	}

	// Cache parsed image sizes to avoid repeated processing
	$image_sizes = frl_cache_remember(
		'options',
		'image_sizes',
		function () {
			$raw          = frl_get_option( 'image_sizes_list' );
			$parsed_sizes = frl_textlist_to_array( $raw );
			return array_filter(
				$parsed_sizes,
				function ( $size ) {
					// $size is always an array, check if it has the expected pipe-separated structure
					return is_array( $size ) && count( $size ) >= 3 && is_numeric( $size[1] ) && is_numeric( $size[2] );
				}
			);
		},
		WEEK_IN_SECONDS
	);

	foreach ( $image_sizes as $size ) {
		// $size[3] is the human-readable media-picker label, not a crop flag.
		add_image_size( $size[0], (int) $size[1], (int) $size[2], false );
	}

	$added = true;
}

/**
 * Append custom image size names to the media picker selection.
 *
 * @param array $sizes Existing image size names.
 * @return array Updated list of image size names.
 */
function frl_add_image_size_names_choice( $sizes ) {
	if ( ! frl_get_option( 'image_sizes' ) ) {
		return $sizes;
	}

	// Cache custom size names for the media picker
	$custom_sizes = frl_cache_remember(
		'options',
		'image_size_names',
		function () {
			$image_sizes_list = frl_get_option( 'image_sizes_list' );
			$image_sizes      = frl_textlist_to_array( $image_sizes_list );

			if ( ! $image_sizes ) {
				return array();
			}

			// Check if we have valid array structure - each item should be an array with at least 4 elements
			if ( frl_is_array_not_empty( $image_sizes ) ) {
				$valid_sizes = array_filter(
					$image_sizes,
					function ( $image_size ) {
						return is_array( $image_size ) && count( $image_size ) >= 4;
					}
				);

				// Note: $image_size[3] is arbitrary admin-authored text from the
				// 'image_sizes_list' textarea option, not a developer-defined
				// literal string, so it is intentionally not passed through __().
				$result = array();
				foreach ( $valid_sizes as $image_size ) {
					$result[ $image_size[0] ] = $image_size[3];
				}
				return $result;
			}

			return array();
		},
		WEEK_IN_SECONDS
	);  // Cache for a week since this rarely changes

	return array_merge( $sizes, $custom_sizes );
}

/**
 * Initialize custom avatar functionality by registering profile fields and filters.
 *
 * @return void
 */
function frl_enable_custom_avatar() {
	if ( ! frl_get_option( 'custom_avatar' ) ) {
		return;
	}

	// Add fields to user profile
	add_action( 'show_user_profile', 'frl_add_avatar_upload_field', 10, 1 );
	add_action( 'edit_user_profile', 'frl_add_avatar_upload_field', 10, 1 );

	// Save custom fields
	add_action( 'personal_options_update', 'frl_save_custom_avatar', 10, 1 );
	add_action( 'edit_user_profile_update', 'frl_save_custom_avatar', 10, 1 );

	// Enqueue necessary scripts
	add_action( 'admin_enqueue_scripts', 'frl_enqueue_avatar_scripts', 10, 1 );

	// Filter avatar - use the existing function from your code
	add_filter( 'get_avatar_data', 'frl_get_avatar_data', 100, 2 );
}

/**
 * Filter avatar data to use a custom uploaded image if available.
 *
 * @param array $args Original avatar arguments.
 * @param mixed $id_or_email User ID or email address.
 * @return array Modified avatar arguments.
 */
function frl_get_avatar_data( $args, $id_or_email ) {
	// Skip processing if not a user ID
	if ( ! is_numeric( $id_or_email ) ) {
		return $args;
	}

	$user_id   = (int) $id_or_email;
	$cache_key = 'avatar_uid' . $user_id;

	// Cache avatar URL in 'admin' (not globally preloaded 'options').
	$sizes = frl_cache_remember(
		'admin',
		$cache_key,
		function () use ( $user_id ) {
			$attachment_id = frl_get_user_meta( $user_id, 'avatar' );
			if ( ! $attachment_id ) {
				return array();
			}
			$image_url = wp_get_attachment_image_url( $attachment_id, 'thumbnail' );
			if ( ! $image_url ) {
				return array();
			}
			return array(
				'url'   => $image_url,
				'found' => true,
			);
		},
		DAY_IN_SECONDS
	);

	if ( ! empty( $sizes ) ) {
		$args['url']          = $sizes['url'];
		$args['found_avatar'] = $sizes['found'];
	}

	return $args;
}

/**
 * Render the custom avatar upload field in the user profile page.
 *
 * @param WP_User $user The user object.
 * @return void
 */
function frl_add_avatar_upload_field( $user ) {
	$avatar_id  = frl_get_user_meta( $user->ID, 'avatar' );
	$avatar_url = $avatar_id ? wp_get_attachment_image_url( $avatar_id, 'thumbnail' ) : '';
	?>
	<h3><?php _e( 'Custom Avatar', 'fralenuvole' ); ?></h3>
	<table class="form-table">
		<tr>
			<th><label for="custom_avatar"><?php _e( 'Upload Avatar', 'fralenuvole' ); ?></label></th>
			<td>
				<div class="custom-avatar-container">
					<div class="custom-avatar-preview" style="margin-bottom: 10px;">
						<?php if ( $avatar_url ) : ?>
							<img src="<?php echo esc_url( $avatar_url ); ?>" style="max-width: 100px; height: auto; border-radius: 50%;">
						<?php endif; ?>
					</div>
					<input type="hidden" name="<?php echo FRL_PREFIX; ?>_avatar_id" id="<?php echo FRL_PREFIX; ?>_avatar_id" value="<?php echo esc_attr( $avatar_id ); ?>">
					<button type="button" class="button" id="upload_avatar_button"><?php _e( 'Upload Image', 'fralenuvole' ); ?></button>
					<?php if ( $avatar_id ) : ?>
						<button type="button" class="button" id="remove_avatar_button"><?php _e( 'Remove', 'fralenuvole' ); ?></button>
					<?php endif; ?>
					<p class="description"><?php _e( 'Upload a custom avatar image. Recommended size: 300x300px.', 'fralenuvole' ); ?></p>
				</div>

				<script>
					jQuery(document).ready(function($) {
						var frame;

						// Upload button click
						$('#upload_avatar_button').on('click', function(e) {
							e.preventDefault();

							// If the media frame already exists, reopen it
							if (frame) {
								frame.open();
								return;
							}

							// Create a new media frame
							frame = wp.media({
								title: '<?php echo esc_js( __( 'Select or Upload Avatar', 'fralenuvole' ) ); ?>',
								button: {
									text: '<?php echo esc_js( __( 'Use this image', 'fralenuvole' ) ); ?>'
								},
								library: {
									type: 'image'
								},
								multiple: false
							});

							// When an image is selected in the media frame...
							frame.on('select', function() {
								var attachment = frame.state().get('selection').first().toJSON();
								$('#<?php echo esc_js( FRL_PREFIX ); ?>_avatar_id').val(attachment.id);

								var imgPreview = '<img src="' + attachment.url + '" style="max-width: 100px; height: auto; border-radius: 50%;">';
								$('.custom-avatar-preview').html(imgPreview);

								// Add remove button if not present
								if ($('#remove_avatar_button').length === 0) {
									$('.custom-avatar-container #upload_avatar_button').after(' <button type="button" class="button" id="remove_avatar_button"><?php echo esc_js( __( 'Remove', 'fralenuvole' ) ); ?></button>');
								}
							});

							// Open the modal
							frame.open();
						});

						// Remove button click
						$(document).on('click', '#remove_avatar_button', function(e) {
							e.preventDefault();
							$('#<?php echo FRL_PREFIX; ?>_avatar_id').val('');
							$('.custom-avatar-preview').empty();
							$(this).remove();
						});
					});
				</script>
			</td>
		</tr>
	</table>
	<?php
}

/**
 * Save the custom avatar attachment ID to user meta.
 *
 * @param int $user_id The ID of the user being updated.
 * @return void
 */
function frl_save_custom_avatar( $user_id ) {
	if ( ! current_user_can( 'edit_user', $user_id ) ) {
		return;
	}

	// Verify nonce before processing avatar upload
	if ( ! check_admin_referer( 'update-user_' . $user_id ) ) {
		return;
	}

	if ( isset( $_POST[ FRL_PREFIX . '_avatar_id' ] ) ) {
		$avatar_id = (int) $_POST[ FRL_PREFIX . '_avatar_id' ];
		frl_update_user_meta( $user_id, 'avatar', $avatar_id );

		// Invalidate avatar cache after update
		$cache_key = 'avatar_uid' . $user_id;
		frl_cache_clear( 'admin', $cache_key );
	}
}

/**
 * Enqueue WordPress media scripts for the avatar uploader on profile pages.
 *
 * @param string $hook The current admin page hook.
 * @return void
 */
function frl_enqueue_avatar_scripts( $hook ) {
	if ( $hook === 'profile.php' || $hook === 'user-edit.php' ) {
		wp_enqueue_media();
	}
}

/**
 * Extend allowed upload MIME types.
 *
 * Adds support for WebP and SVG formats based on plugin settings.
 *
 * @param array $mimes Associative array of allowed file types.
 * @return array Modified array of allowed file types.
 */
function frl_enable_mime_support( array $mimes ): array {
	if ( frl_get_option( 'image_mime_support' ) ) {
		$mimes['webp'] = 'image/webp';
		$mimes['svg']  = 'image/svg+xml';
	}

	return $mimes;
}

/**
 * Sanitize a filename or convert it to a readable title.
 *
 * Handles transliteration of accented characters, case normalization,
 * and removal of trailing numbers.
 *
 * @param string $filename The original filename to sanitize.
 * @param bool   $as_title Whether to format as a title (true) or filename (false).
 * @return string The sanitized filename or formatted title.
 */
function frl_get_file_nicename( $filename, $as_title = false ) {
	// Only sanitize media library / gallery uploads; skip plugin/theme installs
	// and other non-media sanitize_file_name() calls.
	if ( ! $as_title && ! frl_is_media_upload_request() ) {
		return $filename;
	}

	if ( ! frl_get_option( 'image_filename_sanitize' ) ) {
		return $filename;
	}

	$extension = '';
	$basename  = $filename;

	if ( str_contains( $filename, '.' ) ) {
		$extension = ! $as_title ? '.' . pathinfo( $filename, PATHINFO_EXTENSION ) : '';
		$basename  = pathinfo( $filename, PATHINFO_FILENAME );
	}

	if ( function_exists( 'transliterator_transliterate' ) ) {
		$transliterated = transliterator_transliterate( 'Any-Latin; Latin-ASCII', $basename );
		$basename       = is_string( $transliterated ) ? $transliterated : remove_accents( $basename );
	} else {
		$basename = remove_accents( $basename );
	}

	$basename = strtolower( $basename );

	// Remove trailing numbers unless the basename is purely numeric.
	$stripped = preg_replace( '/-?\d+$/', '', $basename );
	if ( is_string( $stripped ) && $stripped !== '' ) {
		$basename = $stripped;
	}

	if ( $as_title ) {
		$title = str_replace( array( '-', '_' ), ' ', $basename );
		$title = preg_replace( '/[^a-z0-9 ]/', '', $title );
		$title = preg_replace( '/\s+/', ' ', $title );

		return ucwords( trim( $title ) );
	}

	$clean_name = str_replace( '_', '-', $basename );
	$clean_name = preg_replace( '/[^a-z0-9-]/', '', $clean_name );
	$clean_name = preg_replace( '/-+/', '-', $clean_name );
	$clean_stem = trim( (string) $clean_name, '-' );

	// Preserve original filename instead of returning a bare '.ext' or empty string.
	if ( '' === $clean_stem ) {
		return $filename;
	}

	return $clean_stem . $extension;
}

/**
 * Automatically set image metadata based on the filename during upload.
 *
 * @param int $attachment_id The ID of the newly uploaded attachment.
 * @return void
 */
function frl_update_image_metadata( $attachment_id ) {
	if ( ! frl_get_option( 'image_filename_sanitize' ) ) {
		return;
	}

	if ( ! wp_attachment_is_image( $attachment_id ) ) {
		return;
	}

	$attached_file = get_attached_file( $attachment_id );
	if ( ! is_string( $attached_file ) || '' === $attached_file ) {
		return;
	}

	$img_title = frl_get_file_nicename( basename( $attached_file ), true );
	if ( '' === $img_title ) {
		return;
	}

	update_post_meta( $attachment_id, '_wp_attachment_image_alt', $img_title );

	wp_update_post(
		array(
			'ID'           => $attachment_id,
			'post_title'   => $img_title,
			'post_excerpt' => $img_title,
			'post_content' => $img_title,
		)
	);
}

