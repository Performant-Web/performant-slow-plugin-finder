<?php
/**
 * Capture\AutoloadReader: autoloaded option names and sizes, never values (SPEC §9 #7, §13, F2, F3).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Capture\AutoloadReader;
use Performant\SlowPluginFinder\Capture\Session;
use WP_UnitTestCase;

/**
 * Covers src/Capture/AutoloadReader.php.
 */
class AutoloadReaderTest extends WP_UnitTestCase {

	const SECRET_OPTION = 'perfslow_secret_fixture';
	const SECRET_VALUE  = 'perfslow-secret-value';
	const MANUAL_OPTION = 'perfslow_manual_fixture';

	public function set_up() {
		parent::set_up();
		Lab::install( 'lab-queries' );
		Lab::load( 'lab-queries' ); // Adds lab_queries_a (100 bytes) and lab_queries_b (200 bytes), autoloaded.
		add_option( self::SECRET_OPTION, self::SECRET_VALUE, '', true );
		add_option( self::MANUAL_OPTION, 'not autoloaded', '', false );
	}

	public function tear_down() {
		Session::reset();
		delete_option( self::SECRET_OPTION );
		delete_option( self::MANUAL_OPTION );
		Lab::remove();
		parent::tear_down();
	}

	/**
	 * Runs the read as shutdown would, then returns the autoload part of the finished run.
	 *
	 * @return array<int, array{name: string, bytes: int}>
	 */
	private function read_and_finish(): array {
		Session::start();
		AutoloadReader::read();
		$run = Session::finish( array(), false );
		$this->assertIsArray( $run );
		return $run['parts']['autoload'];
	}

	/**
	 * Names and sizes by option name, for easy assertions.
	 *
	 * @param array<int, array{name: string, bytes: int}> $rows The autoload part.
	 * @return array<string, int>
	 */
	private function by_name( array $rows ): array {
		$by_name = array();
		foreach ( $rows as $row ) {
			$by_name[ $row['name'] ] = $row['bytes'];
		}
		return $by_name;
	}

	public function test_lists_autoloaded_names_and_sizes_ordered_by_name() {
		$list = $this->read_and_finish();

		$by_name = $this->by_name( $list );
		$this->assertSame( 100, $by_name['lab_queries_a'] ?? null, 'lab_queries_a is 100 bytes.' );
		$this->assertSame( 200, $by_name['lab_queries_b'] ?? null, 'lab_queries_b is 200 bytes.' );

		$names  = array_column( $list, 'name' );
		$sorted = $names;
		sort( $sorted, SORT_STRING );
		$this->assertSame( $sorted, $names, 'The list is ordered by option name.' );
		$this->assertLessThan(
			array_search( 'lab_queries_b', $names, true ),
			array_search( 'lab_queries_a', $names, true ),
			'lab_queries_a comes before lab_queries_b.'
		);
	}

	public function test_never_includes_option_values() {
		$list = $this->read_and_finish();

		$json = wp_json_encode( $list );
		$this->assertStringNotContainsString( self::SECRET_VALUE, (string) $json );
		$this->assertArrayHasKey( self::SECRET_OPTION, $this->by_name( $list ), 'The name itself is listed.' );
		foreach ( $list as $row ) {
			$this->assertSame( array( 'name', 'bytes' ), array_keys( $row ), 'Each row holds only a name and a size.' );
		}
	}

	public function test_read_adds_exactly_one_query() {
		global $wpdb;
		Session::start();
		$before = $wpdb->num_queries;

		AutoloadReader::read();

		$this->assertSame( $before + 1, $wpdb->num_queries );
	}

	public function test_non_autoloaded_option_is_absent() {
		$by_name = $this->by_name( $this->read_and_finish() );

		$this->assertArrayNotHasKey( self::MANUAL_OPTION, $by_name );
	}

	public function test_database_error_flags_the_run_and_adds_no_list() {
		global $wpdb;
		$break = static function () {
			return 'SELECT perfslow_missing_column FROM perfslow_missing_table';
		};
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );

		Session::start();
		AutoloadReader::read();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( false );
		$run = Session::finish( array(), false );

		$this->assertIsArray( $run );
		$this->assertContains( 'autoload_failed', $run['flags'] );
		$this->assertArrayNotHasKey( 'autoload', $run['parts'] );
	}

	public function test_hook_is_registered_only_with_a_session() {
		Session::start();
		$this->assertNotFalse( has_action( 'shutdown', array( AutoloadReader::class, 'read' ) ) );
		Session::reset();
		$this->assertFalse( has_action( 'shutdown', array( AutoloadReader::class, 'read' ) ) );
	}
}
