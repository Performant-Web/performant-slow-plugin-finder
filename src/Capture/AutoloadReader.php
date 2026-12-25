<?php
/**
 * Reads the autoloaded option names and sizes at shutdown: never values (SPEC §9 #7, §13, F2, F3).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Capture;

/**
 * One query for names and byte sizes. Values are never selected, so they never reach the run (SPEC §13).
 */
final class AutoloadReader {

	/**
	 * Whether the read already happened this request.
	 *
	 * @var bool
	 */
	private static $done = false;

	/**
	 * Register the shutdown callback. Called from Session::start(), so nothing is added on an idle request (F8).
	 *
	 * @return void
	 */
	public static function register(): void {
		self::$done = false;
		// Just before Session::finish() at PHP_INT_MAX, so the rows are in the run when it is stored.
		add_action( 'shutdown', array( self::class, 'read' ), PHP_INT_MAX - 2 );
	}

	/**
	 * Remove the callback (Session::reset()).
	 *
	 * @return void
	 */
	public static function unregister(): void {
		remove_action( 'shutdown', array( self::class, 'read' ), PHP_INT_MAX - 2 );
		self::$done = false;
	}

	/**
	 * Hand the autoloaded names and sizes to the session, or flag a database error and hand over nothing.
	 *
	 * @return void
	 */
	public static function read(): void {
		if ( self::$done ) {
			return;
		}
		self::$done = true;

		global $wpdb;
		$values = wp_autoload_values_to_autoload();
		$sql    = self::sql( count( $values ) );
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own SQL with %s placeholders only, prepared here; one read per request, never cached.
		if ( '' !== (string) $wpdb->last_error ) {
			Session::flag( 'autoload_failed' );
			return;
		}
		Session::add( 'autoload', self::rows_to_list( (array) $rows ) );
	}

	/**
	 * The one query, with one %s placeholder per autoload value: names and LENGTH() only, never option_value itself.
	 *
	 * @param int $count How many autoload values there are.
	 * @return string
	 */
	private static function sql( int $count ): string {
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, $count, '%s' ) );
		return "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE autoload IN ({$placeholders}) ORDER BY option_name ASC"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only our table name and %s placeholders are interpolated; the values go through prepare() in read().
	}

	/**
	 * Database rows to the report's shape: name and integer bytes, nothing else.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows from get_results().
	 * @return array<int, array{name: string, bytes: int}>
	 */
	private static function rows_to_list( array $rows ): array {
		$list = array();
		foreach ( $rows as $row ) {
			$list[] = array(
				'name'  => (string) $row['option_name'],
				'bytes' => (int) $row['bytes'],
			);
		}
		return $list;
	}
}
