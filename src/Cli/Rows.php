<?php
/**
 * The rows and labels `wp slow-plugin-finder list` and `compare` print (SPEC §9 #15, F9).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Cli;

use Performant\SlowPluginFinder\Attribute\Labeler;

/**
 * Turns stored reports into the screen's column names and texts. No state, no output of its own.
 */
final class Rows {

	public const FIGURES = array( 'queries', 'query_ms', 'load_ms', 'scripts', 'styles', 'autoload_bytes' );

	/**
	 * Writes a note to STDERR.
	 *
	 * @param string $text The note.
	 */
	public static function note( string $text ): void {
		fwrite( STDERR, $text . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}

	/**
	 * The four method lines the screen prints.
	 *
	 * @param callable $line Prints one line.
	 */
	public static function method_lines( callable $line ): void {
		call_user_func( $line, '' );
		foreach ( Labeler::METHODS as $key ) {
			call_user_func( $line, Labeler::method_text( $key ) );
		}
	}

	/**
	 * The addresses with results, as list prints them.
	 *
	 * @param array<int, array<string, mixed>> $paths RunStore::paths().
	 * @return array<int, array<string, mixed>>
	 */
	public static function address_rows( array $paths ): array {
		$rows = array();
		foreach ( $paths as $entry ) {
			$rows[] = array(
				'path' => $entry['path'],
				'last' => self::time( (int) $entry['last'] ),
				'runs' => $entry['count'],
			);
		}
		return $rows;
	}

	/**
	 * The runs of one address, as list prints them.
	 *
	 * @param array<int, array<string, mixed>> $runs   Newest first.
	 * @param bool                             $report Add each run's report (json).
	 * @return array<int, array<string, mixed>>
	 */
	public static function run_rows( array $runs, bool $report ): array {
		$out = array();
		foreach ( $runs as $run ) {
			$row = array(
				'id'      => (int) $run['id'],
				'time'    => self::time( (int) $run['time'] ),
				'wp'      => $report ? ( $run['wp'] ?? null ) : (string) ( $run['wp'] ?? '' ),
				'version' => $report ? ( $run['version'] ?? null ) : (string) ( $run['version'] ?? '' ),
			);
			if ( $report ) {
				$row['report'] = is_array( $run['report'] ?? null ) ? $run['report'] : array();
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * The report's rows with the screen's column names and texts.
	 *
	 * @param mixed $report A stored report.
	 * @return array<int, array<string, mixed>>
	 */
	public static function report_rows( $report ): array {
		$rows   = is_array( $report ) && is_array( $report['rows'] ?? null ) ? $report['rows'] : array();
		$labels = self::labels();
		$out    = array();
		foreach ( $rows as $row ) {
			$queries = (string) (int) ( $row['queries'] ?? 0 );
			if ( (int) ( $row['shared_stack'] ?? 0 ) > 0 ) {
				/* translators: 1: number of queries, 2: the method, "first plugin in the call stack". */
				$queries .= ' (' . sprintf( __( '%1$d by %2$s', 'performant-slow-plugin-finder' ), (int) $row['shared_stack'], Labeler::shared_text() ) . ')';
			}
			$out[] = array(
				$labels['plugin']         => self::name( $row ),
				$labels['queries']        => $queries,
				$labels['query_ms']       => round( (float) ( $row['query_ms'] ?? 0 ), 1 ),
				$labels['load_ms']        => self::load_text( $row ),
				$labels['scripts']        => (int) ( $row['scripts'] ?? 0 ),
				$labels['styles']         => (int) ( $row['styles'] ?? 0 ),
				$labels['autoload_bytes'] => (int) ( $row['autoload_bytes'] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * Load time: a figure, or why there is none (F6).
	 *
	 * @param array<string, mixed> $row Report row.
	 * @return string|float
	 */
	public static function load_text( array $row ) {
		if ( isset( $row['load_ms'] ) ) {
			return round( (float) $row['load_ms'], 1 );
		}
		return in_array( $row['kind'] ?? '', array( 'plugin', 'mu-plugin' ), true )
			? __( 'not measured: install the early loader', 'performant-slow-plugin-finder' )
			: __( 'n/a', 'performant-slow-plugin-finder' );
	}

	/**
	 * Comparison rows as the screen's cells: "before → after +difference".
	 *
	 * @param array<int, array<string, mixed>> $rows Rows of Comparer::compare().
	 * @return array<int, array<string, mixed>>
	 */
	public static function compare_rows( array $rows ): array {
		$labels = self::labels();
		$out    = array();
		foreach ( $rows as $row ) {
			$cells = array( $labels['plugin'] => self::name( $row ) );
			foreach ( self::FIGURES as $figure ) {
				$cells[ $labels[ $figure ] ] = self::cell( $row, $figure );
			}
			$out[] = $cells;
		}
		return $out;
	}

	/**
	 * One comparison cell.
	 *
	 * @param array<string, mixed> $row    Comparison row.
	 * @param string               $figure Figure key.
	 * @return string
	 */
	public static function cell( array $row, string $figure ): string {
		$pair   = is_array( $row[ $figure ] ?? null ) ? $row[ $figure ] : array();
		$absent = (string) ( $row['not_active'] ?? '' );
		$none   = __( 'n/a', 'performant-slow-plugin-finder' );
		$off    = __( 'not active', 'performant-slow-plugin-finder' );
		$before = 'before' === $absent ? $off : ( $pair['before'] ?? $none );
		$after  = 'after' === $absent ? $off : ( $pair['after'] ?? $none );
		$out    = $before . ' → ' . $after;
		$diff   = $pair['diff'] ?? null;
		if ( null !== $diff && '' === $absent ) {
			$out .= ' ' . ( $diff > 0 ? '+' : '' ) . $diff;
		}
		return $out;
	}

	/**
	 * Column names as the screen has them.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'plugin'         => __( 'Plugin', 'performant-slow-plugin-finder' ),
			'queries'        => __( 'Queries', 'performant-slow-plugin-finder' ),
			'query_ms'       => __( 'Query time (ms)', 'performant-slow-plugin-finder' ),
			'load_ms'        => __( 'Load time (ms)', 'performant-slow-plugin-finder' ),
			'scripts'        => __( 'Scripts', 'performant-slow-plugin-finder' ),
			'styles'         => __( 'Styles', 'performant-slow-plugin-finder' ),
			'autoload_bytes' => __( 'Autoloaded (bytes)', 'performant-slow-plugin-finder' ),
		);
	}

	/**
	 * Field names of the comparison table.
	 *
	 * @return string[]
	 */
	public static function compare_fields(): array {
		return array_values( self::labels() );
	}

	/**
	 * Display name of a row, as the screen names it.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return string
	 */
	public static function name( array $row ): string {
		switch ( $row['kind'] ?? '' ) {
			case 'core':
				return __( 'WordPress core', 'performant-slow-plugin-finder' );
			case 'unattributed':
				return __( 'Unattributed', 'performant-slow-plugin-finder' );
		}
		$name = (string) ( $row['name'] ?? '' );
		return '' !== $name ? $name : (string) ( $row['slug'] ?? '' );
	}

	/**
	 * Site time as the screen shows it.
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	public static function time( int $timestamp ): string {
		return (string) wp_date( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * WP-CLI's table, json and csv printer; json prints the rows whole.
	 *
	 * @param string                           $format Output format.
	 * @param string[]                         $fields Field names.
	 * @param array<int, array<string, mixed>> $rows   Rows.
	 */
	public static function print_items( string $format, array $fields, array $rows ): void {
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $rows ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, $fields );
	}
}
