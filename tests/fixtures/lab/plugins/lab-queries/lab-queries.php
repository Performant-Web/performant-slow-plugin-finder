<?php
/**
 * Plugin Name: Lab Queries
 * Description: Test-only fixture: runs 7 known queries, enqueues known assets, owns two autoloaded options.
 * Version: 1.0.0
 *
 * @package Performant\SlowPluginFinder
 */

require_once __DIR__ . '/lab-run.php';

// 100 and 200 bytes, autoloaded. The lab_ prefix keeps them out of Lifecycle's uninstall registry.
add_option( 'lab_queries_a', str_repeat( 'a', 100 ), '', true );
add_option( 'lab_queries_b', str_repeat( 'b', 200 ), '', true );

add_action( 'template_redirect', 'lab_queries_run' );
