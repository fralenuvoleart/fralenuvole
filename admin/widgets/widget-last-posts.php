<?php
// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the 'Last Updates' dashboard widget content.
 *
 * Fetches the 5 most recently modified posts of any type and renders them as a list.
 *
 * Note: this callback is already wrapped in a 15-minute, refresh-button-clearable
 * cache by Frl_Dashboard_Renderer::render_widget() (cache key 'admin'/'widget_last_posts').
 * Adding a second, independently-keyed cache layer here would not reduce load further
 * and would defeat the widget's "Refresh" button (it only clears the outer key), so
 * this function intentionally runs uncached — consistent with how the outer wrapper
 * already amortizes the cost across dashboard loads.
 *
 * @return string The generated HTML content for the widget.
 */
function frl_render_last_posts_widget() {
	$args = array(
		'post_type'           => get_post_types( array( 'public' => true ) ),
		'post_status'         => array( 'publish', 'draft', 'pending', 'private' ),
		'posts_per_page'      => 5,
		'orderby'             => 'modified',
		'order'               => 'DESC',
		'no_found_rows'       => true,
		'ignore_sticky_posts' => true,
		'lang'                => '', // Deactivate Polylang filter to return posts across all languages
	);

	$last_posts = new WP_Query( $args );
	$output     = '';

	if ( $last_posts->have_posts() ) {
		while ( $last_posts->have_posts() ) {
			$last_posts->the_post();
			$post_id        = get_the_ID();
			$post_title     = get_the_title();
			$post_type      = get_post_type();
			$post_permalink = get_the_permalink();

			$max_chars       = 8;
			$post_type_label = mb_strlen( $post_type ) > $max_chars
				? ucfirst( mb_substr( $post_type, 0, $max_chars ) ) . '...'
				: ucfirst( $post_type );

			$post_type_link = admin_url( 'edit.php?post_type=' . $post_type );
			$edit_link      = get_edit_post_link( $post_id );
			$modified_time  = get_the_modified_time( 'U' );
			// phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- Intentional: get_the_modified_time('U') returns a "local-time-as-fake-UTC" timestamp (WP core's mysql2date() treats 'U'/'G' formats as UTC-interpreted regardless of $gmt), matching current_time('timestamp')'s basis exactly. Using time() here would introduce an offset bug equal to the site's GMT offset.
			$time_ago = human_time_diff( $modified_time, current_time( 'timestamp' ) ) . ' ' . __( 'ago', 'fralenuvole' );
			// Resolve last editor: 1) First retrieve by _edit_last meta; 2) Fallback to post revisions.
			$last_editor_id = (int) get_post_meta( $post_id, '_edit_last', true );
			$editor         = $last_editor_id ? get_userdata( $last_editor_id ) : false;

			if ( ! $editor ) {
				$revisions = wp_get_post_revisions( $post_id, array( 'posts_per_page' => 5 ) );
				if ( ! empty( $revisions ) ) {
					foreach ( $revisions as $rev ) {
						if ( ! wp_is_post_autosave( $rev ) && ! empty( $rev->post_author ) ) {
							$candidate = get_userdata( (int) $rev->post_author );
							if ( $candidate ) {
								$editor = $candidate;
								break;
							}
						}
					}
				}
			}

			if ( $editor ) {
				$author_name = $editor->user_login;
				$author_link = admin_url( 'user-edit.php?user_id=' . (int) $editor->ID );
			} else {
				$author_id   = (int) get_the_author_meta( 'ID' );
				$author_name = get_the_author_meta( 'user_login', $author_id );
				$author_link = admin_url( 'user-edit.php?user_id=' . $author_id );
			}

			$edit_html = ! empty( $edit_link )
				? '<a href="' . esc_url( $edit_link ) . '" class="post-edit"><span class="dashicons dashicons-edit"></span></a>'
				: '';

			$title_html = ! empty( $post_permalink )
				? '<a href="' . esc_url( $post_permalink ) . '">' . esc_html( $post_title ) . '</a>'
				: esc_html( $post_title );

			$output .= sprintf(
				'<article class="post-item">
                    <div class="post-edit">
                        %1$s
                    </div>
                    <div class="post-title">
                        %2$s
                    </div>
                    <div class="post-type">
                        <a title="%3$s" class="post-type" href="%4$s">%5$s</a>
                    </div>
                    <div class="post-meta">
                        <div class="post-date">
                            <time datetime="%6$s">%7$s</time>
                        </div>
                        <div class="post-author">
                            <a href="%8$s">%9$s</a>
                        </div>
                    </div>
                </article>',
				$edit_html,
				$title_html,
				esc_attr( $post_type ),
				esc_url( $post_type_link ),
				esc_html( $post_type_label ),
				esc_attr( (string) get_the_modified_date( 'c' ) ),
				esc_html( $time_ago ),
				esc_url( $author_link ),
				esc_html( $author_name )
			);
		}
		wp_reset_postdata();
	} else {
		$output .= '<p>' . esc_html__( 'No recent updates found.', 'fralenuvole' ) . '</p>';
	}

	return $output;
}
