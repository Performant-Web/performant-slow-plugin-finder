<?php
/**
 * Two stored runs of one address side by side (SPEC §9 #11, F4, P4).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Report;

use WP_Error;

/**
 * Pure: takes two runs as RunStore::get() returns them. No storage, no output.
 */
final class Comparer {

	/**
	 * Row values compared, in the order the screen prints them.
	 */
	private const METRICS = array( 'queries', 'query_ms', 'load_ms', 'scripts', 'styles', 'autoload_bytes' );

	/**
	 * Metrics kept to three decimals.
	 */
	private const FLOATS = array( 'query_ms', 'load_ms' );

	/**
	 * Report group by row kind; the labeler's order.
	 */
	private const GROUPS = array(
		'plugin'       => 0,
		'mu-plugin'    => 0,
		'theme'        => 1,
		'core'         => 2,
		'unattributed' => 3,
	);

	/**
	 * Compare two runs of the same address. The older run (time, then id) is always "before".
	 *
	 * @param array<string, mixed> $a One run.
	 * @param array<string, mixed> $b The other run.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function compare( array $a, array $b ) {
		if ( (string) ( $a['path'] ?? '' ) !== (string) ( $b['path'] ?? '' ) ) {
			return new WP_Error(
				'perfslow_compare_paths',
				__( 'Only two runs of the same address can be compared.', 'performant-slow-plugin-finder' )
			);
		}

		$ordered = self::older_first( $a, $b );
		$before  = $ordered[0];
		$after   = $ordered[1];

		return array(
			'path'                   => (string) ( $after['path'] ?? '' ),
			'before'                 => self::meta( $before ),
			'after'                  => self::meta( $after ),
			'rows'                   => self::rows( $before, $after ),
			'own_queries'            => self::pair( self::report( $before )['own_queries'] ?? 0, self::report( $after )['own_queries'] ?? 0, false ),
			'autoload_unknown_bytes' => self::pair( self::report( $before )['autoload_unknown_bytes'] ?? 0, self::report( $after )['autoload_unknown_bytes'] ?? 0, false ),
		);
	}

	/**
	 * The two runs, older first; ties keep the argument order.
	 *
	 * @param array<string, mixed> $a One run.
	 * @param array<string, mixed> $b The other run.
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private static function older_first( array $a, array $b ): array {
		$key_a = array( (int) ( $a['time'] ?? 0 ), (int) ( $a['id'] ?? 0 ) );
		$key_b = array( (int) ( $b['time'] ?? 0 ), (int) ( $b['id'] ?? 0 ) );
		return $key_b < $key_a ? array( $b, $a ) : array( $a, $b );
	}

	/**
	 * Identity and context of one run.
	 *
	 * @param array<string, mixed> $run The run.
	 * @return array<string, mixed>
	 */
	private static function meta( array $run ): array {
		return array(
			'id'      => isset( $run['id'] ) ? (int) $run['id'] : null,
			'time'    => isset( $run['time'] ) ? (int) $run['time'] : null,
			'wp'      => $run['wp'] ?? null,
			'version' => $run['version'] ?? null,
			'flags'   => is_array( $run['flags'] ?? null ) ? $run['flags'] : array(),
		);
	}

	/**
	 * The report of a run, or an empty one.
	 *
	 * @param array<string, mixed> $run The run.
	 * @return array<string, mixed>
	 */
	private static function report( array $run ): array {
		return is_array( $run['report'] ?? null ) ? $run['report'] : array();
	}

	/**
	 * Union of both runs' rows, keyed by kind and slug, in the labeler's order.
	 *
	 * @param array<string, mixed> $before The older run.
	 * @param array<string, mixed> $after  The newer run.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( array $before, array $after ): array {
		$older = self::index( $before );
		$newer = self::index( $after );

		$keys = array_unique( array_merge( array_keys( $older ), array_keys( $newer ) ) );
		$rows = array();
		foreach ( $keys as $position => $key ) {
			$rows[] = array( $position, self::compare_row( $older[ $key ] ?? null, $newer[ $key ] ?? null ) );
		}
		usort( $rows, array( self::class, 'by_group' ) );

		return array_column( $rows, 1 );
	}

	/**
	 * Rows of one run by "kind|slug".
	 *
	 * @param array<string, mixed> $run The run.
	 * @return array<string, array<string, mixed>>
	 */
	private static function index( array $run ): array {
		$indexed = array();
		foreach ( self::report( $run )['rows'] ?? array() as $row ) {
			if ( is_array( $row ) ) {
				$indexed[ ( $row['kind'] ?? '' ) . '|' . ( $row['slug'] ?? '' ) ] = $row;
			}
		}
		return $indexed;
	}

	/**
	 * Compare one row; a side missing the row gives null values and a not_active marker (F4).
	 *
	 * @param array<string, mixed>|null $older The row in the older run, or null.
	 * @param array<string, mixed>|null $newer The row in the newer run, or null.
	 * @return array<string, mixed>
	 */
	private static function compare_row( ?array $older, ?array $newer ): array {
		$base = $newer ?? $older ?? array();
		$row  = array(
			'kind'       => $base['kind'] ?? '',
			'slug'       => $base['slug'] ?? '',
			'name'       => $base['name'] ?? ( $base['slug'] ?? '' ),
			'not_active' => null === $older ? 'before' : ( null === $newer ? 'after' : null ),
		);
		foreach ( self::METRICS as $metric ) {
			$row[ $metric ] = self::pair( $older[ $metric ] ?? null, $newer[ $metric ] ?? null, in_array( $metric, self::FLOATS, true ) );
		}
		return $row;
	}

	/**
	 * Before, after and their difference; the difference is null when either side is missing.
	 *
	 * @param mixed $before Value in the older run.
	 * @param mixed $after  Value in the newer run.
	 * @param bool  $decimal  Whether the value is kept to three decimals.
	 * @return array{before: int|float|null, after: int|float|null, diff: int|float|null}
	 */
	private static function pair( $before, $after, bool $decimal ): array {
		$before = self::number( $before, $decimal );
		$after  = self::number( $after, $decimal );
		return array(
			'before' => $before,
			'after'  => $after,
			'diff'   => ( null === $before || null === $after ) ? null : self::number( $after - $before, $decimal ),
		);
	}

	/**
	 * A number as stored, or null when it was not measured.
	 *
	 * @param mixed $value Raw value.
	 * @param bool  $decimal Keep as a float rounded to three decimals.
	 * @return int|float|null
	 */
	private static function number( $value, bool $decimal ) {
		if ( null === $value ) {
			return null;
		}
		return $decimal ? round( (float) $value, 3 ) : (int) $value;
	}

	/**
	 * Report group, then slug within the code group; stable otherwise.
	 *
	 * @param array{0: int, 1: array<string, mixed>} $x One row with its position.
	 * @param array{0: int, 1: array<string, mixed>} $y Another.
	 * @return int
	 */
	private static function by_group( array $x, array $y ): int {
		$gx = self::GROUPS[ $x[1]['kind'] ] ?? 3;
		$gy = self::GROUPS[ $y[1]['kind'] ] ?? 3;
		if ( $gx !== $gy ) {
			return $gx <=> $gy;
		}
		if ( 0 === $gx && $x[1]['slug'] !== $y[1]['slug'] ) {
			return strcmp( (string) $x[1]['slug'], (string) $y[1]['slug'] );
		}
		return $x[0] <=> $y[0];
	}
}
