<?php
/**
 * Token\Store: one-time, user-bound, five-minute tokens stored only as a hash (SPEC §6.8, §13, F7, F8).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Token\Store;
use WP_UnitTestCase;

/**
 * Covers src/Token/Store.php. The clock is moved by hand so the five-minute limit is tested without sleeping.
 */
class TokenStoreTest extends WP_UnitTestCase {

	/**
	 * The fake clock, in Unix seconds.
	 *
	 * @var int
	 */
	private $now = 1700000000;

	/**
	 * A store that reads the fake clock.
	 *
	 * @return Store
	 */
	private function store(): Store {
		return new Store(
			function (): int {
				return $this->now;
			}
		);
	}

	/**
	 * Number of options rows whose name or value contains the given text.
	 *
	 * @param string $needle Text to look for.
	 * @return int
	 */
	private function option_rows_containing( string $needle ): int {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $needle ) . '%';
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_value LIKE %s", $like, $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is trusted; reads the options table directly.
	}

	public function test_created_token_is_32_lowercase_hex_and_is_not_stored(): void {
		$token = $this->store()->create( 1 );

		$this->assertMatchesRegularExpression( '/\A[0-9a-f]{32}\z/', $token );
		$this->assertSame( 0, $this->option_rows_containing( $token ) );
	}

	public function test_token_is_stored_as_a_pair_of_rows_with_the_expiry_time(): void {
		global $wpdb;
		$token = $this->store()->create( 1 );

		$hash   = hash_hmac( 'sha256', $token . '|1', wp_salt( 'auth' ) );
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", '_transient_perfslow_token_' . $hash ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is trusted; reads the options table directly.
		$expiry = (string) ( $this->now + Store::TTL );

		$this->assertNotNull( $row );
		$this->assertSame( $expiry, $row->option_value );
		$this->assertSame( 'no', $row->autoload );

		$timeouts = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", '_transient_timeout_perfslow_token_' . $hash, $expiry ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is trusted; reads the options table directly.
		$this->assertSame( 1, (int) $timeouts );
	}

	public function test_token_works_once_for_the_same_user(): void {
		$store = $this->store();
		$token = $store->create( 1 );

		$this->assertTrue( $store->consume( $token, 1 ) );
		$this->assertFalse( $store->consume( $token, 1 ) );
	}

	public function test_token_fails_after_five_minutes(): void {
		$store = $this->store();
		$token = $store->create( 1 );

		$this->now += 301;

		$this->assertFalse( $store->consume( $token, 1 ) );
	}

	public function test_other_user_cannot_consume_and_the_owner_still_can(): void {
		$store = $this->store();
		$token = $store->create( 1 );

		$this->assertFalse( $store->consume( $token, 2 ) );
		$this->assertTrue( $store->consume( $token, 1 ) );
	}

	public function test_malformed_tokens_cost_no_query(): void {
		global $wpdb;
		$store = $this->store();
		$valid = $store->create( 1 );

		foreach ( array( 'abc', str_repeat( 'a', 33 ), strtoupper( $valid ) ) as $bad ) {
			$before = $wpdb->num_queries;
			$this->assertFalse( $store->consume( $bad, 1 ) );
			$this->assertSame( 0, $wpdb->num_queries - $before, "Malformed token '$bad' made a query." );
		}
	}

	public function test_well_formed_unknown_token_costs_exactly_one_query(): void {
		global $wpdb;
		$store = $this->store();

		$before = $wpdb->num_queries;
		$this->assertFalse( $store->consume( str_repeat( '0', 32 ), 1 ) );
		$this->assertSame( 1, $wpdb->num_queries - $before );
	}

	public function test_successful_consume_removes_both_rows(): void {
		global $wpdb;
		$store = $this->store();
		$token = $store->create( 1 );
		$count = function (): int {
			global $wpdb;
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%perfslow\\_token\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed string.
		};

		$this->assertSame( 2, $count() );
		$this->assertTrue( $store->consume( $token, 1 ) );
		$this->assertSame( 0, $count() );
	}

	public function test_valid_consume_costs_one_query_and_a_second_consume_fails(): void {
		global $wpdb;
		$store = $this->store();
		$token = $store->create( 1 );

		$before = $wpdb->num_queries;
		$this->assertTrue( $store->consume( $token, 1 ) );
		$this->assertSame( 1, $wpdb->num_queries - $before );
		$this->assertFalse( $store->consume( $token, 1 ) );
	}

	public function test_wrong_token_costs_one_query_and_removes_nothing(): void {
		global $wpdb;
		$store = $this->store();
		$token = $store->create( 1 );

		$before = $wpdb->num_queries;
		$this->assertFalse( $store->consume( $token, 2 ) );
		$this->assertSame( 1, $wpdb->num_queries - $before );
		$this->assertTrue( $store->consume( $token, 1 ), 'The real token is untouched.' );
	}
}
