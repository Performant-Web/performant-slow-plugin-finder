<?php
/**
 * Report\Comparer: two runs of one address side by side (SPEC §9 #11, F4).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Report\Comparer;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers src/Report/Comparer.php.
 */
class ComparerTest extends WP_UnitTestCase {

	private function make_row( string $slug, array $values = array() ): array {
		return array_merge(
			array(
				'kind'           => 'plugin',
				'slug'           => $slug,
				'name'           => $slug,
				'version'        => '1.0',
				'queries'        => 0,
				'query_ms'       => 0.0,
				'load_ms'        => 0.0,
				'scripts'        => 0,
				'styles'         => 0,
				'autoload_bytes' => 0,
				'shared_stack'   => 0,
			),
			$values
		);
	}

	private function make_run( int $id, int $time, string $path, array $rows ): array {
		return array(
			'id'      => $id,
			'path'    => $path,
			'time'    => $time,
			'wp'      => '6.9',
			'version' => '0.1.0',
			'flags'   => array(),
			'report'  => array(
				'rows'                   => $rows,
				'own_queries'            => 0,
				'autoload_unknown_bytes' => 0,
				'methods'                => array(),
			),
		);
	}

	private function values( int $queries, float $query_ms ): array {
		return array(
			'queries'  => $queries,
			'query_ms' => $query_ms,
		);
	}

	public function test_two_runs_of_one_address_show_both_values_and_the_difference() {
		$older = $this->make_run( 1, 1000, '/', array( $this->make_row( 'lab-queries', $this->values( 7, 1.5 ) ) ) );
		$newer = $this->make_run( 2, 2000, '/', array( $this->make_row( 'lab-queries', $this->values( 9, 2.25 ) ) ) );

		$result = Comparer::compare( $older, $newer );

		$this->assertIsArray( $result );
		$row = $result['rows'][0];
		$this->assertSame( 7, $row['queries']['before'] );
		$this->assertSame( 9, $row['queries']['after'] );
		$this->assertSame( 2, $row['queries']['diff'] );
		$this->assertSame( 0.75, $row['query_ms']['diff'] );
		$this->assertNull( $row['not_active'] );
		$this->assertSame( 1, $result['before']['id'] );
		$this->assertSame( 2, $result['after']['id'] );
	}

	public function test_the_older_run_is_before_whatever_the_argument_order() {
		$older = $this->make_run( 1, 1000, '/', array( $this->make_row( 'lab-queries', array( 'queries' => 7 ) ) ) );
		$newer = $this->make_run( 2, 2000, '/', array( $this->make_row( 'lab-queries', array( 'queries' => 9 ) ) ) );

		$this->assertSame( Comparer::compare( $older, $newer ), Comparer::compare( $newer, $older ) );
	}

	public function test_a_plugin_in_only_the_newer_run_is_not_active_before_not_zero() {
		$older = $this->make_run( 1, 1000, '/', array( $this->make_row( 'lab-queries', array( 'queries' => 7 ) ) ) );
		$newer = $this->make_run(
			2,
			2000,
			'/',
			array(
				$this->make_row( 'lab-queries', array( 'queries' => 7 ) ),
				$this->make_row(
					'lab-new',
					array(
						'queries' => 3,
						'load_ms' => 4.0,
					)
				),
			)
		);

		$result = Comparer::compare( $older, $newer );

		$row = $this->find_row( $result, 'lab-new' );
		$this->assertSame( 'before', $row['not_active'] );
		$this->assertNull( $row['queries']['before'] );
		$this->assertSame( 3, $row['queries']['after'] );
		$this->assertNull( $row['queries']['diff'] );
		$this->assertNull( $row['load_ms']['before'] );
		$this->assertNull( $row['load_ms']['diff'] );
	}

	public function test_a_plugin_in_only_the_older_run_is_not_active_after() {
		$older = $this->make_run(
			1,
			1000,
			'/',
			array( $this->make_row( 'lab-queries', array( 'queries' => 7 ) ), $this->make_row( 'lab-gone', array( 'queries' => 2 ) ) )
		);
		$newer = $this->make_run( 2, 2000, '/', array( $this->make_row( 'lab-queries', array( 'queries' => 7 ) ) ) );

		$row = $this->find_row( Comparer::compare( $older, $newer ), 'lab-gone' );
		$this->assertSame( 'after', $row['not_active'] );
		$this->assertSame( 2, $row['queries']['before'] );
		$this->assertNull( $row['queries']['after'] );
		$this->assertNull( $row['queries']['diff'] );
	}

	public function test_a_load_time_not_measured_on_one_side_gives_no_difference() {
		$older = $this->make_run( 1, 1000, '/', array( $this->make_row( 'lab-queries', array( 'load_ms' => null ) ) ) );
		$newer = $this->make_run( 2, 2000, '/', array( $this->make_row( 'lab-queries', array( 'load_ms' => 5.0 ) ) ) );

		$row = $this->find_row( Comparer::compare( $older, $newer ), 'lab-queries' );
		$this->assertNull( $row['load_ms']['before'] );
		$this->assertSame( 5.0, $row['load_ms']['after'] );
		$this->assertNull( $row['load_ms']['diff'] );
	}

	public function test_runs_of_different_addresses_are_an_error() {
		$home = $this->make_run( 1, 1000, '/', array() );
		$shop = $this->make_run( 2, 2000, '/shop/', array() );

		$result = Comparer::compare( $home, $shop );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfslow_compare_paths', $result->get_error_code() );
	}

	public function test_an_empty_report_is_a_run_with_no_rows() {
		$older = array(
			'id'   => 1,
			'path' => '/',
			'time' => 1000,
		);
		$newer = $this->make_run( 2, 2000, '/', array( $this->make_row( 'lab-queries', array( 'queries' => 4 ) ) ) );

		$result = Comparer::compare( $older, $newer );

		$this->assertIsArray( $result );
		$this->assertSame( 'before', $this->find_row( $result, 'lab-queries' )['not_active'] );
	}

	public function test_rows_keep_the_labeler_order_with_code_by_slug_first() {
		$older = $this->make_run(
			1,
			1000,
			'/',
			array(
				$this->make_row( 'lab-zeta' ),
				$this->make_row( 'lab-alpha' ),
				$this->make_row( 'twentytwentyfive', array( 'kind' => 'theme' ) ),
				$this->make_row( 'core', array( 'kind' => 'core' ) ),
			)
		);
		$newer = $this->make_run( 2, 2000, '/', array( $this->make_row( 'lab-mid' ) ) );

		$slugs = array_column( Comparer::compare( $older, $newer )['rows'], 'slug' );

		$this->assertSame( array( 'lab-alpha', 'lab-mid', 'lab-zeta', 'twentytwentyfive', 'core' ), $slugs );
	}

	private function find_row( array $result, string $slug ): array {
		foreach ( $result['rows'] as $row ) {
			if ( $slug === $row['slug'] ) {
				return $row;
			}
		}
		$this->fail( "No row {$slug}" );
	}
}
