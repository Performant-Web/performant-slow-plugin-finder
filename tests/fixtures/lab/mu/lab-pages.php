<?php
/**
 * Test-only must-use file: two lab pages, /lab-redirect/ and /lab-fatal/.
 *
 * @package Performant\SlowPluginFinder
 */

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
