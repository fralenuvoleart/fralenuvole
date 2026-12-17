<?php
/**
 * Plugin Name: PBS RU Mirror
 * Description: Rewrites pbservices.ge URLs to the Russian CDN mirror host when triggered by the Yandex CDN origin header.
 *
 * @package PBS
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'PBS_RU_MIRROR_HEADER_SECRET' ) ) {
	define( 'PBS_RU_MIRROR_HEADER_SECRET', 'PBS-RU-Mirror-4Hs8' );
}
if ( ! defined( 'PBS_RU_MIRROR_ORIGIN_HOST' ) ) {
	define( 'PBS_RU_MIRROR_ORIGIN_HOST', 'pbservices.ge' );
}
if ( ! defined( 'PBS_RU_MIRROR_HOST' ) ) {
	define( 'PBS_RU_MIRROR_HOST', 'cdn-ru.pbservices.ge' );
}
if ( ! defined( 'PBS_RU_MIRROR_API_HOST' ) ) {
	define( 'PBS_RU_MIRROR_API_HOST', 'd5dr1phc60ald01dbddo.tmjd4m4j.apigw.yandexcloud.net' );
}
if ( ! defined( 'PBS_RU_MIRROR_TEST_MODE' ) ) {
	define( 'PBS_RU_MIRROR_TEST_MODE', true );
}

/**
 * Determine whether the current request is an authenticated RU mirror pull.
 */
function pbs_ru_mirror_is_active(): bool {
	if ( PHP_SAPI === 'cli' || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
		return false;
	}

	$header = $_SERVER['HTTP_X_RU_MIRROR'] ?? '';
	if ( ! is_string( $header ) || '' === $header ) {
		return false;
	}

	return hash_equals( PBS_RU_MIRROR_HEADER_SECRET, $header );
}

if ( ! pbs_ru_mirror_is_active() ) {
	return;
}

if ( ! defined( 'DONOTCACHEPAGE' ) ) {
	define( 'DONOTCACHEPAGE', true );
}

/**
 * Restore the real visitor IP from the authenticated mirror proxy header.
 * Rejects malformed, private, and reserved IPs.
 */
function pbs_ru_mirror_apply_client_ip(): void {
	$raw = $_SERVER['HTTP_X_RU_CLIENT_IP'] ?? '';
	if ( ! is_string( $raw ) || '' === $raw ) {
		return;
	}

	// If comma-separated, take the leftmost client IP.
	$parts     = explode( ',', $raw );
	$candidate = trim( $parts[0] );

	$valid_ip = filter_var(
		$candidate,
		FILTER_VALIDATE_IP,
		FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
	);

	if ( false === $valid_ip ) {
		return;
	}

	$_SERVER['REMOTE_ADDR']           = $valid_ip;
	$_SERVER['HTTP_CF_CONNECTING_IP'] = $valid_ip;
}

pbs_ru_mirror_apply_client_ip();

/**
 * Rewrite a single URL from the origin host to the mirror host.
 */
function pbs_ru_mirror_rewrite_url( string $url ): string {
	$origin = preg_quote( PBS_RU_MIRROR_ORIGIN_HOST, '#' );
	return (string) preg_replace(
		'#^https?://' . $origin . '(?=$|[/?\#])#i',
		'https://' . PBS_RU_MIRROR_HOST,
		$url
	);
}

/**
 * Rewrite origin URLs in final HTML while preserving SEO tags in test mode.
 */
function pbs_ru_mirror_rewrite_html( string $html ): string {
	if ( '' === $html ) {
		return $html;
	}

	// Skip non-HTML responses (JSON, XML feeds, binary downloads).
	foreach ( headers_list() as $hdr ) {
		if ( 0 === stripos( $hdr, 'Content-Type:' ) && false === stripos( $hdr, 'text/html' ) ) {
			return $html;
		}
	}

	$preserved = array();

	// In test mode, keep canonical and hreflang <link> tags pointing to the main domain.
	if ( PBS_RU_MIRROR_TEST_MODE ) {
		$html = (string) preg_replace_callback(
			'#<link\b[^>]*\b(?:rel=["\']canonical["\']|hreflang=["\'][^"\']+["\'])[^>]*>#i',
			static function ( array $matches ) use ( &$preserved ): string {
				$token               = '<!--PBS_RU_MIRROR_KEEP_' . count( $preserved ) . '-->';
				$preserved[ $token ] = $matches[0];
				return $token;
			},
			$html
		);
	}

	$origin = preg_quote( PBS_RU_MIRROR_ORIGIN_HOST, '#' );

	// 1. Route REST API and admin-ajax endpoints to the POST-capable Yandex API Gateway.
	if ( '' !== PBS_RU_MIRROR_API_HOST ) {
		$html = (string) preg_replace(
			'#https?://' . $origin . '(?=/wp-json(?:/|\?|"|\'|\s|$)|/wp-admin/admin-ajax\.php(?:\?|"|\'|\s|$))#i',
			'https://' . PBS_RU_MIRROR_API_HOST,
			$html
		);

		$html = (string) preg_replace(
			'#https?:\\\\/\\\\/' . $origin . '(?=\\\\/wp-json(?:\\\\/|\?|"|\'|\s|$)|\\\\/wp-admin\\\\/admin-ajax\.php(?:\?|"|\'|\s|$))#i',
			'https:\\/\\/' . PBS_RU_MIRROR_API_HOST,
			$html
		);
	}

	// 2. Plain URLs: https://pbservices.ge/... or http://pbservices.ge/...
	$html = (string) preg_replace(
		'#https?://' . $origin . '(?=$|[/?"\'\s\#<>,)])#i',
		'https://' . PBS_RU_MIRROR_HOST,
		$html
	);

	// 3. JSON-escaped URLs inside inline scripts: https:\/\/pbservices.ge\/...
	$html = (string) preg_replace(
		'#https?:\\\\/\\\\/' . $origin . '(?=$|[\\\\/?"\'\s\#<>,)])#i',
		'https:\\/\\/' . PBS_RU_MIRROR_HOST,
		$html
	);

	if ( ! empty( $preserved ) ) {
		$html = strtr( $html, $preserved );
	}

	return $html;
}

/**
 * Prevent Kinsta/origin caching and mark test mirror responses noindex.
 */
add_filter(
	'wp_headers',
	static function ( array $headers ): array {
		$headers['Cache-Control'] = 'no-store, private';
		$headers['X-PBS-Mirror']  = 'active';
		if ( PBS_RU_MIRROR_TEST_MODE ) {
			$headers['X-Robots-Tag'] = 'noindex, nofollow';
		}
		return $headers;
	},
	PHP_INT_MAX
);

add_action(
	'send_headers',
	static function (): void {
		if ( headers_sent() ) {
			return;
		}
		header( 'Cache-Control: no-store, private', true );
		header( 'X-PBS-Mirror: active', true );
		if ( PBS_RU_MIRROR_TEST_MODE ) {
			header( 'X-Robots-Tag: noindex, nofollow', true );
		}
	},
	PHP_INT_MAX
);

/**
 * Keep WordPress redirects on the mirror host.
 */
add_filter(
	'wp_redirect',
	static function ( string $location ): string {
		return pbs_ru_mirror_rewrite_url( $location );
	},
	PHP_INT_MAX
);

/**
 * Buffer and rewrite frontend HTML responses.
 */
add_action(
	'template_redirect',
	static function (): void {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_feed() || is_robots() ) {
			return;
		}
		ob_start( 'pbs_ru_mirror_rewrite_html' );
	},
	PHP_INT_MAX
);
