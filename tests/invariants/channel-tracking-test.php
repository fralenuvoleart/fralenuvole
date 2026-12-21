<?php
/**
 * Invariant: live page language (EN/RU/AR/ZH) is exposed unconditionally in
 * frlChannelTrackingConfig, substituted into PBS CTA templates (client JS and
 * server-side email directives), populated into hidden channel_language fields
 * directly from CONFIG without touching cookies, and cleared by WS Form channel
 * validation filtering.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/wp-stub.php';

if ( ! defined( 'FRL_DIR_PATH' ) ) {
	define( 'FRL_DIR_PATH', FRL_TEST_PLUGIN_DIR );
}

$GLOBALS['frl_test_localized'] = array();
$GLOBALS['frl_test_enqueued']  = array();

if ( ! function_exists( 'frl_is_already_running' ) ) {
	function frl_is_already_running( $func_name ) {
		static $seen = array();
		if ( isset( $seen[ $func_name ] ) ) {
			return true;
		}
		$seen[ $func_name ] = true;
		return false;
	}
}

if ( ! function_exists( 'frl_enqueue_scripts' ) ) {
	function frl_enqueue_scripts( $scripts, $group = '', $deps = array() ) {
		$GLOBALS['frl_test_enqueued'][] = $scripts;
	}
}

if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( $handle, $object_name, $l10n ) {
		$GLOBALS['frl_test_localized'][ $object_name ] = $l10n;
		return true;
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'frl_environment_get_config' ) ) {
	function frl_environment_get_config() {
		return array( 'prefix' => 'pbs' );
	}
}

if ( ! function_exists( 'frl_get_translation' ) ) {
	function frl_get_translation( string $str, ?string $lang = null ): string {
		return $str;
	}
}

if ( ! function_exists( 'frl_wsf_get_all_webhook_configs' ) ) {
	function frl_wsf_get_all_webhook_configs(): array {
		return array(
			array(
				'form_id'    => 12,
				'url'        => 'https://webhooks.example.test/wsf',
				'fields_map' => array(
					'Email'            => 'field_226',
					'Reference ID'     => 'field_232',
					'Language'         => 'field_235',
					'Channel Source'   => 'field_240',
					'Channel Language' => 'field_250',
				),
			),
		);
	}
}

require_once FRL_TEST_PLUGIN_DIR . 'config/config-channel-tracking.php';
require_once FRL_TEST_PLUGIN_DIR . 'config/config-message-templates.php';
require_once FRL_TEST_PLUGIN_DIR . 'public/channel-tracking.php';
require_once FRL_TEST_PLUGIN_DIR . 'modules/wsform/email-directives.php';
require_once FRL_TEST_PLUGIN_DIR . 'modules/wsform/webhooks-wsform.php';

// 1. Config separation: language is a live-only key, never a cookie attribution key.
frl_test_ok( ! in_array( 'language', CT_ATTR_KEYS, true ), 'CT_ATTR_KEYS excludes language (never stored in cookies)' );
frl_test_ok( in_array( 'language', CT_LIVE_KEYS, true ), 'CT_LIVE_KEYS includes language' );

// 2. PBS CTA templates carry PIN-{language}-{reference_id}-PBS.
$pbs_by_id = array();
foreach ( FRL_CTA_TEMPLATES['pbs'] as $tpl ) {
	$pbs_by_id[ $tpl['action_id'] ] = $tpl;
}
foreach ( array( 'whatsapp', 'telegram', 'email' ) as $action_id ) {
	frl_test_ok( isset( $pbs_by_id[ $action_id ] ), "PBS template exists for {$action_id}" );
	frl_test_ok(
		str_contains( $pbs_by_id[ $action_id ]['template'], 'PIN-{language}-{reference_id}-PBS' ),
		"PBS {$action_id} template contains PIN-{language}-{reference_id}-PBS"
	);
}

// 3. Localized config always exposes live language and liveKeys, even with webhooks disabled.
$GLOBALS['frl_test']['language'] = 'ru';
add_filter(
	'frl_channel_tracking_cta_actions',
	function () {
		return array(
			array(
				'action_id'    => 'whatsapp',
				'url'          => 'https://wa.me/995599654454?text={template}',
				'template'     => 'Support number: PIN-{language}-{reference_id}-PBS',
				'send_webhook' => false,
			),
		);
	}
);
frl_channel_tracking_enqueue();

$cfg = $GLOBALS['frl_test_localized']['frlChannelTrackingConfig'] ?? array();
frl_test_same( 'RU', $cfg['language'] ?? null, 'language localized even when CTA webhook is disabled' );
frl_test_same( array( 'language' ), $cfg['liveKeys'] ?? null, 'liveKeys localized to channel tracking config' );
frl_test_ok( ! in_array( 'language', $cfg['keys'] ?? array(), true ), 'localized cookie keys omit language' );
frl_test_ok( ! isset( $cfg['ajaxUrl'] ), 'ajaxUrl omitted when no CTA action has webhook enabled' );

// 4. Server-side email CTA builder substitutes {language} and {reference_id} across EN/RU/AR/ZH.
$submit = (object) array(
	'form_id' => 12,
	'meta'    => array(
		'post_id'   => 101,
		'field_232' => array( 'value' => 'ABCD1234' ),
	),
);
foreach ( array( 'en', 'ru', 'ar', 'zh' ) as $lang ) {
	$GLOBALS['frl_test']['language'] = $lang;
	$expected_pin                    = 'PIN-' . strtoupper( $lang ) . '-ABCD1234-PBS';

	foreach ( array( 'whatsapp', 'telegram', 'email' ) as $action_id ) {
		$built   = frl_wsf_build_cta_url( $action_id, $submit );
		$decoded = rawurldecode( $built );
		frl_test_ok( str_contains( $decoded, $expected_pin ), "email CTA {$action_id} ({$lang}) contains {$expected_pin}" );
		frl_test_ok( ! str_contains( $decoded, '{language}' ), "email CTA {$action_id} ({$lang}) has no leftover {language}" );
		frl_test_ok( ! str_contains( $decoded, '{reference_id}' ), "email CTA {$action_id} ({$lang}) has no leftover {reference_id}" );
	}
}

// 5. WS Form channel tracking error filter clears Language, Channel Language, and Channel Source, keeps Email.
$errors   = array(
	array( 'field_id' => 226 ), // Email (must remain).
	array( 'field_id' => 235 ), // Language (real WS Form map key — cleared).
	array( 'field_id' => 240 ), // Channel Source (cookie key — cleared).
	array( 'field_id' => 250 ), // Channel Language (live key — cleared).
);
$filtered = frl_wsf_clear_channel_tracking_errors( $errors, 'submit', $submit );
frl_test_same( array( array( 'field_id' => 226 ) ), $filtered, 'Language, Channel Language, and Channel Source errors cleared, Email kept' );

// 6. Execute real JS files in Node (when available) to verify client-side behavior end-to-end.
$node_bin = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
if ( '' !== $node_bin ) {
	$js_runner = <<<'JS'
const fs = require('fs');
const vm = require('vm');

const trackingSrc = fs.readFileSync(process.argv[2], 'utf8');
const ctaSrc = fs.readFileSync(process.argv[3], 'utf8');

function makeElement(attrs) {
	const store = Object.assign({}, attrs);
	const listeners = {};
	return {
		value: store.value || '',
		attributes: store,
		getAttribute(k) { return Object.prototype.hasOwnProperty.call(store, k) ? store[k] : null; },
		setAttribute(k, v) { store[k] = String(v); },
		hasAttribute(k) { return Object.prototype.hasOwnProperty.call(store, k); },
		addEventListener(ev, fn) { (listeners[ev] = listeners[ev] || []).push(fn); },
		dispatchEvent() { return true; },
		click() {
			(listeners.click || []).forEach(fn => fn({ preventDefault() {} }));
		}
	};
}

function runPage(lang, initialCookies, failFetch, storedQueue, opts) {
	opts = opts || {};
	const cookies = Object.assign({}, initialCookies);
	const cookiesWritten = [];
	const openedUrls = [];
	const fetchCalls = [];
	const localStorageMap = {};
	if (storedQueue) localStorageMap.frl_cta_queue = JSON.stringify(storedQueue);

	const langInput = makeElement({ 'data-name': 'channel_language', value: lang === '' ? 'SERVER_DEFAULT' : '' });
	const refInput = makeElement({ 'data-name': 'channel_reference_id', value: 'FALLBK88' });
	const sourceInput = makeElement({ 'data-name': 'channel_source', value: '' });
	const waBtn = makeElement({ 'data-action': 'whatsapp' });
	const tgBtn = makeElement({ 'data-action': 'telegram' });

	const doc = {
		readyState: 'complete',
		referrer: '',
		body: {},
		get cookie() {
			if (opts.blockCookies) return '';
			return Object.keys(cookies).map(k => k + '=' + encodeURIComponent(cookies[k])).join('; ');
		},
		set cookie(str) {
			if (opts.blockCookies) return;
			const pair = str.split(';')[0];
			const eq = pair.indexOf('=');
			const k = pair.slice(0, eq).trim();
			const v = decodeURIComponent(pair.slice(eq + 1));
			cookies[k] = v;
			cookiesWritten.push(k);
		},
		querySelectorAll(sel) {
			if (sel === '[data-name="channel_language"]') return [langInput];
			if (sel === '[data-name="channel_reference_id"]') return [refInput];
			if (sel === '[data-name="channel_source"]') return [sourceInput];
			if (sel === '[data-action="whatsapp"]') return [waBtn];
			if (sel === '[data-action="telegram"]') return [tgBtn];
			return [];
		},
		querySelector() { return null; },
		addEventListener() {}
	};

	class FakeFormData {
		constructor() { this.entries = {}; }
		append(k, v) { this.entries[k] = String(v); }
	}

	const win = {
		location: { href: 'https://pbservices.ge/' + (lang === 'EN' ? '' : lang.toLowerCase() + '/'), hostname: 'pbservices.ge', search: '' },
		open(url) { openedUrls.push(url); },
		fetch(url, opts) {
			fetchCalls.push({ url, data: opts.body.entries });
			return failFetch ? Promise.reject(new Error('offline')) : Promise.resolve({ ok: true });
		},
		frlChannelTrackingConfig: {
			cookiePrefix: '_channel_',
			fieldPrefix: 'channel_',
			cookieDays: 90,
			cookiePath: '/',
			cookieDomain: null,
			keys: ['source', 'medium', 'campaign', 'term', 'content', 'gclid', 'fbclid', 'landing', 'reference_id'],
			liveKeys: ['language'],
			language: lang,
			referenceIdLength: opts.omitRefLen ? undefined : '8',
			ajaxUrl: 'https://pbservices.ge/wp-admin/admin-ajax.php',
			ctaActions: [
				{
					action_id: 'whatsapp',
					url: 'https://wa.me/995599654454?text={template}',
					template: 'Support number: PIN-{language}-{reference_id}-PBS (please do not delete)',
					hasWebhook: true
				},
				{
					action_id: 'telegram',
					url: 'https://t.me/pbservicesGeorgia?text={template}',
					template: 'Support number: PIN-{language}-{reference_id}-PBS (please do not delete)',
					hasWebhook: true
				}
			]
		}
	};

	const sandbox = {
		window: win,
		document: doc,
		FormData: FakeFormData,
		Event: function(name) { this.type = name; },
		URLSearchParams,
		URL,
		fetch: win.fetch,
		localStorage: {
			getItem: k => (Object.prototype.hasOwnProperty.call(localStorageMap, k) ? localStorageMap[k] : null),
			setItem: (k, v) => { localStorageMap[k] = String(v); },
			removeItem: k => { delete localStorageMap[k]; }
		},
		setTimeout: () => 0,
		clearTimeout: () => {},
		navigator: { sendBeacon() {} }
	};

	vm.runInNewContext(trackingSrc, sandbox);
	vm.runInNewContext(ctaSrc, sandbox);

	return { cookies, cookiesWritten, langInput, refInput, sourceInput, waBtn, tgBtn, openedUrls, fetchCalls, localStorageMap };
}

// Fresh visitor with omitted referenceIdLength still generates an 8-char reference_id and populates channel_reference_id.
const fresh = runPage('EN', {}, false, null, { omitRefLen: true });
if (!/^[A-Z0-9]{8}$/.test(fresh.cookies._channel_reference_id || '')) {
	throw new Error('Expected 8-char generated reference_id, got ' + fresh.cookies._channel_reference_id);
}
if (fresh.refInput.value !== fresh.cookies._channel_reference_id) {
	throw new Error('channel_reference_id did not match generated cookie');
}

// Blocked cookies must preserve form-generated 8-char fallback reference_id instead of blanking it.
const blocked = runPage('EN', {}, false, null, { blockCookies: true });
if (blocked.refInput.value !== 'FALLBK88') {
	throw new Error('Blocked cookies overwrote fallback channel_reference_id: ' + blocked.refInput.value);
}

// Stale _channel_language cookie must NEVER override live page language, and language must NEVER be written to cookies.
const sharedCookies = { _channel_reference_id: 'REF99887', _channel_language: 'STALE' };
for (const lang of ['EN', 'RU', 'AR', 'ZH']) {
	const res = runPage(lang, sharedCookies, false, null);
	if (res.cookiesWritten.includes('_channel_language')) {
		throw new Error('Wrote _channel_language cookie on ' + lang);
	}
	if (res.langInput.value !== lang) {
		throw new Error('Expected channel_language=' + lang + ', got ' + res.langInput.value);
	}
	const expectedPin = 'PIN-' + lang + '-REF99887-PBS';
	const waDecoded = decodeURIComponent(res.waBtn.getAttribute('data-cta-url') || '');
	const tgDecoded = decodeURIComponent(res.tgBtn.getAttribute('data-cta-url') || '');
	if (!waDecoded.includes(expectedPin)) throw new Error('WA URL missing ' + expectedPin + ': ' + waDecoded);
	if (!tgDecoded.includes(expectedPin)) throw new Error('TG URL missing ' + expectedPin + ': ' + tgDecoded);

	res.waBtn.click();
	if (!res.fetchCalls.length || res.fetchCalls[0].data.language !== lang) {
		throw new Error('Webhook payload language mismatch on ' + lang);
	}
}

// Empty CONFIG.language must not blank out an existing server-rendered field value.
const emptyRes = runPage('', { _channel_reference_id: 'REF99887' }, false, null);
if (emptyRes.langInput.value !== 'SERVER_DEFAULT') {
	throw new Error('Empty CONFIG.language overwrote server-rendered value: ' + emptyRes.langInput.value);
}

// Queued retry preserves original click language (RU) even when retried on an EN page.
const failed = runPage('RU', { _channel_reference_id: 'REF99887' }, true, null);
failed.waBtn.click();
setImmediate(() => {
	const queued = JSON.parse(failed.localStorageMap.frl_cta_queue || '[]');
	if (!queued.length || queued[0].language !== 'RU') {
		console.error('Queued webhook did not preserve RU language:', queued);
		process.exit(1);
	}
	const retried = runPage('EN', { _channel_reference_id: 'REF99887' }, false, queued);
	if (!retried.fetchCalls.length || retried.fetchCalls[0].data.language !== 'RU') {
		console.error('Retried webhook did not send preserved RU language:', retried.fetchCalls);
		process.exit(1);
	}
	console.log('JS_OK');
});
JS;

	$tmp_js = tempnam( sys_get_temp_dir(), 'frl_ct_lang_' );
	file_put_contents( $tmp_js, $js_runner );
	$cmd    = escapeshellarg( $node_bin ) . ' ' . escapeshellarg( $tmp_js ) . ' ' .
		escapeshellarg( FRL_TEST_PLUGIN_DIR . 'assets/js/public-channel-tracking.js' ) . ' ' .
		escapeshellarg( FRL_TEST_PLUGIN_DIR . 'assets/js/public-cta-actions.js' ) . ' 2>&1';
	$output = array();
	$code   = 0;
	exec( $cmd, $output, $code );
	unlink( $tmp_js );

	frl_test_same( 0, $code, 'Node JS behavioral suite exits 0: ' . implode( ' | ', $output ) );
	frl_test_ok( in_array( 'JS_OK', $output, true ), 'Node JS behavioral suite printed JS_OK' );
}

frl_test_done();
