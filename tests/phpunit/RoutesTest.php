<?php
/**
 * Rest\Routes: measure, runs list and delete (SPEC §9 REST, F1, F5).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Report\RunStore;
use Performant\SlowPluginFinder\Rest\Routes;
use Performant\SlowPluginFinder\Token\Store;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers src/Rest/Routes.php through WP_REST_Server dispatch.
 */
class RoutesTest extends WP_UnitTestCase {

	private const BASE = '/performant-slow-plugin-finder/v1';

	public function set_up(): void {
		parent::set_up();
		// rest_get_server() then builds a fresh server and fires rest_api_init.
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		rest_get_server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
	}

	private function call( string $method, string $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, self::BASE . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	private function token_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_perfslow\_token\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function save_run( string $path, int $time ): void {
		( new RunStore() )->save(
			array(
				'path'    => $path,
				'time'    => $time,
				'wp'      => '6.9',
				'version' => '0.1.0',
				'flags'   => array(),
				'report'  => array(),
			)
		);
	}

	public function test_admin_gets_a_url_with_a_token_that_is_consumed_once() {
		$response = $this->call( 'POST', '/measure', array( 'url' => '/' ) );
		$data     = $response->get_data();
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( '/', $data['path'] );
		$this->assertStringStartsWith( home_url(), $data['url'] );
		$this->assertSame( 1, preg_match( '/perfslow_run=([0-9a-f]{32})\z/', $data['url'], $m ) );
		$this->assertGreaterThan( time(), $data['expires'] );
		$store = new Store();
		$this->assertTrue( $store->consume( $m[1], get_current_user_id() ) );
		$this->assertFalse( $store->consume( $m[1], get_current_user_id() ) );
	}

	public function test_absolute_address_on_this_site_is_accepted_without_fragment() {
		$data = $this->call( 'POST', '/measure', array( 'url' => home_url( '/about/?x=1#top' ) ) )->get_data();
		$this->assertStringNotContainsString( '#', $data['url'] );
		$this->assertSame( '/about/', $data['path'] );
	}

	public function test_other_site_is_refused_and_creates_no_token() {
		$response = $this->call( 'POST', '/measure', array( 'url' => 'https://example.org/' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfslow_not_this_site', $response->get_data()['code'] );
		$this->assertSame( 0, $this->token_rows() );
	}

	public function test_back_end_paths_are_refused() {
		foreach ( array( '/wp-admin/', '/wp-json/', '/wp-login.php', '/wp-cron.php', '/xmlrpc.php', '/a/../wp-admin/', '/%77p-admin/' ) as $path ) {
			$response = $this->call( 'POST', '/measure', array( 'url' => $path ) );
			$this->assertSame( 400, $response->get_status(), $path );
			$this->assertSame( 'perfslow_not_front_end', $response->get_data()['code'], $path );
		}
		$this->assertSame( 0, $this->token_rows() );
	}

	public function test_editor_is_refused_on_all_routes() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'POST', '/measure', array( 'url' => '/' ) )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/runs' )->get_status() );
		$this->assertSame( 403, $this->call( 'DELETE', '/runs', array( 'all' => true ) )->get_status() );
	}

	public function test_logged_out_gets_401() {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/measure', array( 'url' => '/' ) )->get_status() );
		$this->assertSame( 401, $this->call( 'GET', '/runs' )->get_status() );
		$this->assertSame( 401, $this->call( 'DELETE', '/runs', array( 'all' => true ) )->get_status() );
	}

	public function test_site_admin_who_is_not_super_admin_is_refused_on_multisite() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; the single-site run covers the other cases.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 403, $this->call( 'GET', '/runs' )->get_status() );
	}

	public function test_runs_list_paths_newest_first_and_filter_by_since() {
		$this->save_run( '/old', 100 );
		$this->save_run( '/', 200 );
		$this->save_run( '/', 300 );
		$paths = $this->call( 'GET', '/runs' )->get_data();
		$this->assertSame( array( '/', '/old' ), wp_list_pluck( $paths, 'path' ) );
		$this->assertCount( 2, $this->call( 'GET', '/runs', array( 'path' => '/' ) )->get_data() );
		$args  = array(
			'path'  => '/',
			'since' => 300,
		);
		$newer = $this->call( 'GET', '/runs', $args )->get_data();
		$this->assertCount( 1, $newer );
		$this->assertSame( 300, $newer[0]['time'] );
		$this->assertSame( array(), $this->call( 'GET', '/runs', array( 'path' => '/nope' ) )->get_data() );
	}

	public function test_delete_one_then_404_then_all() {
		$this->save_run( '/', 200 );
		$this->save_run( '/b', 100 );
		$response = $this->call( 'DELETE', '/runs', array( 'path' => '/' ) );
		$this->assertSame( 1, $response->get_data()['deleted'] );
		$again = $this->call( 'DELETE', '/runs', array( 'path' => '/' ) );
		$this->assertSame( 404, $again->get_status() );
		$this->assertSame( 'perfslow_path_not_found', $again->get_data()['code'] );
		$this->assertSame( 400, $this->call( 'DELETE', '/runs' )->get_status() );
		$this->call( 'DELETE', '/runs', array( 'all' => true ) );
		$this->assertSame( array(), $this->call( 'GET', '/runs' )->get_data() );
	}

	public function test_overlong_url_is_rejected_by_the_schema() {
		$this->assertSame( 400, $this->call( 'POST', '/measure', array( 'url' => '/' . str_repeat( 'a', 2000 ) ) )->get_status() );
	}

	public function test_check_address_is_public_for_wp_cli() {
		$this->assertIsArray( Routes::check_address( '/x' ) );
		$this->assertWPError( Routes::check_address( 'http://evil.test/' ) );
	}
}
