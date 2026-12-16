<?php
/**
 * HowTo Schema
 *
 * @package Fralenuvole
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$cfg = function_exists( 'frl_schema_get_env_config' ) ? frl_schema_get_env_config( 'howto' ) : array();

$def = array(
	'_if'       => 'schema_howto',
	'_requires' => 'name',
	'@type'     => 'HowTo',
	'about'     => '{{post_title}}',
);

foreach ( array( 'name', 'description', 'totalTime', 'estimatedCost' ) as $prop ) {
	if ( ! empty( $cfg[ $prop ] ) && is_string( $cfg[ $prop ] ) ) {
		$def[ $prop ] = '@field:' . $cfg[ $prop ];
	}
}

if ( ! empty( $cfg['repeater'] ) && is_string( $cfg['repeater'] ) ) {
	$step = array(
		'@type'    => 'HowToStep',
		'repeater' => $cfg['repeater'],
		'position' => '{{index}}',
	);
	if ( ! empty( $cfg['step_name'] ) && is_string( $cfg['step_name'] ) ) {
		$step['name'] = '@field:' . $cfg['step_name'];
	}
	if ( ! empty( $cfg['step_text'] ) && is_string( $cfg['step_text'] ) ) {
		$step['text'] = '@field:' . $cfg['step_text'];
	}
	$def['step'] = $step;
}

return $def;
