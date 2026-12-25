<?php
/**
 * Plugin Name: Lab Helper
 * Description: Test-only fixture: a helper that runs 1 query, shared by other plugins.
 * Version: 1.0.0
 *
 * @package Performant\SlowPluginFinder
 */

if ( ! function_exists( 'lab_helper_query' ) ) {
	/**
	 * Runs 1 query.
	 */
	function lab_helper_query() {
		global $wpdb;
		$wpdb->query( 'SELECT 1 /* lab-helper */' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
