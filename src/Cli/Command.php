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
use Performant\SlowPluginFinder\Rest\Routes;
use WP_Error;

/**
 * Prints what the screen shows, from stored results only: no measuring, no writing. Output goes through
 * three callables so the tests can capture it; by default they are WP-CLI's.
 */
final class Command {

	private const FORMATS = array( 'table', 'json', 'csv' );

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
	 * The request behind measure.
	 *
	 * @var Measurer
	 */
	private Measurer $measurer;

	/**
	 * Writes a note to STDERR.
	 *
	 * @var callable
	 */
	private $note;

	/**
	 * Set up.
	 *
	 * @param RunStore|null $store   Results; the site's by default.
	 * @param callable|null $printer WP-CLI's format_items by default.
	 * @param callable|null $line    WP_CLI::line by default.
	 * @param callable|null $fail    WP_CLI::error by default.
	 * @param int           $wait    Seconds to wait for the run (F7: 30).
	 * @param callable|null $note    Writes a line to STDERR by default.
	 */
	public function __construct( ?RunStore $store = null, ?callable $printer = null, ?callable $line = null, ?callable $fail = null, int $wait = 30, ?callable $note = null ) {
		$this->store    = $store ?? new RunStore();
		$this->measurer = new Measurer( $this->store, $wait );
		$this->note     = $note ?? array( Rows::class, 'note' );
		$this->printer  = $printer ?? array( Rows::class, 'print_items' );
		$this->line     = $line ?? array( 'WP_CLI', 'line' );
		$this->fail     = $fail ?? array( 'WP_CLI', 'error' );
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
		$format = $this->format( $assoc );
		if ( 'csv' === $format ) {
			$this->error( __( 'Format must be table or json.', 'performant-slow-plugin-finder' ) );
			return;
		}
		$user_id = $this->measurer->administrator( (string) ( $assoc['user'] ?? '' ) );
		if ( 0 === $user_id ) {
			$this->error( __( 'Run this as an administrator: --user=<login>.', 'performant-slow-plugin-finder' ) );
			return;
		}
		$address = Routes::check_address( (string) ( $args[0] ?? '' ) );
		if ( is_wp_error( $address ) ) {
			$this->error( $address->get_error_message() );
			return;
		}

		$run = $this->measurer->run( $address, $user_id );
		if ( null === $run ) {
			$this->error( __( 'No result arrived within 30 seconds. A page cache served this page without running WordPress. Fix: exclude addresses containing `perfslow_run` from the page cache, or clear it and measure again. Or the page failed or redirected. Fix: open the address in a browser and check it loads.', 'performant-slow-plugin-finder' ) );
			return;
		}
		$report = is_array( $run['report'] ?? null ) ? $run['report'] : array();
		if ( 'json' === $format ) {
			$this->print_items( 'json', array_keys( $report ), array( $report ) );
			return;
		}
		$this->print_items( 'table', array_values( Rows::labels() ), Rows::report_rows( $report ) );
		Rows::method_lines( $this->line );
	}

	/**
	 * Lists the addresses with results, or the runs of one address and its latest report.
	 *
	 * ## OPTIONS
	 *
	 * [--address=<path>]
	 * : Show the runs of this address (a path such as /) and the latest report. Not --path: WP-CLI's own.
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
		$given  = $assoc['address'] ?? null;
		$path   = null === $given ? null : (string) $given;
		$runs   = null === $path ? Rows::address_rows( $this->store->paths() ) : $this->store->runs( $path );
		if ( ! $runs ) {
			$this->empty( $format );
		} elseif ( null === $path ) {
			$this->print_items( $format, array( 'path', 'last', 'runs' ), $runs );
		} else {
			$this->runs( $runs, $format );
		}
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
		$this->print_items( $format, Rows::compare_fields(), Rows::compare_rows( $result['rows'] ) );
		if ( 'table' === $format ) {
			Rows::method_lines( $this->line );
		}
	}

	/**
	 * The runs of one address, and in table format the latest run's report below.
	 *
	 * @param array<int, array<string, mixed>> $runs   Newest first.
	 * @param string                           $format Output format.
	 */
	private function runs( array $runs, string $format ): void {
		if ( 'json' === $format ) {
			$this->print_items( 'json', array( 'id', 'time', 'wp', 'version', 'report' ), Rows::run_rows( $runs, true ) );
			return;
		}

		$rows = Rows::run_rows( $runs, false );
		$this->print_items( $format, array( 'id', 'time', 'wp', 'version' ), $rows );
		if ( 'table' !== $format ) {
			return;
		}
		$this->print_items( 'table', array_values( Rows::labels() ), Rows::report_rows( $runs[0]['report'] ?? array() ) );
		Rows::method_lines( $this->line );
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
			call_user_func( $this->note, __( 'No measurements yet.', 'performant-slow-plugin-finder' ) );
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
}
