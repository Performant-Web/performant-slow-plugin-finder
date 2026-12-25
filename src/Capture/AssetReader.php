<?php
/**
 * Reads the scripts and styles printed on the measured page, with their src paths (SPEC §9 #6, F2, F3).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Capture;

/**
 * Reads the queues' done lists only: never changes what is printed or queued (SPEC §7).
 */
final class AssetReader {

	/**
	 * Whether the read already happened this request.
	 *
	 * @var bool
	 */
	private static $done = false;

	/**
	 * Register the callbacks. Called from Session::start(), so nothing is added on an idle request (F8).
	 *
	 * @return void
	 */
	public static function register(): void {
		self::$done = false;
		// Priority PHP_INT_MAX runs after core has printed the footer scripts.
		add_action( 'wp_print_footer_scripts', array( self::class, 'read' ), PHP_INT_MAX );
		// Fallback for a page without wp_footer(); the guard keeps it from reading twice.
		add_action( 'shutdown', array( self::class, 'read' ), PHP_INT_MAX - 3 );
	}

	/**
	 * Remove the callbacks (Session::reset()).
	 *
	 * @return void
	 */
	public static function unregister(): void {
		remove_action( 'wp_print_footer_scripts', array( self::class, 'read' ), PHP_INT_MAX );
		remove_action( 'shutdown', array( self::class, 'read' ), PHP_INT_MAX - 3 );
		self::$done = false;
	}

	/**
	 * Hand the printed scripts, then the printed styles, to the session in print order.
	 *
	 * @return void
	 */
	public static function read(): void {
		if ( self::$done ) {
			return;
		}
		self::$done = true;

		$scripts = wp_scripts();
		$styles  = wp_styles();
		$assets  = array();
		foreach ( (array) $scripts->done as $handle ) {
			$asset = self::asset( 'script', $scripts, (string) $handle );
			if ( null !== $asset ) {
				$assets[] = $asset;
			}
		}
		foreach ( (array) $styles->done as $handle ) {
			$asset = self::asset( 'style', $styles, (string) $handle );
			if ( null !== $asset ) {
				$assets[] = $asset;
			}
		}
		Session::add( 'assets', $assets );
	}

	/**
	 * One printed handle, or null when it loads no file (an alias or inline-only handle).
	 *
	 * @param string           $type   'script' or 'style'.
	 * @param \WP_Dependencies $deps   The queue the handle belongs to.
	 * @param string           $handle Handle.
	 * @return array{type: string, handle: string, src: string}|null
	 */
	private static function asset( string $type, \WP_Dependencies $deps, string $handle ): ?array {
		$item = $deps->registered[ $handle ] ?? null;
		$src  = ( is_object( $item ) && is_string( $item->src ) ) ? $item->src : '';
		if ( '' === $src ) {
			return null;
		}
		return array(
			'type'   => $type,
			'handle' => $handle,
			'src'    => self::without_query( $src ),
		);
	}

	/**
	 * The path without the query string (`?ver=`) or fragment.
	 *
	 * @param string $src Registered src.
	 * @return string
	 */
	private static function without_query( string $src ): string {
		return (string) preg_replace( '/[?#].*$/s', '', $src );
	}
}
