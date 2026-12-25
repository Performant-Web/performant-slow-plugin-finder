<?php
/**
 * Records the gap before each plugin_loaded: the time spent including each plugin's main file (SPEC §9 #4, F2, F3, F6).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Capture;

/**
 * Measures the include of the main file, not the plugin's hooks. Absolute paths stay in memory (SPEC §13).
 */
final class LoadTimer {

	/**
	 * Timed files in load order.
	 *
	 * @var array<int, array{file: string, ms: float}>
	 */
	private static $timed = array();

	/**
	 * The previous mark, from hrtime( true ).
	 *
	 * @var int
	 */
	private static $last = 0;

	/**
	 * Register the callbacks. Called from Session::start(), so nothing is added on an idle request (F8).
	 *
	 * @return void
	 */
	public static function register(): void {
		self::$timed = array();
		self::$last  = Session::started_at();
		add_action( 'plugin_loaded', array( self::class, 'on_loaded' ), 0 );
		add_action( 'network_plugin_loaded', array( self::class, 'on_loaded' ), 0 );
		add_action( 'mu_plugin_loaded', array( self::class, 'on_loaded' ), 0 );
		// Before AutoloadReader (PHP_INT_MAX - 2) and Session::finish() (PHP_INT_MAX).
		add_action( 'shutdown', array( self::class, 'finish' ), PHP_INT_MAX - 3 );
	}

	/**
	 * Remove the callbacks (Session::reset()).
	 *
	 * @return void
	 */
	public static function unregister(): void {
		remove_action( 'plugin_loaded', array( self::class, 'on_loaded' ), 0 );
		remove_action( 'network_plugin_loaded', array( self::class, 'on_loaded' ), 0 );
		remove_action( 'mu_plugin_loaded', array( self::class, 'on_loaded' ), 0 );
		remove_action( 'shutdown', array( self::class, 'finish' ), PHP_INT_MAX - 3 );
		self::$timed = array();
		self::$last  = 0;
	}

	/**
	 * Hook callback: take the time now.
	 *
	 * @param mixed $file The plugin file WordPress passes.
	 * @return void
	 */
	public static function on_loaded( $file ): void {
		if ( Session::is_active() && is_string( $file ) ) {
			self::mark( $file, (int) hrtime( true ) );
		}
	}

	/**
	 * Record the gap since the previous mark against this file.
	 *
	 * @param string $file   Plugin file.
	 * @param int    $now_ns Time in nanoseconds (hrtime).
	 * @return void
	 */
	public static function mark( string $file, int $now_ns ): void {
		self::$timed[] = array(
			'file' => $file,
			'ms'   => round( max( 0, $now_ns - self::$last ) / 1000000, 3 ),
		);
		self::$last    = $now_ns;
	}

	/**
	 * Hand the timings, and the files that loaded before we started, to the session.
	 *
	 * @return void
	 */
	public static function finish(): void {
		$expected = array_merge(
			wp_get_mu_plugins(),
			is_multisite() ? wp_get_active_network_plugins() : array(),
			wp_get_active_and_valid_plugins()
		);
		Session::add(
			'load',
			array(
				'timed'        => self::$timed,
				'not_measured' => self::not_measured( $expected ),
			)
		);
	}

	/**
	 * Expected files with no recorded gap: they loaded before the session started (F6).
	 *
	 * @param string[] $expected Files that should have loaded.
	 * @return string[]
	 */
	public static function not_measured( array $expected ): array {
		$seen = array_column( self::$timed, 'file' );
		return array_values( array_unique( array_diff( $expected, $seen ) ) );
	}
}
