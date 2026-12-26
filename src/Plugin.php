<?php
/**
 * Plugin entry point.
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		Privacy::register();
		Rest\Routes::register();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'slow-plugin-finder', Cli\Command::class );
		}
		if ( is_admin() ) {
			Admin\ReportScreen::register();
			Diagnostics::register();
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfslow_loaded' );
	}
}
