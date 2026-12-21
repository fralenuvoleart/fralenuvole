<?php
/**
 * Invariant: Featured-image preload resolves .avif -> .webp -> original per
 * size/file instead of locking one extension from the full-size file and
 * dropping intermediate sizes that lack that extension.
 *
 * @package Fralenuvole
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/wp-stub.php';

if ( ! defined( 'FRL_PRELOAD_IMAGE_EXT_CANDIDATES' ) ) {
	define( 'FRL_PRELOAD_IMAGE_EXT_CANDIDATES', array( '.avif', '.webp' ) );
}

if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( string $value ): string {
		return rtrim( $value, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'wp_get_attachment_metadata' ) ) {
	function wp_get_attachment_metadata( int $attachment_id ) {
		return $GLOBALS['frl_test']['attachment_metadata'][ $attachment_id ] ?? false;
	}
}

if ( ! function_exists( 'get_attached_file' ) ) {
	function get_attached_file( int $attachment_id ) {
		return $GLOBALS['frl_test']['attached_file'][ $attachment_id ] ?? false;
	}
}

if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir(): array {
		return $GLOBALS['frl_test']['upload_dir'];
	}
}

if ( ! function_exists( 'wp_get_attachment_image_src' ) ) {
	function wp_get_attachment_image_src( int $attachment_id, string $size = 'thumbnail' ) {
		return $GLOBALS['frl_test']['attachment_image_src'][ $attachment_id ][ $size ] ?? false;
	}
}

if ( ! function_exists( 'wp_get_attachment_url' ) ) {
	function wp_get_attachment_url( int $attachment_id ) {
		return $GLOBALS['frl_test']['attachment_url'][ $attachment_id ] ?? false;
	}
}

require_once FRL_TEST_PLUGIN_DIR . 'public/performance.php';

$tmp_root = sys_get_temp_dir() . '/frl-preload-test-' . getmypid() . '-' . mt_rand( 1000, 9999 );
$sub_dir  = $tmp_root . '/2026/12';
mkdir( $sub_dir, 0777, true );

$base_url = 'https://example.test/wp-content/uploads';

$GLOBALS['frl_test']['upload_dir'] = array(
	'basedir' => $tmp_root,
	'baseurl' => $base_url,
);

try {
	// 1. Mixed formats across sizes: full=.avif, 1536x=.webp, 768x & 420x=.jpg only.
	$mixed_files = array(
		'mixed.jpg',
		'mixed.jpg.avif',
		'mixed-1536x.jpg',
		'mixed-1536x.jpg.webp',
		'mixed-768x.jpg',
		'mixed-420x.jpg',
	);
	foreach ( $mixed_files as $filename ) {
		file_put_contents( $sub_dir . '/' . $filename, 'x' );
	}

	$GLOBALS['frl_test']['attachment_metadata'][101]  = array(
		'file'  => '2026/12/mixed.jpg',
		'width' => 1920,
		'sizes' => array(
			'1536x1536'    => array(
				'file'  => 'mixed-1536x.jpg',
				'width' => 1536,
			),
			'medium_large' => array(
				'file'  => 'mixed-768x.jpg',
				'width' => 768,
			),
			'medium'       => array(
				'file'  => 'mixed-420x.jpg',
				'width' => 420,
			),
		),
	);
	$GLOBALS['frl_test']['attached_file'][101]        = $sub_dir . '/mixed.jpg';
	$GLOBALS['frl_test']['attachment_url'][101]       = $base_url . '/2026/12/mixed.jpg';
	$GLOBALS['frl_test']['attachment_image_src'][101] = array(
		'full'      => array( $base_url . '/2026/12/mixed.jpg', 1920, 1080 ),
		'1536x1536' => array( $base_url . '/2026/12/mixed-1536x.jpg', 1536, 864 ),
		'medium'    => array( $base_url . '/2026/12/mixed-420x.jpg', 420, 236 ),
	);

	$srcset_mixed = frl_build_featured_image_srcset( 101, $tmp_root, $base_url );
	frl_test_same(
		"{$base_url}/2026/12/mixed-420x.jpg 420w, {$base_url}/2026/12/mixed-768x.jpg 768w, {$base_url}/2026/12/mixed-1536x.jpg.webp 1536w, {$base_url}/2026/12/mixed.jpg.avif 1920w",
		$srcset_mixed,
		'Mixed formats resolve per-size (.avif -> .webp -> original) without dropping any width'
	);

	// 2. Real-world EWWW pattern: full & 1536x have .webp; 420x/768x/1024x have .jpg only.
	$ewww_files = array(
		'ewww.jpg',
		'ewww.jpg.webp',
		'ewww-1536x.jpg',
		'ewww-1536x.jpg.webp',
		'ewww-1024x.jpg',
		'ewww-768x.jpg',
		'ewww-420x.jpg',
	);
	foreach ( $ewww_files as $filename ) {
		file_put_contents( $sub_dir . '/' . $filename, 'x' );
	}

	$GLOBALS['frl_test']['attachment_metadata'][102] = array(
		'file'  => '2026/12/ewww.jpg',
		'width' => 1920,
		'sizes' => array(
			'1536x1536'    => array(
				'file'  => 'ewww-1536x.jpg',
				'width' => 1536,
			),
			'large'        => array(
				'file'  => 'ewww-1024x.jpg',
				'width' => 1024,
			),
			'medium_large' => array(
				'file'  => 'ewww-768x.jpg',
				'width' => 768,
			),
			'medium'       => array(
				'file'  => 'ewww-420x.jpg',
				'width' => 420,
			),
		),
	);

	$srcset_ewww = frl_build_featured_image_srcset( 102, $tmp_root, $base_url );
	frl_test_same(
		"{$base_url}/2026/12/ewww-420x.jpg 420w, {$base_url}/2026/12/ewww-768x.jpg 768w, {$base_url}/2026/12/ewww-1024x.jpg 1024w, {$base_url}/2026/12/ewww-1536x.jpg.webp 1536w, {$base_url}/2026/12/ewww.jpg.webp 1920w",
		$srcset_ewww,
		'EWWW pattern keeps 420w/768w/1024w .jpg alongside 1536w/1920w .webp'
	);

	// 3. No next-gen variants at all: all widths emit original .jpg.
	file_put_contents( $sub_dir . '/plain.jpg', 'x' );
	file_put_contents( $sub_dir . '/plain-768x.jpg', 'x' );

	$GLOBALS['frl_test']['attachment_metadata'][103] = array(
		'file'  => '2026/12/plain.jpg',
		'width' => 1920,
		'sizes' => array(
			'medium_large' => array(
				'file'  => 'plain-768x.jpg',
				'width' => 768,
			),
		),
	);

	$srcset_plain = frl_build_featured_image_srcset( 103, $tmp_root, $base_url );
	frl_test_same(
		"{$base_url}/2026/12/plain-768x.jpg 768w, {$base_url}/2026/12/plain.jpg 1920w",
		$srcset_plain,
		'Attachment with no next-gen variants emits original .jpg for all sizes'
	);

	// 4. Single-href preload resolves per-size independently.
	frl_test_same(
		array( 'href' => "{$base_url}/2026/12/mixed-1536x.jpg.webp" ),
		frl_build_single_featured_image_preload( 101, '1536x1536' ),
		'Single preload for 1536x1536 uses .webp even when full has .avif'
	);
	frl_test_same(
		array( 'href' => "{$base_url}/2026/12/mixed-420x.jpg" ),
		frl_build_single_featured_image_preload( 101, 'medium' ),
		'Single preload for medium falls back to original .jpg when next-gen variants are missing'
	);
	frl_test_same(
		array( 'href' => "{$base_url}/2026/12/mixed.jpg.avif" ),
		frl_build_single_featured_image_preload( 101, 'full' ),
		'Single preload for full uses .avif when available'
	);
} finally {
	array_map( 'unlink', glob( $sub_dir . '/*' ) ?: array() );
	@rmdir( $sub_dir );
	@rmdir( $tmp_root . '/2026' );
	@rmdir( $tmp_root );
}

frl_test_done();
