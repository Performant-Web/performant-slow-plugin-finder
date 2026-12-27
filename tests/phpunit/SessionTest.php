<?php
/**
 * Capture\Session: start, discard and finish one measured request (SPEC §9 #3, §6.3, §6.7).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Capture\HookReader;
use Performant\SlowPluginFinder\Capture\ErrorReader;
use Performant\SlowPluginFinder\Capture\HttpReader;
use Performant\SlowPluginFinder\Capture\Session;
use Performant\SlowPluginFinder\Report\RunStore;
use Performant\SlowPluginFinder\Request\TokenGuard;
use Performant\SlowPluginFinder\Token\Store;
use WP_UnitTestCase;

/**
 * Covers src/Capture/Session.php.
 */
class SessionTest extends WP_UnitTestCase {

	/**
	 * Token used by the tests.
	 */
	private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	/**
	 * Reset state after each test.
	 */
	public function tear_down(): void {
		Session::reset();
		remove_action( 'init', array( TokenGuard::class, 'check' ), 0 );
		TokenGuard::read_request( array() );
		unset( $_SERVER['REQUEST_URI'] );
		parent::tear_down();
	}

	/**
	 * Start a session with a verified guard.
	 */
	private function verified_session(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}
		$token = ( new Store() )->create( get_current_user_id() );
		TokenGuard::read_request( array( TokenGuard::PARAM => $token ) );
		Session::start();
		TokenGuard::check();
		Session::check();
	}

	public function test_no_candidate_adds_no_hook_and_no_query(): void {
		global $wpdb;
		$before = $wpdb->num_queries;
		Session::maybe_start();
		$this->assertSame( 0, $wpdb->num_queries - $before );
		$this->assertFalse( Session::is_active() );
		$this->assertFalse( has_action( 'shutdown', array( Session::class, 'shutdown' ) ) );
		$this->assertFalse( has_action( 'init', array( Session::class, 'check' ) ) );
	}

	public function test_hook_reader_attaches_only_after_the_token_check(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}
		$token = ( new Store() )->create( get_current_user_id() );
		TokenGuard::read_request( array( TokenGuard::PARAM => $token ) );
		Session::start();
		$this->assertFalse( has_action( 'shutdown', array( HookReader::class, 'read' ) ), 'A candidate token is not enough.' );
		TokenGuard::check();
		Session::check();
		$this->assertSame( PHP_INT_MAX - 1, has_action( 'shutdown', array( HookReader::class, 'read' ) ) );
		Session::reset();
		$this->assertFalse( has_action( 'shutdown', array( HookReader::class, 'read' ) ) );
	}

	public function test_refused_guard_discards(): void {
		wp_set_current_user( 0 );
		TokenGuard::read_request( array( TokenGuard::PARAM => self::TOKEN ) );
		Session::start();
		TokenGuard::check();
		Session::check();
		$this->assertSame( 'refused', TokenGuard::state() );
		$this->assertFalse( Session::is_active() );
		$this->assertNull( Session::finish() );
		$this->assertFalse( has_action( 'shutdown', array( Session::class, 'shutdown' ) ) );
	}

	public function test_finish_keeps_path_only(): void {
		$this->verified_session();
		$_SERVER['REQUEST_URI'] = '/shop/?perfslow_run=' . self::TOKEN . '&utm=x#y';
		$this->assertTrue( Session::is_active() );
		$run = Session::finish();
		$this->assertSame( '/shop/', $run['path'] );
		$json = wp_json_encode( $run );
		$this->assertStringNotContainsString( self::TOKEN, $json );
		$this->assertStringNotContainsString( 'perfslow_run', $json );
		$this->assertStringNotContainsString( 'utm', $json );
		$this->assertStringNotContainsString( '?', $json );
	}

	public function test_redirect_discards(): void {
		$this->verified_session();
		apply_filters( 'wp_redirect', 'https://example.org/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->assertNull( Session::finish() );
	}

	public function test_fatal_error_discards(): void {
		$this->verified_session();
		$this->assertNull( Session::finish( array( 'type' => E_ERROR ) ) );
	}

	public function test_rest_request_discards(): void {
		$this->verified_session();
		$this->assertNull( Session::finish( null, true ) );
	}

	public function test_query_saving(): void {
		$this->assertSame( 'ours', Session::query_saving( false, null ) );
		$this->assertSame( 'site', Session::query_saving( true, true ) );
		$this->assertSame( 'off', Session::query_saving( true, false ) );
	}

	public function test_readers_data_and_flags_are_kept(): void {
		$this->verified_session();
		Session::add( 'load', array( 'ms' => 1 ) );
		Session::add( 'bogus', array( 'x' => 1 ) );
		Session::flag( 'queries_not_saved' );
		$run = Session::finish();
		$this->assertSame( array( 'load' => array( 'ms' => 1 ) ), $run['parts'] );
		$this->assertContains( 'queries_not_saved', $run['flags'] );
	}

	/**
	 * WordPress fires `shutdown` with an empty string, not an array: the hooked callback must accept it and store the run.
	 */
	public function test_shutdown_action_with_empty_string_stores_one_run(): void {
		$this->verified_session();
		$_SERVER['REQUEST_URI'] = '/shop/';
		do_action( 'shutdown', '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		$this->assertCount( 1, ( new RunStore() )->runs( '/shop/' ) );
	}

	public function test_shutdown_method_with_empty_string_stores_one_run(): void {
		$this->verified_session();
		$_SERVER['REQUEST_URI'] = '/shop/';
		Session::shutdown( '' );
		$this->assertCount( 1, ( new RunStore() )->runs( '/shop/' ) );
	}

	public function test_http_callbacks_only_while_verified(): void {
		$this->assertFalse( has_filter( 'pre_http_request', array( HttpReader::class, 'mark' ) ) );
		$this->assertFalse( has_action( 'http_api_debug', array( HttpReader::class, 'sent' ) ) );
		$this->verified_session();
		$this->assertNotFalse( has_filter( 'pre_http_request', array( HttpReader::class, 'mark' ) ) );
		$this->assertNotFalse( has_action( 'http_api_debug', array( HttpReader::class, 'sent' ) ) );
		Session::reset();
		$this->assertFalse( has_filter( 'pre_http_request', array( HttpReader::class, 'mark' ) ) );
		$this->assertFalse( has_filter( 'pre_http_request', array( HttpReader::class, 'answered' ) ) );
		$this->assertFalse( has_action( 'http_api_debug', array( HttpReader::class, 'sent' ) ) );
	}

	/**
	 * Whether the handler we would set is the current one: set a probe and see what it replaces.
	 */
	private function our_handler_is_set(): bool {
		$probe = set_error_handler( static function () {} ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Probe.
		restore_error_handler();
		return is_array( $probe ) && ErrorReader::class === $probe[0];
	}

	public function test_error_handler_only_while_verified(): void {
		$this->assertFalse( $this->our_handler_is_set() );
		$this->verified_session();
		$this->assertTrue( $this->our_handler_is_set() );
		Session::reset();
		$this->assertFalse( $this->our_handler_is_set() );
	}
}
