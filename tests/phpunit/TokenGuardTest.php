<?php
/**
 * Request\TokenGuard: free format check, token and capability check at init (SPEC §9 #1, F7, F8).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Request\TokenGuard;
use Performant\SlowPluginFinder\Token\Store;
use WP_UnitTestCase;

/**
 * Covers src/Request/TokenGuard.php.
 */
class TokenGuardTest extends WP_UnitTestCase {

	/**
	 * Remove the init callback and reset state after each test.
	 */
	public function tear_down(): void {
		remove_action( 'init', array( TokenGuard::class, 'check' ), 0 );
		TokenGuard::read_request( array() );
		parent::tear_down();
	}

	/**
	 * Queries run by a callable.
	 *
	 * @param callable $work Work to measure.
	 * @return int
	 */
	private function queries( callable $work ): int {
		global $wpdb;
		$before = $wpdb->num_queries;
		$work();
		return $wpdb->num_queries - $before;
	}

	/**
	 * Run the guard for a token as the current user; returns query count.
	 *
	 * @param mixed $value Parameter value.
	 * @return int
	 */
	private function run_guard( $value ): int {
		return $this->queries(
			function () use ( $value ) {
				TokenGuard::read_request( array( TokenGuard::PARAM => $value ) );
				TokenGuard::check();
			}
		);
	}

	public function test_no_parameter_costs_nothing(): void {
		$queries = $this->queries(
			function () {
				TokenGuard::read_request( array() );
			}
		);
		$this->assertSame( 0, $queries );
		$this->assertSame( 'none', TokenGuard::state() );
		$this->assertFalse( has_action( 'init', array( TokenGuard::class, 'check' ) ) );
	}

	public function test_malformed_values_are_ignored(): void {
		foreach ( array( 'abc', str_repeat( 'a', 31 ), str_repeat( 'a', 33 ), str_repeat( 'A', 32 ), array( str_repeat( 'a', 32 ) ) ) as $value ) {
			$this->assertSame( 0, $this->run_guard( $value ) );
			$this->assertSame( 'none', TokenGuard::state() );
			$this->assertNull( TokenGuard::candidate() );
			$this->assertFalse( has_action( 'init', array( TokenGuard::class, 'check' ) ) );
		}
	}

	public function test_unknown_token_as_admin_is_refused_with_at_most_one_query(): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		// Warm what WordPress loads on first use (capabilities, salts) so only our queries are counted.
		current_user_can( 'manage_options' );
		wp_salt( 'auth' );
		$rows    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test.
		$queries = $this->run_guard( str_repeat( 'a', 32 ) );

		$this->assertSame( 'refused', TokenGuard::state() );
		$this->assertLessThanOrEqual( 1, $queries );
		$this->assertSame( $rows, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test.
	}

	public function test_visitor_and_editor_are_refused_without_queries_and_token_survives(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$token = ( new Store() )->create( $admin );

		wp_set_current_user( 0 );
		$this->assertSame( 0, $this->run_guard( $token ) );
		$this->assertSame( 'refused', TokenGuard::state() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 0, $this->run_guard( $token ) );
		$this->assertSame( 'refused', TokenGuard::state() );

		$this->assertTrue( ( new Store() )->consume( $token, $admin ) );
	}

	public function test_valid_token_verifies_once(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$token = ( new Store() )->create( $admin );

		$this->run_guard( $token );
		$this->assertSame( 'verified', TokenGuard::state() );

		remove_action( 'init', array( TokenGuard::class, 'check' ), 0 );
		$this->run_guard( $token );
		$this->assertSame( 'refused', TokenGuard::state() );
	}

	public function test_site_admin_who_is_not_super_admin_is_refused_on_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$token = ( new Store() )->create( $admin );

		$this->assertSame( 0, $this->run_guard( $token ) );
		$this->assertSame( 'refused', TokenGuard::state() );
	}
}
