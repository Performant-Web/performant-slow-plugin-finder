<?php
/**
 * `wp slow-plugin-finder`: read the kept results from the command line (SPEC §9 #14, F9).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Cli;

use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Report\Comparer;
use Performant\SlowPluginFinder\Report\RunStore;
use Performant\SlowPluginFinder\Request\TokenGuard;
use Performant\SlowPluginFinder\Rest\Routes;
use Performant\SlowPluginFinder\Token\Store;
use WP_Error;

/**
 * Prints what the screen shows, from stored results only: no measuring, no writing. Output goes through
 * three callables so the tests can capture it; by default they are WP-CLI's.
 */
final class Command {

	private const FORMATS = array( 'table', 'json', 'csv' );
	private const FIGURES = array( 'queries', 'query_ms', 'load_ms', 'scripts', 'styles', 'autoload_bytes' );

	/**
	 * Stored results.
	 *
	 * @var RunStore
	 */
	private RunStore $store;

	/**
	 * Prints items: (format, field names, rows keyed by those names).
	 *
	 * @var callable
	 */
	private $printer;

	/**
	 * Prints one line to STDOUT.
	 *
	 * @var callable
	 */
	private $line;

	/**
	 * Ends the command with an error message and exit code 1.
	 *
	 * @var callable
	 */
	private $fail;

	/**
	 * Seconds to wait for a measured run to be stored.
	 *
	 * @var int
	 */
	private int $wait;

	/**
	 * Set up.
	 *
	 * @param RunStore|null $store   Results; the site's by default.
	 * @param callable|null $printer WP-CLI's format_items by default.
	 * @param callable|null $line    WP_CLI::line by default.
	 * @param callable|null $fail    WP_CLI::error by default.
	 * @param int           $wait    Seconds to wait for the run (F7: 30).
	 */
	public function __construct( ?RunStore $store = null, ?callable $printer = null, ?callable $line = null, ?callable $fail = null, int $wait = 30 ) {
		$this->wait    = $wait;
		$this->store   = $store ?? new RunStore();
		$this->printer = $printer ?? array( self::class, 'format_items' );
		$this->line    = $line ?? array( 'WP_CLI', 'line' );
		$this->fail    = $fail ?? array( 'WP_CLI', 'error' );
	}

	/**
	 * Measures one address of this site and prints the report (F9).
	 *
	 * Run it with WP-CLI's global --user=<id|login> naming an administrator. Makes the request itself, to this site only, with a 5-minute logged-in cookie for --user that is never
	 * stored, printed or logged (SPEC §6.5, §13).
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : An address on this site's front end.
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]             $args  The address.
	 * @param array<string, mixed> $assoc Named arguments.
	 */
	public function measure( $args, $assoc ): void {
		$format  = $this->format( $assoc );
		$user_id = $this->administrator( $assoc );
		$address = Routes::check_address( (string) ( $args[0] ?? '' ) );
		if ( is_wp_error( $address ) ) {
			$this->error( $address->get_error_message() );
			return;
		}

		$start = time();
		$url   = add_query_arg( TokenGuard::PARAM, ( new Store() )->create( $user_id ), $address['url'] );
		wp_remote_get(
			$url,
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
				'cookies'     => array( constant( 'LOGGED_IN_COOKIE' ) => wp_generate_auth_cookie( $user_id, time() + Store::TTL, 'logged_in' ) ),
			)
		);

		$run = $this->await_run( $address['path'], $start );
		if ( null === $run ) {
			$this->error( __( 'No result arrived within 30 seconds. A page cache served this page without running WordPress. Fix: exclude addresses containing `perfslow_run` from the page cache, or clear it and measure again. Or the page failed or redirected. Fix: open the address in a browser and check it loads.', 'performant-slow-plugin-finder' ) );
			return;
		}
		$report = is_array( $run['report'] ?? null ) ? $run['report'] : array();
		if ( 'json' === $format ) {
			$this->print_items( 'json', array_keys( $report ), array( $report ) );
			return;
		}
		$this->print_items( 'table', array_values( $this->labels() ), $this->report_rows( is_array( $report['rows'] ?? null ) ? $report['rows'] : array() ) );
		$this->method_lines();
	}

	/**
	 * The --user who passes the screen's rule, or an error.
	 *
	 * @param array<string, mixed> $assoc Named arguments.
	 * @return int User id.
	 */
	private function administrator( array $assoc ): int {
		// WP-CLI keeps --user for itself and sets the current user; `user` in $assoc is only for calls from code.
		$given = (string) ( $assoc['user'] ?? '' );
		$user  = '' === $given ? wp_get_current_user() : ( ctype_digit( $given ) ? get_user_by( 'id', (int) $given ) : get_user_by( 'login', $given ) );
		$user  = $user && $user->exists() ? $user : false;
		$ok    = $user && ( is_multisite() ? is_super_admin( $user->ID ) : user_can( $user, 'manage_options' ) );
		if ( ! $ok ) {
			$this->error( __( 'Run this as an administrator: --user=<login>.', 'performant-slow-plugin-finder' ) );
			return 0;
		}
		return (int) $user->ID;
	}

	/**
	 * The newest run of the address stored at or after the start, waiting up to the limit.
	 *
	 * @param string $path  Stored path.
	 * @param int    $start Unix time the request was made.
	 * @return array<string, mixed>|null
	 */
	private function await_run( string $path, int $start ): ?array {
		$deadline = time() + $this->wait;
		do {
			foreach ( $this->store->runs( $path ) as $run ) {
				if ( (int) $run['time'] >= $start ) {
					return $run;
				}
			}
			if ( $this->wait > 0 ) {
				sleep( 1 );
			}
		} while ( time() < $deadline );
		return null;
	}

	/**
	 * Lists the addresses with results, or the runs of one address and its latest report.
	 *
	 * ## OPTIONS
	 *
	 * [--address=<path>]
	 * : Show the runs of this address (a path such as /) and the latest report. Not --path: WP-CLI uses that
	 * one for the WordPress directory.
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args  Positional arguments (none).
	 * @param array<string, mixed> $assoc Named arguments.
	 */
	public function list_( $args, $assoc ): void {
		unset( $args );
		$format = $this->format( $assoc );
		$given  = $assoc['address'] ?? $assoc['path'] ?? null; // `path` only when called from code: WP-CLI keeps it for itself.
		$path   = null === $given ? null : (string) $given;

		if ( null === $path ) {
			$this->addresses( $format );
			return;
		}
		$runs = $this->store->runs( $path );
		if ( ! $runs ) {
			$this->empty( $format );
			return;
		}
		$this->runs( $runs, $format );
	}

	/**
	 * Compares two runs of one address: before, after and the difference per figure.
	 *
	 * ## OPTIONS
	 *
	 * <run>
	 * : Id of one run.
	 *
	 * <run>
	 * : Id of the other run.
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]             $args  The two run ids.
	 * @param array<string, mixed> $assoc Named arguments.
	 */
	public function compare( $args, $assoc ): void {
		$format = $this->format( $assoc );
		$runs   = array();
		foreach ( array_slice( array_values( $args ), 0, 2 ) as $id ) {
			$run = $this->store->get( (int) $id );
			if ( null === $run ) {
				$this->error( sprintf( /* translators: %s: run id. */ __( 'Run %s not found.', 'performant-slow-plugin-finder' ), $id ) );
				return;
			}
			$runs[] = $run;
		}
		if ( 2 !== count( $runs ) ) {
			$this->error( __( 'Give two run ids.', 'performant-slow-plugin-finder' ) );
			return;
		}

		$result = Comparer::compare( $runs[0], $runs[1] );
		if ( $result instanceof WP_Error ) {
			$this->error( $result->get_error_message() );
			return;
		}
		if ( 'json' === $format ) {
			$result['methods'] = Labeler::METHODS;
			$this->print_items( 'json', array_keys( $result ), array( $result ) );
			return;
		}
		$this->print_items( $format, $this->compare_fields(), $this->compare_rows( $result['rows'] ) );
		if ( 'table' === $format ) {
			$this->method_lines();
		}
	}

	/**
	 * Addresses with results.
	 *
	 * @param string $format Output format.
	 */
	private function addresses( string $format ): void {
		$rows = array();
		foreach ( $this->store->paths() as $entry ) {
			$rows[] = array(
				'path' => $entry['path'],
				'last' => $this->time( $entry['last'] ),
				'runs' => $entry['count'],
			);
		}
		if ( ! $rows ) {
			$this->empty( $format );
			return;
		}
		$this->print_items( $format, array( 'path', 'last', 'runs' ), $rows );
	}

	/**
	 * The runs of one address, and in table format the latest run's report below.
	 *
	 * @param array<int, array<string, mixed>> $runs   Newest first.
	 * @param string                           $format Output format.
	 */
	private function runs( array $runs, string $format ): void {
		if ( 'json' === $format ) {
			$out = array();
			foreach ( $runs as $run ) {
				$out[] = array(
					'id'      => (int) $run['id'],
					'time'    => $this->time( (int) $run['time'] ),
					'wp'      => $run['wp'] ?? null,
					'version' => $run['version'] ?? null,
					'report'  => is_array( $run['report'] ?? null ) ? $run['report'] : array(),
				);
			}
			$this->print_items( 'json', array( 'id', 'time', 'wp', 'version', 'report' ), $out );
			return;
		}

		$rows = array();
		foreach ( $runs as $run ) {
			$rows[] = array(
				'id'      => (int) $run['id'],
				'time'    => $this->time( (int) $run['time'] ),
				'wp'      => (string) ( $run['wp'] ?? '' ),
				'version' => (string) ( $run['version'] ?? '' ),
			);
		}
		$this->print_items( $format, array( 'id', 'time', 'wp', 'version' ), $rows );
		if ( 'table' !== $format ) {
			return;
		}
		$report = is_array( $runs[0]['report'] ?? null ) ? $runs[0]['report'] : array();
		$fields = array_values( $this->labels() );
		$this->print_items( 'table', $fields, $this->report_rows( is_array( $report['rows'] ?? null ) ? $report['rows'] : array() ) );
		$this->method_lines();
	}

	/**
	 * The report's rows with the screen's column names and texts.
	 *
	 * @param array<int, array<string, mixed>> $rows Report rows.
	 * @return array<int, array<string, mixed>>
	 */
	private function report_rows( array $rows ): array {
		$labels = $this->labels();
		$out    = array();
		foreach ( $rows as $row ) {
			$queries = (string) (int) ( $row['queries'] ?? 0 );
			if ( (int) ( $row['shared_stack'] ?? 0 ) > 0 ) {
				/* translators: 1: number of queries, 2: the method, "first plugin in the call stack". */
				$queries .= ' (' . sprintf( __( '%1$d by %2$s', 'performant-slow-plugin-finder' ), (int) $row['shared_stack'], Labeler::shared_text() ) . ')';
			}
			$out[] = array(
				$labels['plugin']         => $this->name( $row ),
				$labels['queries']        => $queries,
				$labels['query_ms']       => round( (float) ( $row['query_ms'] ?? 0 ), 1 ),
				$labels['load_ms']        => $this->load_text( $row ),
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
	private function load_text( array $row ) {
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
	private function compare_rows( array $rows ): array {
		$labels = $this->labels();
		$out    = array();
		foreach ( $rows as $row ) {
			$cells = array( $labels['plugin'] => $this->name( $row ) );
			foreach ( self::FIGURES as $figure ) {
				$cells[ $labels[ $figure ] ] = $this->cell( $row, $figure );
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
	private function cell( array $row, string $figure ): string {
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
	private function labels(): array {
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
	private function compare_fields(): array {
		return array_values( $this->labels() );
	}

	/**
	 * Display name of a row, as the screen names it.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return string
	 */
	private function name( array $row ): string {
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
	 * The four method lines the screen prints.
	 */
	private function method_lines(): void {
		call_user_func( $this->line, '' );
		foreach ( Labeler::METHODS as $key ) {
			call_user_func( $this->line, Labeler::method_text( $key ) );
		}
	}

	/**
	 * Site time as the screen shows it.
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	private function time( int $timestamp ): string {
		return (string) wp_date( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * The validated --format.
	 *
	 * @param array<string, mixed> $assoc Named arguments.
	 * @return string
	 */
	private function format( array $assoc ): string {
		$format = (string) ( $assoc['format'] ?? 'table' );
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			$this->error( __( 'Format must be table, json or csv.', 'performant-slow-plugin-finder' ) );
		}
		return $format;
	}

	/**
	 * Nothing stored: a note on STDERR in table format, an empty list otherwise.
	 *
	 * @param string $format Output format.
	 */
	private function empty( string $format ): void {
		if ( 'table' === $format ) {
			fwrite( STDERR, __( 'No measurements yet.', 'performant-slow-plugin-finder' ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			return;
		}
		$this->print_items( $format, array(), array() );
	}

	/**
	 * Print rows.
	 *
	 * @param string                           $format Output format.
	 * @param string[]                         $fields Field names.
	 * @param array<int, array<string, mixed>> $rows   Rows.
	 */
	private function print_items( string $format, array $fields, array $rows ): void {
		call_user_func( $this->printer, $format, $fields, $rows );
	}

	/**
	 * End with an error.
	 *
	 * @param string $message Message.
	 */
	private function error( string $message ): void {
		call_user_func( $this->fail, $message );
	}

	/**
	 * WP-CLI's table, json and csv printer; json prints the rows whole.
	 *
	 * @param string                           $format Output format.
	 * @param string[]                         $fields Field names.
	 * @param array<int, array<string, mixed>> $rows   Rows.
	 */
	public static function format_items( string $format, array $fields, array $rows ): void {
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $rows ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, $fields );
	}
}
