<?php
/**
 * Uninstall: removes what the plugin stored, unless the owner keeps data (SPEC §14, src/Lifecycle.php).
 *
 * @package Performant\SlowPluginFinder
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\SlowPluginFinder\Autoloader::register( __DIR__ . '/src' );
Performant\SlowPluginFinder\Lifecycle::uninstall();
