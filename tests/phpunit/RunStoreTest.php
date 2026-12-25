<?php
/**
 * Report\RunStore: runs per address with caps, path only (SPEC §9 #10, F4, F5, §6.3).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Lifecycle;
use Performant\SlowPluginFinder\Report\RunStore;
use WP_UnitTestCase;

/**
 * Covers src/Report/RunStore.php.
 */
class RunStoreTest extends WP_UnitTestCase {

	private function run_at( string $path, int $time ): array {
		return array(
			'path'    => $path,
			'time'    => $time,
			'wp'      => '6.9',
			'version' => '0.1.0',
			'flags'   => array(),
			'report'  => array( 'total' => 1 ),
		);
	}

	public function test_eleven_runs_keep_ten_and_drop_the_oldest() {
		$store = new RunStore();
		for ( $i = 1; $i <= 11; $i++ ) {
			$store->save( $this->run_at( '/a', 1000 + $i ) );
		}
		$runs = $store->runs( '/a' );
		$this->assertCount( 10, $runs );
		$this->assertSame( 1011, $runs[0]['time'] );
		$this->assertSame( 1002, $runs[9]['time'] );
	}

	public function test_fifty_one_paths_keep_fifty_and_drop_the_oldest_with_its_option() {
		$store = new RunStore();
		for ( $i = 1; $i <= 51; $i++ ) {
			$store->save( $this->run_at( '/p' . $i, 1000 + $i ) );
		}
		$paths = wp_list_pluck( $store->paths(), 'path' );
		$this->assertCount( 50, $paths );
		$this->assertNotContains( '/p1', $paths );
		$this->assertFalse( get_option( Lifecycle::RUN_OPTION_PREFIX . md5( '/p1' ) ) );
		$this->assertSame( '/p51', $paths[0] );
	}

	public function test_run_cap_filter_is_clamped_to_one() {
		$store = new RunStore();
		add_filter( 'perfslow_max_runs', static fn() => 3 );
		for ( $i = 1; $i <= 5; $i++ ) {
			$store->save( $this->run_at( '/a', $i ) );
		}
		$this->assertCount( 3, $store->runs( '/a' ) );
		remove_all_filters( 'perfslow_max_runs' );
		add_filter( 'perfslow_max_runs', static fn() => 0 );
		$store->save( $this->run_at( '/a', 9 ) );
		$this->assertCount( 1, $store->runs( '/a' ) );
	}

	public function test_only_a_bare_path_and_allowlisted_keys_are_stored() {
		$store = new RunStore();
		$token = str_repeat( 'ab', 16 );
		$run   = $this->run_at( '/shop/?perfslow_run=' . $token . '&utm=x#top', 5 );

		$run['cookie'] = 'secret=1';
		$run['ip']     = '203.0.113.9';

		$id = $store->save( $run );

		$this->assertGreaterThan( 0, $id );
		$dump = wp_json_encode( array( get_option( Lifecycle::RUN_OPTION_PREFIX . md5( '/shop/' ) ), get_option( Lifecycle::OPTION_RUNS_INDEX ) ) );
		foreach ( array( '?', 'perfslow_run', $token, 'utm', 'cookie', 'ip', '203.0.113.9', '#' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, str_replace( 'perfslow_run_', '', $dump ), $needle );
		}
		$this->assertSame( '/shop/', $store->get( $id )['path'] );
	}

	public function test_options_are_not_autoloaded_and_deletes_remove_them() {
		global $wpdb;
		$store = new RunStore();
		$store->save( $this->run_at( '/a', 1 ) );
		$store->save( $this->run_at( '/b', 2 ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT option_name, autoload FROM {$wpdb->options} WHERE option_name LIKE 'perfslow\\_run%'" );
		$this->assertCount( 3, $rows );
		foreach ( $rows as $row ) {
			$this->assertNotContains( $row->autoload, array( 'yes', 'on', 'auto', 'auto-on' ), $row->option_name );
		}

		$this->assertSame( 1, $store->delete( '/a' ) );
		$this->assertFalse( get_option( Lifecycle::RUN_OPTION_PREFIX . md5( '/a' ) ) );
		$this->assertSame( 0, $store->delete( '/a' ) );
		$this->assertSame( 1, $store->delete_all() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$left = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'perfslow\\_run\\_%'" );
		$this->assertSame( array(), $left );
		$this->assertSame( array(), $store->paths() );
	}

	public function test_empty_states() {
		$store = new RunStore();
		$this->assertSame( array(), $store->paths() );
		$this->assertSame( array(), $store->runs( '/none' ) );
		$this->assertNull( $store->get( 99 ) );
	}
}
