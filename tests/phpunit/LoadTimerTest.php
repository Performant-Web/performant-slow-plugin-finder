<?php
/**
 * Capture\LoadTimer: the gap before each plugin_loaded, and what was not measured (SPEC §9 #4, F2, F6).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Capture\LoadTimer;
use Performant\SlowPluginFinder\Capture\Session;
use WP_UnitTestCase;

/**
 * Covers src/Capture/LoadTimer.php.
 */
class LoadTimerTest extends WP_UnitTestCase {

	public function tear_down() {
		Session::reset();
		parent::tear_down();
	}

	/**
	 * Start a session whose start mark is 0 ns, as the tests need.
	 */
	private function start_at_zero(): void {
		Session::start();
		// Session::start() takes the real clock; mark() gaps are measured from the registered mark.
		$ref = new \ReflectionProperty( LoadTimer::class, 'last' );
		$ref->setAccessible( true );
		$ref->setValue( null, 0 );
	}

	public function test_gaps_are_recorded_in_order() {
		$this->start_at_zero();
		LoadTimer::mark( '/p/a/a.php', 2000000 );
		LoadTimer::mark( '/p/b/b.php', 5500000 );
		LoadTimer::finish();
		$run = Session::finish( array(), false );
		$this->assertSame(
			array(
				array(
					'file' => '/p/a/a.php',
					'ms'   => 2.0,
				),
				array(
					'file' => '/p/b/b.php',
					'ms'   => 3.5,
				),
			),
			$run['parts']['load']['timed']
		);
	}

	public function test_unmarked_files_are_not_measured_and_mu_plugins_are_timed() {
		$this->start_at_zero();
		LoadTimer::mark( '/p/a/a.php', 1000000 );
		$this->assertSame( array( '/p/b/b.php' ), LoadTimer::not_measured( array( '/p/a/a.php', '/p/b/b.php' ) ) );

		do_action( 'mu_plugin_loaded', '/mu/early.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$files = wp_list_pluck( $this->timed(), 'file' );
		$this->assertContains( '/mu/early.php', $files );
	}

	public function test_not_measured_is_a_list_of_plugin_main_files() {
		// The report and Labeler read not_measured as a plain list of paths, with no per-file ms key.
		$not = LoadTimer::not_measured( array( '/p/a/a.php', '/p/b/b.php', '/p/c/c.php' ) );
		$this->assertSame( array_values( $not ), $not );
		foreach ( $not as $file ) {
			$this->assertStringEndsWith( '.php', $file );
		}
	}

	public function test_inactive_session_adds_nothing_and_no_query() {
		global $wpdb;
		Session::reset();
		$before = $wpdb->num_queries;
		do_action( 'plugin_loaded', '/p/a/a.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$this->assertSame( $before, $wpdb->num_queries );
		LoadTimer::unregister();
		$this->assertSame( array(), LoadTimer::not_measured( array() ) );
		$this->assertNull( Session::run() );
		$this->assertSame( array(), $this->timed() );
	}

	/**
	 * The timed list as stored in memory.
	 *
	 * @return array<int, array{file: string, ms: float}>
	 */
	private function timed(): array {
		$ref = new \ReflectionProperty( LoadTimer::class, 'timed' );
		$ref->setAccessible( true );
		return $ref->getValue();
	}
}
