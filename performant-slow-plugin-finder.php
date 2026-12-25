<?php
/**
 * Plugin Name:       Performant Slow Plugin Finder
 * Description:       See which plugin adds database queries, load time, scripts, styles and autoloaded data to a page. Measured only when you ask, kept so you can compare.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-slow-plugin-finder
 *
 * @package Performant\SlowPluginFinder
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFSLOW_VERSION', '0.1.0' );
define( 'PERFSLOW_FILE', __FILE__ );
define( 'PERFSLOW_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\SlowPluginFinder\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\SlowPluginFinder\\Requirements', 'render_notice' ) );
	return;
}

// The early loader in mu-plugins (Loader\MuInstaller), when installed, already did both for a measured request.
if ( ! defined( 'PERFSLOW_EARLY_LOADER' ) ) {
	require_once __DIR__ . '/src/Autoloader.php';
	Performant\SlowPluginFinder\Autoloader::register( __DIR__ . '/src' );

	// Early, so plugins loading after ours can be measured; only a format check, no queries (the session starts only with a well-formed token).
	Performant\SlowPluginFinder\Capture\Session::maybe_start();
}

add_action( 'plugins_loaded', array( Performant\SlowPluginFinder\Plugin::class, 'boot' ) );
