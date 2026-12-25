<?php
/**
 * Test-only must-use file: three lab pages: /lab-redirect/, /lab-fatal/ and /lab-cached/.
 *
 * @package Performant\SlowPluginFinder
 */

// A page cache's drop-in answers before WordPress, and so before our plugin, loads: /lab-cached/ does the same.
$perfslow_lab_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.WP.GlobalVariablesOverride -- Only compared, never output.
if ( str_ends_with( trailingslashit( $perfslow_lab_uri ), '/lab-cached/' ) ) {
	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!DOCTYPE html><html><head><title>Cached</title></head><body>A page cache served this.</body></html>';
	exit;
}

add_action(
	'parse_request',
	static function () {
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared, never output.
		$path = trailingslashit( $path );
		if ( str_ends_with( $path, '/lab-redirect/' ) ) {
			wp_safe_redirect( home_url( '/' ), 302 );
			exit;
		}
		if ( str_ends_with( $path, '/lab-fatal/' ) ) {
			add_action(
				'template_redirect',
				static function () {
					throw new Error( 'lab fatal' );
				},
				PHP_INT_MAX
			);
		}
	}
);
