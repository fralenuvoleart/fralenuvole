<?php

/**
 * Module Name: WS Form
 * Description: WS Form specific functionalities and webhooks
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Load WS Form configuration
require_once __DIR__ . '/config-constants-wsform.php';
require_once FRL_DIR_PATH . 'public/channel-tracking.php';
require_once __DIR__ . '/email-directives.php';

// Register WS Form Stats widget, phone sanitizer, external footer, and webhook features at plugins_loaded/10.
add_action(
	'plugins_loaded',
	'frl_wsf_init',
	10,
	0
);

// Pre-render fields for translation
add_filter(
	'wsf_pre_render',
	'frl_wsf_translate_fields',
	10,
	2
);

// Add filter for invalid feedback text
add_filter(
	'wsf_field_invalid_feedback_text',
	'frl_wsf_translate_invalid_text',
	10,
	1
);

// Translate action strings (inline success message, email subject/body) dynamically on submit
add_filter(
	'wsf_actions_post_submit',
	'frl_wsf_translate_submit_actions',
	10,
	3
);

/**
 * Override `ver` param on the `ws-form-external-intl-tel-input` script handle
 * so the 19.2.19 build of the international telephone input is loaded
 * instead of cached stale copies.
 */
add_filter(
	'script_loader_src',
	function (
		$src,
		$handle
	) {
		if ( 'ws-form-external-intl-tel-input' === $handle ) {
			$src = add_query_arg( 'ver', '19.2.19', remove_query_arg( 'ver', $src ) );
		}
		return $src;
	},
	20,
	2
);

/**
 * Map WS Form's legacy `separateDialCode` option to `showSelectedDialCode`
 * expected by bundled intl-tel-input 19.2.19, handling deferred script loads
 * and RTL dial-code rendering (`+995` instead of `995+`).
 */
add_action(
	'wp_print_footer_scripts',
	function () {
		if ( ! wp_script_is( 'ws-form-external-intl-tel-input', 'enqueued' ) ) {
			return;
		}
		wp_add_inline_script(
			'ws-form-external-intl-tel-input',
			'(function(){function p(){if(typeof window.intlTelInput!=="function"||window.intlTelInput._frlPatched)return;var o=window.intlTelInput;var w=function(i,c){if(c&&c.separateDialCode&&typeof c.showSelectedDialCode==="undefined"){c.showSelectedDialCode=true;}return o.call(this,i,c);};Object.assign(w,o);w._frlPatched=true;window.intlTelInput=w;}p();var s=document.getElementById("ws-form-external-intl-tel-input-js");if(s)s.addEventListener("load",p);document.addEventListener("DOMContentLoaded",p);})();',
			'after'
		);
		echo '<style id="frl-iti-rtl-css">[dir="rtl"] .iti__selected-dial-code,[dir="rtl"] .iti__dial-code{direction:ltr;unicode-bidi:isolate;}</style>' . "\n";
	},
	1
);

/**
 * Initialize WS Form additional features
 */
function frl_wsf_init() {
	if ( frl_get_option( 'wsform_phone_validation' ) ) {
		require_once __DIR__ . '/phone/phone-validation.php';
	}
	if ( frl_get_option( 'wsform_external_footer' ) ) {
		require_once __DIR__ . '/external-footer-wsform.php';
	}
	if ( frl_get_option( 'wsform_webhook' ) ) {
		frl_wsf_init_webhook();
	}

	if ( frl_get_option( 'wsform_dash_widget' ) ) {
		frl_wsf_init_stats();
	}

	if ( frl_get_option( 'wsform_channel_tracking' ) ) {
		frl_channel_tracking_init();
	}
}

/**
 * Returns the resolved webhook configs for the current environment.
 * Always available regardless of whether the webhook subsystem is active.
 *
 * Lookup order for the config key:
 *   1. env config 'webhook_config' (explicit, set per brand template)
 *   2. env config 'prefix'         (fallback — covers stale cache with old env config)
 *   3. false                        (no lookup, return empty)
 *
 * Applies any per-domain overrides from the env config 'webhooks' key
 * on top of the base WSFORM_ALL_WEBHOOKS_CONFIG entry.
 *
 * @return array
 */
function frl_wsf_get_all_webhook_configs(): array {
	$env_config = frl_environment_get_config();

	// If webhook_config is explicitly false, do not fall back to prefix
	if ( array_key_exists( 'webhook_config', $env_config ) && $env_config['webhook_config'] === false ) {
		return array();
	}

	$config_key = $env_config['webhook_config'] ?? $env_config['prefix'] ?? false;

	return ( $config_key && isset( WSFORM_ALL_WEBHOOKS_CONFIG[ $config_key ] ) )
		? WSFORM_ALL_WEBHOOKS_CONFIG[ $config_key ]
		: array();
}

/**
 * Init WS Form Webhook specific functionalities.
 */
function frl_wsf_init_webhook() {
	require_once __DIR__ . '/webhooks-wsform.php';
}


// Callback function for the wsf_field_invalid_feedback_text filter hook
function frl_wsf_translate_invalid_text( $text ) {
	return frl_get_translation( $text );
}

// Translate labels and options, and set field default values
function frl_wsf_translate_fields( $form, $preview ) {
	/** @disregard P1010 Undefined type */
	$fields = wsf_form_get_fields( $form );
	if ( ! is_iterable( $fields ) ) {
		return $form;
	}
	foreach ( $fields as $object ) {
		if ( ! is_object( $object ) || ! isset( $object->id ) ) {
			continue;
		}
		/** @disregard P1010 Undefined type */
		$field = wsf_field_get_object( $form, $object->id );

		// Skip if field not found
		if ( $field === null ) {
			continue;
		}

		// Translate Labels
		if ( empty( $field->meta->hidden ) && isset( $field->label ) && is_string( $field->label ) ) {
			$field->label = frl_get_translation( $field->label );
		}

		// Translate international phone validation labels.
		if ( empty( $field->meta->hidden ) && isset( $field->type, $field->meta ) && 'tel' === $field->type && is_object( $field->meta ) ) {
			foreach ( array(
				'intl_tel_input_label_number',
				'intl_tel_input_label_country_code',
				'intl_tel_input_label_short',
				'intl_tel_input_label_long',
			) as $tel_label_key ) {
				if ( isset( $field->meta->$tel_label_key ) && is_string( $field->meta->$tel_label_key ) && '' !== $field->meta->$tel_label_key ) {
					$field->meta->$tel_label_key = frl_get_translation( $field->meta->$tel_label_key );
				}
			}
		}

		// Translate fields
		if ( isset( $field->meta->class_field ) && str_contains( $field->meta->class_field, FRL_PREFIX . '-translate' ) ) {

			// Translate select options
			if ( 'select' === $field->type ) {
				if ( isset( $field->meta->placeholder_row ) && is_string( $field->meta->placeholder_row ) ) {
					$field->meta->placeholder_row = frl_get_translation( $field->meta->placeholder_row );
				}

				$rows = $field->meta->data_grid_select->groups[0]->rows ?? null;
				if ( is_iterable( $rows ) ) {
					foreach ( $rows as $key => $row ) {
						if ( ! is_object( $row ) || ! isset( $row->data[0] ) || ! is_string( $row->data[0] ) ) {
							continue;
						}
						$option = $row->data[0];
						$field->meta->data_grid_select->groups[0]->rows[ $key ]->data[0] = frl_get_translation( $option );
					}
				}
			}
		}

		if ( isset( $field->meta->default_value ) ) {
			$default = $field->meta->default_value;

			if ( '#refer_url' === $default ) {
				$referrer                   = sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ?? '' ) );
				$field->meta->default_value = $referrer;
			} elseif ( '#user_ip' === $default ) {
				$field->meta->default_value = frl_get_client_ip();
			} elseif ( '#lang' === $default ) {
				$field->meta->default_value = strtoupper( frl_get_language() );
			} elseif ( '#service_type' === $default ) {
				global $post;
				$service_type               = $post ? frl_get_post_meta( $post->ID, 'service-settings_service-type', true ) : '';
				$field->meta->default_value = $service_type ?: 'Webpage';
			}
		}
	}

	return $form;
}

/**
 * Translates WS Form action strings returned via AJAX: the inline success message
 * (WS Form "Show Message" action) and the email action's subject and HTML body.
 * This avoids the issue where translated CSS content gets frozen in the page cache.
 *
 * @param array  $actions The actions array.
 * @param object $form    The form object.
 * @param object $submit  The submit object.
 * @return array The modified actions array.
 */
function frl_wsf_translate_submit_actions( $actions, $form, $submit ) {
	if ( ! is_array( $actions ) ) {
		return $actions;
	}

	// Check if we need the weekend inline-message override (unwrap WS Form's ['value' => ...] shape).
	$is_weekend = false;
	if ( isset( $submit->meta ) && is_iterable( $submit->meta ) ) {
		foreach ( $submit->meta as $key => $raw_value ) {
			if ( ! is_string( $key ) || ! str_starts_with( $key, 'field_' ) ) {
				continue;
			}
			$val = is_array( $raw_value ) ? ( $raw_value['value'] ?? reset( $raw_value ) ) : $raw_value;
			if ( is_array( $val ) ) {
				$val = reset( $val );
			}
			if ( $val !== 'Sat' && $val !== 'Sun' ) {
				continue;
			}
			$field_id = (int) str_replace( 'field_', '', $key );
			/** @disregard P1010 Undefined type */
			$field = wsf_field_get_object( $form, $field_id );
			if ( $field && isset( $field->label ) && $field->label === 'Date' ) {
				$is_weekend = true;
				break;
			}
		}
	}

	// Derive language from the page the form is on, not from the request context.
	// WS Form submits via REST API (wp-json/ws-form/v1/submit) which hits the main
	// domain without a language prefix — pll_current_language() would return the
	// default, short-circuiting frl_get_translation() before pll_translate_string().
	$lang = frl_get_language( (int) ( $submit->meta['post_id'] ?? 0 ) );

	foreach ( $actions as $key => $action ) {
		if ( isset( $action['id'] ) && $action['id'] === 'message' ) {
			if ( isset( $action['meta']['action_message_message'] ) ) {
				$message = $action['meta']['action_message_message'];

				if ( $is_weekend ) {
					$actions[ $key ]['meta']['action_message_message'] = frl_get_translation( WSFORM_WEEKEND_MESSAGE, $lang );
				} else {
					$actions[ $key ]['meta']['action_message_message'] = frl_get_translation( $message, $lang );
				}
			}
		} elseif ( isset( $action['id'] ) && $action['id'] === 'email' && isset( $action['meta'] ) && is_array( $action['meta'] ) ) {
			$actions[ $key ]['meta'] = frl_wsf_translate_email_meta( $action['meta'], $lang );
		}
	}

	return $actions;
}

/**
 * Translate a WS Form email action's subject and HTML body.
 *
 * Only text inside {{...}} delimiters in the body editors is translated, leaving
 * HTML markup and WS Form #variables (e.g. #email_submission, #field_225)
 * byte-for-byte intact. The plain-textarea body is deliberately untouched: it is
 * submission data, matching WS Form's own translatable email meta keys.
 *
 * @param array  $meta Action meta array.
 * @param string $lang Target language.
 * @return array Translated meta.
 */
function frl_wsf_translate_email_meta( array $meta, string $lang ): array {
	if ( isset( $meta['action_email_subject'] ) && is_string( $meta['action_email_subject'] ) ) {
		$meta['action_email_subject'] = frl_get_translation( $meta['action_email_subject'], $lang );
	}

	foreach ( array( 'action_email_message_html_editor', 'action_email_message_text_editor' ) as $body_key ) {
		if ( ! empty( $meta[ $body_key ] ) && is_string( $meta[ $body_key ] ) ) {
			$meta[ $body_key ] = frl_wsf_translate_html_tokens( $meta[ $body_key ], $lang );
		}
	}

	return $meta;
}

/**
 * Resolve {{text}} and ##permalink## tokens in an email body, preserving all other content.
 *
 * Mirrors the block-token engine: only delimited content is translated; HTML tags,
 * inline CSS and WS Form #variables are untouched. {{...}} resolves to translated
 * text (excluded tokens keep their delimiters); ##slug## resolves to the permalink in
 * the target language, looking the slug up in the SOURCE language so the result never
 * depends on the request/Polylang-default language. The resolved body is cached
 * (language- and translation-version-scoped); per-token translation is itself cached
 * by Frl_Translation_Service.
 *
 * @param string $content Body containing {{...}} and/or ##slug## tokens.
 * @param string $lang    Target language.
 * @return string Body with tokens resolved.
 */
function frl_wsf_translate_html_tokens( string $content, string $lang ): string {
	$text = FRL_TRANSLATOR_DELIMITER_TEXT;
	$link = FRL_TRANSLATOR_DELIMITER_LINK;

	$has_text = str_contains( $content, $text['start'] );
	$has_link = str_contains( $content, $link['start'] );

	if ( $content === '' || ( ! $has_text && ! $has_link ) ) {
		return $content;
	}

	$text_pattern = '/' . preg_quote( $text['start'], '/' ) . '(.*?)' . preg_quote( $text['end'], '/' ) . '/s';
	$link_pattern = '/' . preg_quote( $link['start'], '/' ) . '(.*?)' . preg_quote( $link['end'], '/' ) . '/s';
	// Combined alternation (group 1 = {{text}}, group 2 = ##link##) — one pass, so a
	// translation containing ## cannot be re-interpreted as a link token.
	$combined_pattern = preg_quote( $text['start'], '/' ) . '(.*?)' . preg_quote( $text['end'], '/' ) . '|' . preg_quote( $link['start'], '/' ) . '(.*?)' . preg_quote( $link['end'], '/' );

	// Translator disabled: strip {{text}} to its inner text and neutralise ##slug## (Safe-Mode parity).
	if ( ! frl_translator_is_enabled() ) {
		$stripped = preg_replace_callback(
			'/' . $combined_pattern . '/s',
			function ( $matched ) {
				return ( isset( $matched[1] ) && $matched[1] !== '' ) ? trim( $matched[1] ) : '#';
			},
			$content
		);
		// preg_replace_callback returns null on PCRE failure — never blank the body.
		return $stripped ?? $content;
	}

	$cache_key = 'wsf_email_tokens_' . md5( $content ) . '_' . frl_get_translation_version();

	$resolved = frl_cache_remember(
		'translations',
		$cache_key,
		function () use ( $content, $combined_pattern, $link_pattern, $lang ) {
			// Resolve ##slug## → translated permalink, looked up in the source language.
			$urls = array();
			if ( preg_match_all( $link_pattern, $content, $matches ) ) {
				$slugs = array_values( array_unique( array_filter( array_map( 'trim', $matches[1] ), 'strlen' ) ) );
				if ( ! empty( $slugs ) ) {
					$urls = frl_get_translation_batch_permalinks( $slugs, $lang, FRL_TRANSLATOR_SOURCE_LANG );
				}
			}

			return preg_replace_callback(
				'/' . $combined_pattern . '/s',
				function ( $matched ) use ( $urls, $lang ) {
					// {{text}} token (group 1).
					if ( isset( $matched[1] ) && $matched[1] !== '' ) {
						$token = trim( $matched[1] );
						// Excluded tokens keep their delimiters, matching the block engine.
						if ( frl_is_token_match( $token ) ) {
							return $matched[0];
						}
						return frl_get_translation( $token, $lang );
					}
					// ##slug## token (group 2).
					$slug = isset( $matched[2] ) ? trim( $matched[2] ) : '';
					return $slug === '' ? $matched[0] : ( $urls[ $slug ] ?? '#' );
				},
				$content
			);
		},
		DAY_IN_SECONDS,
		$lang
	);

	// Fall back to the original body if PCRE failed (null), never emit an empty email.
	return is_string( $resolved ) ? $resolved : $content;
}

/**
 * Provides the configuration array for the WS Form dashboard widget.
 * Hooked to the 'frl_add_dashboard_widgets' filter.
 *
 * @param array $widgets Existing dashboard widget configurations.
 * @return array Modified $widgets array with WS Form widget config added.
 */
function frl_wsf_add_dashboard_widget( $widgets ) {
	$entries = defined( 'WSFORM_STATS_FORM_IDS' ) ? WSFORM_STATS_FORM_IDS : array();
	// @phpstan-ignore function.alreadyNarrowedType
	if ( ! is_array( $entries ) ) {
		$entries = array( $entries );
	}

	$show_combined = in_array( 'all', $entries, true );
	$form_ids      = array_filter( $entries, 'is_int' );

	foreach ( $form_ids as $fid ) {
		$widgets[ 'wsform_' . $fid ] = array(
			'title'              => '#' . $fid . ' Form Submissions (last 7 days)',
			'cap'                => 'edit_posts',
			'render_callback'    => function () use ( $fid ) {
				return frl_wsf_render_dashboard_widget( $fid );
			},
			'enabled_option_key' => 'wsform_dash_widget',
			'refresh_button'     => true,
		);
	}

	if ( $show_combined ) {
		$widgets['wsform_combined'] = array(
			'title'              => 'All Forms Submissions (last 7 days)',
			'cap'                => 'edit_posts',
			'render_callback'    => 'frl_wsf_render_combined_dashboard_widget',
			'enabled_option_key' => 'wsform_dash_widget',
			'refresh_button'     => true,
		);
	}

	return $widgets;
}

/**
 * Initialize WS Form statistics functionality
 *
 * This function checks if WS Form statistics are enabled and
 * initializes them only when needed by:
 * 1. Loading dependencies
 * 2. Registering widgets on dashboard
 * 3. Setting up plugin tabs when applicable
 */
function frl_wsf_init_stats() {
	// Only run in dashboard if stats are enabled
	if ( ! frl_is_admin_page( 'index.php' ) ) {
		return;
	}

	// First, load stats functionality
	require_once __DIR__ . '/stats/wsform-submissions.php';
	require_once __DIR__ . '/stats/wsform-widget.php';

	// Use the central filter to add widget configuration
	add_filter(
		'frl_add_dashboard_widgets',
		'frl_wsf_add_dashboard_widget',
		10,
		1
	);
}
