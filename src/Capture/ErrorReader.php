<?php
/**
 * Counts PHP notices, warnings and deprecations by the plugin, theme or core file that raised them (SPEC §9 #19, F12).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Capture;

use Performant\SlowPluginFinder\Attribute\PathMapper;

/**
 * Only counts. Every error goes on to the handler set before this one, or to PHP's own handling when there was none.
 * No message, file path or line is kept (SPEC §7).
 */
final class ErrorReader {

	/**
	 * Levels we are called for.
	 */
	private const LEVELS = E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_WARNING | E_USER_NOTICE | E_USER_DEPRECATED;

	/**
	 * Handler set before ours, if any.
	 *
	 * @var callable|null
	 */
	private static $previous = null;

	/**
	 * Whether our handler is the one set.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Counts by owner key, then level.
	 *
	 * @var array<string, array<string, int>>
	 */
	private static $owners = array();

	/**
	 * Path mapper, built on the first error.
	 *
	 * @var PathMapper|null
	 */
	private static $mapper = null;

	/**
	 * Set the handler. Called from Session::check() once the token is verified.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$previous   = set_error_handler( array( self::class, 'handle' ), self::LEVELS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Counting only; every error is passed on.
		self::$registered = true;
		add_action( 'shutdown', array( self::class, 'read' ), PHP_INT_MAX - 1 );
	}

	/**
	 * Restore the previous handler and forget what was seen (Session::reset()).
	 *
	 * @return void
	 */
	public static function unregister(): void {
		remove_action( 'shutdown', array( self::class, 'read' ), PHP_INT_MAX - 1 );
		if ( self::$registered ) {
			restore_error_handler();
		}
		self::$registered = false;
		self::$previous   = null;
		self::$owners     = array();
		self::$mapper     = null;
	}

	/**
	 * Count one error, then pass it on unchanged.
	 *
	 * @param int    $errno   Level.
	 * @param string $errstr  Message (not kept).
	 * @param string $errfile File that raised it.
	 * @param int    $errline Line (not kept).
	 * @return bool
	 */
	public static function handle( $errno, $errstr, $errfile = '', $errline = 0 ): bool {
		if ( ( error_reporting() & $errno ) !== 0 ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting,WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting -- Read only: skips what the site itself does not report.
			self::count( (int) $errno, (string) $errfile );
		}
		if ( null === self::$previous ) {
			return false;
		}
		return (bool) call_user_func( self::$previous, $errno, $errstr, $errfile, $errline );
	}

	/**
	 * At shutdown: hand the counts to the session.
	 *
	 * @return void
	 */
	public static function read(): void {
		Session::add( 'errors', array( 'owners' => self::$owners ) );
	}

	/**
	 * Add one error to its owner.
	 *
	 * @param int    $errno   Level.
	 * @param string $errfile File that raised it.
	 * @return void
	 */
	private static function count( int $errno, string $errfile ): void {
		self::$mapper = self::$mapper ?? new PathMapper();
		$hit          = '' === $errfile ? array(
			'kind' => 'unattributed',
			'slug' => 'unattributed',
		) : self::$mapper->map_file( $errfile );
		$kind         = in_array( $hit['kind'], array( 'plugin', 'mu-plugin', 'theme', 'core' ), true ) ? $hit['kind'] : 'unattributed';
		$key          = 'core' === $kind ? 'core|core' : ( 'unattributed' === $kind ? 'unattributed|unattributed' : $kind . '|' . $hit['slug'] );
		if ( ! isset( self::$owners[ $key ] ) ) {
			self::$owners[ $key ] = array(
				'notice'     => 0,
				'warning'    => 0,
				'deprecated' => 0,
			);
		}
		++self::$owners[ $key ][ self::level( $errno ) ];
	}

	/**
	 * Level name for an error number.
	 *
	 * @param int $errno PHP error level.
	 * @return string notice, warning or deprecated.
	 */
	private static function level( int $errno ): string {
		if ( ( $errno & ( E_WARNING | E_USER_WARNING ) ) !== 0 ) {
			return 'warning';
		}
		if ( ( $errno & ( E_DEPRECATED | E_USER_DEPRECATED ) ) !== 0 ) {
			return 'deprecated';
		}
		return 'notice';
	}
}
