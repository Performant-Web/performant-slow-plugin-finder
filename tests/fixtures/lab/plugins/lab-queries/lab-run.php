<?php
/**
 * Test-only fixture: the work of lab-queries, in its own file so the call stack names this plugin.
 *
 * @package Performant\SlowPluginFinder
 */

/**
 * Runs exactly 7 queries and enqueues 3 scripts and 1 style.
 */
function lab_queries_run() {
	global $wpdb;
	for ( $n = 1; $n <= 7; $n++ ) {
		$wpdb->query( "SELECT 1 /* lab-queries {$n} */" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}
	wp_enqueue_script( 'lab-queries-a', plugins_url( 'lab-a.js', __FILE__ ), array(), '1.0.0', true );
	wp_enqueue_script( 'lab-queries-b', plugins_url( 'lab-b.js', __FILE__ ), array(), '1.0.0', true );
	wp_enqueue_style( 'lab-queries', plugins_url( 'lab.css', __FILE__ ), array(), '1.0.0' );
	wp_enqueue_script( 'lab-combined', content_url( 'cache/lab/combined.min.js' ), array(), '1.0.0', true );
}
