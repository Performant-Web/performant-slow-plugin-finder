<?php
/**
 * Observes WordPress HTTP API calls by the plugin, theme or core that makes them (SPEC §9 #18, F11).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Capture;

use Performant\SlowPluginFinder\Attribute\PathMapper;

/**
 * Keeps count, time and host only: never a path, query string, header, body, response or error text (SPEC §7).
 * Every callback returns or passes on exactly what it was given: a call is never changed, delayed or blocked.
 */
final class HttpReader {

	/**
	 * Most hosts kept per owner.
	 */
	private const MAX_HOSTS = 20;

	/**
	 * Calls started and not yet counted: owner, host and start time.
	 *
	 * @var array<int, array{owner: string, host: string, at: int}>
	 */
	private static $pending = array();

	/**
	 * Figures by owner key.
	 *
	 * @var array<string, array{count: int, ms: float, hosts: string[]}>
	 */
	private static $owners = array();

	/**
	 * Path mapper, built on the first call.
	 *
	 * @var PathMapper|null
	 */
	private static $mapper = null;

	/**
	 * Register the callbacks. Called from Session::check() once the token is verified.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'pre_http_request', array( self::class, 'mark' ), PHP_INT_MIN, 3 );
		add_filter( 'pre_http_request', array( self::class, 'answered' ), PHP_INT_MAX, 1 );
		add_action( 'http_api_debug', array( self::class, 'sent' ), 10, 1 );
		add_action( 'shutdown', array( self::class, 'read' ), PHP_INT_MAX - 1 );
	}

	/**
	 * Remove the callbacks and forget what was seen (Session::reset()).
	 *
	 * @return void
	 */
	public static function unregister(): void {
		remove_filter( 'pre_http_request', array( self::class, 'mark' ), PHP_INT_MIN );
		remove_filter( 'pre_http_request', array( self::class, 'answered' ), PHP_INT_MAX );
		remove_action( 'http_api_debug', array( self::class, 'sent' ), 10 );
		remove_action( 'shutdown', array( self::class, 'read' ), PHP_INT_MAX - 1 );
		self::$pending = array();
		self::$owners  = array();
		self::$mapper  = null;
	}

	/**
	 * A call starts: note when, to which host and from whom.
	 *
	 * @param mixed $pre  Earlier answer, passed on unchanged.
	 * @param mixed $args Request arguments (not read).
	 * @param mixed $url  Request URL; only its host is kept.
	 * @return mixed
	 */
	public static function mark( $pre, $args = null, $url = '' ) {
		$host = is_string( $url ) ? wp_parse_url( $url, PHP_URL_HOST ) : null;

		self::$pending[] = array(
			'owner' => self::owner(),
			'host'  => is_string( $host ) ? strtolower( $host ) : '',
			'at'    => hrtime( true ),
		);
		return $pre;
	}

	/**
	 * Another filter answered the call without sending it: count it now.
	 *
	 * @param mixed $pre The answer, passed on unchanged.
	 * @return mixed
	 */
	public static function answered( $pre ) {
		if ( false !== $pre ) {
			self::count();
		}
		return $pre;
	}

	/**
	 * The call was sent, with success or a WP_Error: count it.
	 *
	 * @return void
	 */
	public static function sent(): void {
		self::count();
	}

	/**
	 * At shutdown: hand the figures to the session.
	 *
	 * @return void
	 */
	public static function read(): void {
		Session::add( 'http', array( 'owners' => self::$owners ) );
	}

	/**
	 * Close the latest started call.
	 *
	 * @return void
	 */
	private static function count(): void {
		$call = array_pop( self::$pending );
		if ( null === $call ) {
			return;
		}
		$key = $call['owner'];
		if ( ! isset( self::$owners[ $key ] ) ) {
			self::$owners[ $key ] = array(
				'count' => 0,
				'ms'    => 0.0,
				'hosts' => array(),
			);
		}
		++self::$owners[ $key ]['count'];
		self::$owners[ $key ]['ms'] = round( self::$owners[ $key ]['ms'] + ( hrtime( true ) - $call['at'] ) / 1e6, 3 );
		$hosts                      = &self::$owners[ $key ]['hosts'];
		if ( '' !== $call['host'] && count( $hosts ) < self::MAX_HOSTS && ! in_array( $call['host'], $hosts, true ) ) {
			$hosts[] = $call['host'];
		}
	}

	/**
	 * Owner of the call: first plugin, mu-plugin or theme file on the stack; core when only core files are there.
	 *
	 * @return string "kind|slug".
	 */
	private static function owner(): string {
		self::$mapper = self::$mapper ?? new PathMapper();
		$ours         = wp_normalize_path( PERFSLOW_DIR ) . '/';
		$core         = false;
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- The call stack is the point.
			if ( ! isset( $frame['file'] ) || 0 === strpos( wp_normalize_path( $frame['file'] ), $ours ) ) {
				continue;
			}
			$hit = self::$mapper->map_file( $frame['file'] );
			if ( in_array( $hit['kind'], array( 'plugin', 'mu-plugin', 'theme' ), true ) ) {
				return $hit['kind'] . '|' . $hit['slug'];
			}
			$core = $core || 'core' === $hit['kind'];
		}
		return $core ? 'core|core' : 'unattributed|unattributed';
	}
}
