<?php
/**
 * Reads the saved queries with the files on each call stack (SPEC §9 #5, F2, F3, F6).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Capture;

/**
 * Keeps time and file paths only: never the SQL text or the caller string (SPEC §7).
 */
final class QueryReader {

	/**
	 * Key we add to each saved query's custom data.
	 */
	public const DATA_KEY = 'perfslow_files';

	/**
	 * Register the callbacks. Called from Session::start(), so nothing is added on an idle request (F8).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'log_query_custom_data', array( self::class, 'add_files' ), 10, 1 );
		add_action( 'shutdown', array( self::class, 'read' ), PHP_INT_MAX - 1 );
	}

	/**
	 * Remove the callbacks (Session::reset()).
	 *
	 * @return void
	 */
	public static function unregister(): void {
		remove_filter( 'log_query_custom_data', array( self::class, 'add_files' ), 10 );
		remove_action( 'shutdown', array( self::class, 'read' ), PHP_INT_MAX - 1 );
	}

	/**
	 * Add the distinct files of the call stack, innermost first.
	 *
	 * @param mixed $data Custom data of the query being logged.
	 * @return mixed
	 */
	public static function add_files( $data ) {
		$data = is_array( $data ) ? $data : array();
		$seen = array();
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- The call stack is the point.
			if ( isset( $frame['file'] ) ) {
				$seen[ $frame['file'] ] = true;
			}
		}
		$data[ self::DATA_KEY ] = array_map( 'strval', array_keys( $seen ) );
		return $data;
	}

	/**
	 * At shutdown: hand the rows and the unsaved count to the session.
	 *
	 * @return void
	 */
	public static function read(): void {
		global $wpdb;
		$saved = ( isset( $wpdb->queries ) && is_array( $wpdb->queries ) ) ? $wpdb->queries : array();
		$rows  = array();
		foreach ( $saved as $query ) {
			$rows[] = self::row( $query );
		}
		Session::add(
			'queries',
			array(
				'rows'    => $rows,
				'unsaved' => max( 0, (int) $wpdb->num_queries - count( $rows ) ),
			)
		);
	}

	/**
	 * One saved query reduced to time, files and whether it is ours.
	 *
	 * @param mixed $query A `$wpdb->queries` entry.
	 * @return array{ms: float, files: string[]|null, ours: bool}
	 */
	private static function row( $query ): array {
		$query = is_array( $query ) ? $query : array();
		$data  = ( isset( $query[4] ) && is_array( $query[4] ) ) ? $query[4] : array();
		$files = ( isset( $data[ self::DATA_KEY ] ) && is_array( $data[ self::DATA_KEY ] ) && $data[ self::DATA_KEY ] ) ? array_values( $data[ self::DATA_KEY ] ) : null;
		return array(
			'ms'    => round( (float) ( $query[1] ?? 0 ) * 1000, 3 ),
			'files' => $files,
			'ours'  => self::is_ours( $files ),
		);
	}

	/**
	 * True when the innermost file outside core's includes folder is in this plugin's src folder.
	 *
	 * @param string[]|null $files Call-stack files, innermost first.
	 * @return bool
	 */
	private static function is_ours( ?array $files ): bool {
		$core = wp_normalize_path( ABSPATH . 'wp-includes' ) . '/';
		$ours = wp_normalize_path( PERFSLOW_DIR ) . '/src/'; // Our code only, not vendor or test files in the same folder.
		foreach ( (array) $files as $file ) {
			$file = wp_normalize_path( $file );
			if ( 0 === strpos( $file, $core ) ) {
				continue;
			}
			return 0 === strpos( $file, $ours );
		}
		return false;
	}
}
