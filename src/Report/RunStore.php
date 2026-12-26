<?php
/**
 * Keeps measured runs per address, with caps (SPEC §9 #10, F4, F5, §6.3).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Report;

use Performant\SlowPluginFinder\Lifecycle;

/**
 * One option per address (autoload off) holding its runs, plus one index option. Only an allowlist of
 * keys is stored and the address is reduced to its path, so no query string, token, cookie or IP lands here.
 * Callers check permissions.
 */
final class RunStore {

	private const DEFAULT_MAX_RUNS = 10;
	private const DEFAULT_MAX_URLS = 50;
	private const KEYS             = array( 'id', 'path', 'time', 'wp', 'version', 'flags', 'report' );

	/**
	 * Save a run and apply the caps.
	 *
	 * @param array<string, mixed> $run The run; only the allowlisted keys are kept.
	 * @return int The new run id, or 0 when the write failed.
	 */
	public function save( array $run ): int {
		$index = $this->index();
		$id    = $index['next_id'];
		$path  = $this->clean_path( $run['path'] ?? '/' );

		$run         = array_intersect_key( $run, array_flip( self::KEYS ) );
		$run['id']   = $id;
		$run['path'] = $path;
		$run['time'] = isset( $run['time'] ) ? (int) $run['time'] : time();

		$runs   = $this->read( $path );
		$runs[] = $run;
		$runs   = array_slice( $this->sort( $runs ), 0, max( 1, (int) apply_filters( 'perfslow_max_runs', self::DEFAULT_MAX_RUNS ) ) );

		$key = $this->key( $path );
		if ( ! update_option( $key, $runs, false ) ) {
			return 0;
		}

		$index['next_id']        = $id + 1;
		$index['paths'][ $path ] = array(
			'key'  => $key,
			'last' => (int) max( array_merge( array( 0 ), wp_list_pluck( $runs, 'time' ) ) ),
			'ids'  => array_map( 'intval', wp_list_pluck( $runs, 'id' ) ),
		);
		$index                   = $this->trim_paths( $index );

		if ( ! update_option( Lifecycle::OPTION_RUNS_INDEX, $index, false ) ) {
			return 0;
		}
		// Either cap can drop the new run; callers must not link to an id that is not stored.
		return $this->holds( $index, $path, $id ) ? $id : 0;
	}

	/**
	 * Whether a run is still stored: its address is indexed and lists the id.
	 *
	 * @param array<string, mixed> $index The index, after the caps.
	 * @param string               $path  Address path.
	 * @param int                  $id    Run id.
	 * @return bool
	 */
	private function holds( array $index, string $path, int $id ): bool {
		return isset( $index['paths'][ $path ] ) && in_array( $id, $index['paths'][ $path ]['ids'], true );
	}

	/**
	 * Addresses with results: path, last measured time, run count; latest first, then path.
	 *
	 * @return array<int, array{path: string, last: int, count: int}>
	 */
	public function paths(): array {
		$rows = array();
		foreach ( $this->index()['paths'] as $path => $entry ) {
			$rows[] = array(
				'path'  => (string) $path,
				'last'  => (int) $entry['last'],
				'count' => count( $entry['ids'] ),
			);
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return array( $b['last'], $a['path'] ) <=> array( $a['last'], $b['path'] );
			}
		);
		return $rows;
	}

	/**
	 * Runs of one address, newest first.
	 *
	 * @param string $path Address path.
	 * @return array<int, array<string, mixed>>
	 */
	public function runs( string $path ): array {
		return $this->sort( $this->read( $path ) );
	}

	/**
	 * One run by id.
	 *
	 * @param int $id Run id.
	 * @return array<string, mixed>|null
	 */
	public function get( int $id ): ?array {
		foreach ( $this->index()['paths'] as $path => $entry ) {
			if ( in_array( $id, $entry['ids'], true ) ) {
				foreach ( $this->read( (string) $path ) as $run ) {
					if ( (int) $run['id'] === $id ) {
						return $run;
					}
				}
			}
		}
		return null;
	}

	/**
	 * Delete all runs of an address.
	 *
	 * @param string $path Address path.
	 * @return int Runs removed.
	 */
	public function delete( string $path ): int {
		$index = $this->index();
		if ( ! isset( $index['paths'][ $path ] ) ) {
			return 0;
		}
		$count = count( $index['paths'][ $path ]['ids'] );
		delete_option( $index['paths'][ $path ]['key'] );
		unset( $index['paths'][ $path ] );
		update_option( Lifecycle::OPTION_RUNS_INDEX, $index, false );
		return $count;
	}

	/**
	 * Delete every run.
	 *
	 * @return int Runs removed.
	 */
	public function delete_all(): int {
		$count = 0;
		foreach ( array_keys( $this->index()['paths'] ) as $path ) {
			$count += $this->delete( (string) $path );
		}
		return $count;
	}

	/**
	 * Drop the addresses over the cap, oldest last time first (ties: path ascending).
	 *
	 * @param array<string, mixed> $index The index.
	 * @return array<string, mixed>
	 */
	private function trim_paths( array $index ): array {
		$max  = max( 1, (int) apply_filters( 'perfslow_max_urls', self::DEFAULT_MAX_URLS ) );
		$over = count( $index['paths'] ) - $max;
		for ( $i = 0; $i < $over; $i++ ) {
			$victim = null;
			foreach ( $index['paths'] as $path => $entry ) {
				$path = (string) $path;
				if ( null === $victim
					|| array( $entry['last'], $path ) < array( $index['paths'][ $victim ]['last'], $victim ) ) {
					$victim = $path;
				}
			}
			delete_option( $index['paths'][ $victim ]['key'] );
			unset( $index['paths'][ $victim ] );
		}
		return $index;
	}

	/**
	 * Newest first by time, then id.
	 *
	 * @param array<int, array<string, mixed>> $runs Runs.
	 * @return array<int, array<string, mixed>>
	 */
	private function sort( array $runs ): array {
		usort(
			$runs,
			static function ( $a, $b ) {
				return array( $b['time'], $b['id'] ) <=> array( $a['time'], $a['id'] );
			}
		);
		return $runs;
	}

	/**
	 * Runs stored for a path.
	 *
	 * @param string $path Address path.
	 * @return array<int, array<string, mixed>>
	 */
	private function read( string $path ): array {
		$runs = get_option( $this->key( $path ), array() );
		return is_array( $runs ) ? array_values( $runs ) : array();
	}

	/**
	 * The index with defaults.
	 *
	 * @return array{next_id: int, paths: array<string, array{key: string, last: int, ids: array<int, int>}>}
	 */
	private function index(): array {
		$index = get_option( Lifecycle::OPTION_RUNS_INDEX, array() );
		$index = is_array( $index ) ? $index : array();
		return array(
			'next_id' => max( 1, (int) ( $index['next_id'] ?? 1 ) ),
			'paths'   => is_array( $index['paths'] ?? null ) ? $index['paths'] : array(),
		);
	}

	/**
	 * Option name of an address.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private function key( string $path ): string {
		return Lifecycle::RUN_OPTION_PREFIX . md5( $path );
	}

	/**
	 * Reduce anything to a bare path: no host, query or fragment (§6.3).
	 *
	 * @param mixed $path Raw address.
	 * @return string
	 */
	private function clean_path( $path ): string {
		$clean = wp_parse_url( is_string( $path ) ? $path : '', PHP_URL_PATH );
		return ( is_string( $clean ) && '' !== $clean ) ? $clean : '/';
	}
}
