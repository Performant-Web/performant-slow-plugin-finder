<?php
/**
 * Counts the callbacks registered on every hook, by the plugin, theme or core that defines them (SPEC §9 #17, F10).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Capture;

use Closure;
use Performant\SlowPluginFinder\Attribute\PathMapper;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;

/**
 * Keeps counts by owner only: never a file path or a callback name (SPEC §7).
 */
final class HookReader {

	/**
	 * Register the callback. Called from Session::check() once the token is verified.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'shutdown', array( self::class, 'read' ), PHP_INT_MAX - 1 );
	}

	/**
	 * Remove the callback (Session::reset()).
	 *
	 * @return void
	 */
	public static function unregister(): void {
		remove_action( 'shutdown', array( self::class, 'read' ), PHP_INT_MAX - 1 );
	}

	/**
	 * At shutdown: hand the counts by "kind|slug" to the session.
	 *
	 * @return void
	 */
	public static function read(): void {
		$mapper = new PathMapper();
		$counts = array();
		$filter = isset( $GLOBALS['wp_filter'] ) && is_array( $GLOBALS['wp_filter'] ) ? $GLOBALS['wp_filter'] : array();
		foreach ( $filter as $hook ) {
			$priorities = is_object( $hook ) && isset( $hook->callbacks ) && is_array( $hook->callbacks ) ? $hook->callbacks : array();
			foreach ( $priorities as $callbacks ) {
				foreach ( (array) $callbacks as $registered ) {
					$callback = is_array( $registered ) ? ( $registered['function'] ?? null ) : null;
					if ( self::is_ours( $callback ) ) {
						continue;
					}
					$key            = self::owner( $mapper, $callback );
					$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
				}
			}
		}
		Session::add( 'hooks', array( 'counts' => $counts ) );
	}

	/**
	 * Row key of the file that defines a callback.
	 *
	 * @param PathMapper $mapper   Path mapper.
	 * @param mixed      $callback The registered callback.
	 * @return string "kind|slug"; "unattributed|unattributed" when the file is not known.
	 */
	private static function owner( PathMapper $mapper, $callback ): string {
		$file = self::file_of( $callback );
		$hit  = false === $file ? array(
			'kind' => 'unknown',
			'slug' => '',
		) : $mapper->map_file( $file );
		switch ( $hit['kind'] ) {
			case 'plugin':
			case 'mu-plugin':
			case 'theme':
				return $hit['kind'] . '|' . $hit['slug'];
			case 'core':
				return 'core|core';
		}
		return 'unattributed|unattributed';
	}

	/**
	 * The file that defines a callback, or false (built-in, not found, not callable).
	 *
	 * @param mixed $callback The registered callback.
	 * @return string|false
	 */
	private static function file_of( $callback ) {
		try {
			if ( $callback instanceof Closure || ( is_string( $callback ) && false === strpos( $callback, '::' ) ) ) {
				return ( new ReflectionFunction( $callback ) )->getFileName();
			}
			if ( is_string( $callback ) ) {
				return ( new ReflectionMethod( $callback ) )->getFileName();
			}
			if ( is_array( $callback ) && 2 === count( $callback ) && isset( $callback[0], $callback[1] ) && is_string( $callback[1] ) ) {
				return ( new ReflectionMethod( $callback[0], $callback[1] ) )->getFileName();
			}
			if ( is_object( $callback ) ) {
				return ( new ReflectionMethod( $callback, '__invoke' ) )->getFileName();
			}
		} catch ( ReflectionException $e ) {
			return false;
		}
		return false;
	}

	/**
	 * Whether a callback exists only because this request is measured (SPEC §10 "listed and left out").
	 *
	 * @param mixed $callback The registered callback.
	 * @return bool
	 */
	private static function is_ours( $callback ): bool {
		$class = null;
		if ( is_array( $callback ) && isset( $callback[0] ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : $callback[0];
		} elseif ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
			$class = strstr( $callback, '::', true );
		}
		return is_string( $class ) && 0 === strpos( ltrim( $class, '\\' ), __NAMESPACE__ . '\\' );
	}
}
