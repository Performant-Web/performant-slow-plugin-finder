<?php
/**
 * Plugin Name: Lab Caller
 * Description: Test-only fixture: calls lab_helper_query() once on template_redirect.
 * Version: 1.0.0
 *
 * @package Performant\SlowPluginFinder
 */

add_action(
	'template_redirect',
	static function () {
		if ( function_exists( 'lab_helper_query' ) ) {
			lab_helper_query();
		}
	}
);
