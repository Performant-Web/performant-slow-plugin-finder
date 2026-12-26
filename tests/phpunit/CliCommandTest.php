<?php
/**
 * Cli\Command: list and compare print what the screen shows (SPEC §9 #14, F9).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Cli\Command;
use Performant\SlowPluginFinder\Report\RunStore;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Covers src/Cli/Command.php with captured output.
 */
class CliCommandTest extends WP_UnitTestCase {

	/**
	 * Printed items: format, fields, rows.
	 *
	 * @var array
	 */
	private $printed = array();

	/**
	 * Printed lines.
	 *
	 * @var string[]
	 */
	private $lines = array();

	private function command(): Command {
		return new Command(
			new RunStore(),
			function ( $format, $fields, $rows ) {
				$this->printed[] = array( $format, $fields, $rows );
			},
			function ( $line ) {
				$this->lines[] = $line;
			},
			function ( $message ) {
				throw new RuntimeException( esc_html( $message ) ); // Stands in for WP_CLI::error() and its exit 1.
			}
		);
	}

	private function row( string $kind, string $slug, int $queries, string $name = '' ): array {
		return array(
			'kind'    => $kind,
			'slug'    => $slug,
			'name'    => $name,
			'queries' => $queries,
		);
	}

	private function run_of( string $path, int $time, int $queries, array $extra = array() ): int {
		$rows = array_merge(
			array(
				array(
					'kind'    => 'plugin',
					'slug'    => 'lab-queries',
					'name'    => 'Lab Queries',
					'queries' => $queries,
				),
			),
			$extra
		);
		return ( new RunStore() )->save(
			array(
				'path'    => $path,
				'time'    => $time,
				'wp'      => '6.9',
				'version' => '0.1.0',
				'report'  => array(
					'rows'    => $rows,
					'methods' => Labeler::METHODS,
				),
			)
		);
	}

	public function test_list_prints_paths_by_last_measured_descending() {
		$this->run_of( '/old', 1000, 1 );
		$this->run_of( '/new', 2000, 1 );
		$this->run_of( '/new', 3000, 1 );
		$this->command()->list_( array(), array() );

		$this->assertSame( 'table', $this->printed[0][0] );
		$this->assertSame( array( '/new', '/old' ), wp_list_pluck( $this->printed[0][2], 'path' ) );
		$this->assertSame( 2, $this->printed[0][2][0]['runs'] );
		$this->assertSame( wp_date( 'Y-m-d H:i:s', 3000 ), $this->printed[0][2][0]['last'] );
	}

	public function test_list_with_path_json_gives_runs_newest_first_with_report_keys() {
		$first  = $this->run_of( '/', 1000, 1 );
		$second = $this->run_of( '/', 2000, 1 );
		$this->command()->list_(
			array(),
			array(
				'path'   => '/',
				'format' => 'json',
			)
		);

		$this->assertSame( 'json', $this->printed[0][0] );
		$this->assertSame( array( $second, $first ), wp_list_pluck( $this->printed[0][2], 'id' ) );
		$this->assertArrayHasKey( 'rows', $this->printed[0][2][0]['report'] );
		$this->assertSame( Labeler::METHODS, $this->printed[0][2][0]['report']['methods'] );
	}

	public function test_list_with_path_table_prints_latest_report_and_method_lines() {
		$this->run_of( '/', 1000, 5, array( $this->row( 'core', 'core', 2 ) ) );
		$this->command()->list_( array(), array( 'path' => '/' ) );

		$this->assertCount( 2, $this->printed );
		$this->assertContains( 'WordPress core', wp_list_pluck( $this->printed[1][2], 'Plugin' ) );
		$this->assertContains( 'n/a', wp_list_pluck( $this->printed[1][2], 'Load time (ms)' ) );
		$this->assertContains( 'not measured: install the early loader', wp_list_pluck( $this->printed[1][2], 'Load time (ms)' ) );
		foreach ( Labeler::METHODS as $key ) {
			$this->assertContains( Labeler::method_text( $key ), $this->lines );
		}
	}

	public function test_empty_list_in_json_is_an_empty_array() {
		$this->command()->list_( array(), array( 'format' => 'json' ) );
		$this->assertSame( array( array( 'json', array(), array() ) ), $this->printed );
	}

	public function test_compare_prints_before_after_difference_and_not_active() {
		$one = $this->run_of( '/', 1000, 7 );
		$two = $this->run_of( '/', 2000, 9, array( $this->row( 'plugin', 'new-one', 3, 'New One' ) ) );
		$this->command()->compare( array( (string) $one, (string) $two ), array() );

		$rows = array_column( $this->printed[0][2], null, 'Plugin' );
		$this->assertSame( '7 → 9 +2', $rows['Lab Queries']['Queries'] );
		$this->assertSame( 'not active → 3', $rows['New One']['Queries'] );
		$this->assertSame( array( 'Plugin', 'Queries', 'Query time (ms)', 'Load time (ms)', 'Scripts', 'Styles', 'Autoloaded (bytes)' ), $this->printed[0][1] );
		$this->assertContains( Labeler::method_text( 'call_stack' ), $this->lines );
	}

	public function test_compare_json_keeps_the_comparers_keys() {
		$one = $this->run_of( '/', 1000, 7 );
		$two = $this->run_of( '/', 2000, 9 );
		$this->command()->compare( array( $one, $two ), array( 'format' => 'json' ) );

		$result = $this->printed[0][2][0];
		$this->assertSame( 7, $result['rows'][0]['queries']['before'] );
		$this->assertSame( 2, $result['rows'][0]['queries']['diff'] );
		$this->assertSame( Labeler::METHODS, $result['methods'] );
	}

	public function test_unknown_run_is_an_error() {
		$one = $this->run_of( '/', 1000, 7 );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Run 4242 not found.' );
		$this->command()->compare( array( $one, 4242 ), array() );
	}

	public function test_runs_of_two_addresses_are_an_error() {
		$one = $this->run_of( '/a', 1000, 7 );
		$two = $this->run_of( '/b', 2000, 9 );
		$this->expectException( RuntimeException::class );
		$this->command()->compare( array( $one, $two ), array() );
	}

	public function test_bad_format_is_an_error() {
		$this->expectException( RuntimeException::class );
		$this->command()->list_( array(), array( 'format' => 'yaml' ) );
	}
}
