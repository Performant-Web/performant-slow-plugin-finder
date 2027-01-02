<?php
/**
 * A measured request end to end: guard, session, readers, labeler and run store (SPEC §9, §10, F1, F7).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Capture\AutoloadReader;
use Performant\SlowPluginFinder\Capture\QueryReader;
use Performant\SlowPluginFinder\Capture\Session;
use Performant\SlowPluginFinder\Report\RunStore;
use Performant\SlowPluginFinder\Request\TokenGuard;
use Performant\SlowPluginFinder\Token\Store;
use WP_UnitTestCase;

/**
 * Covers Session::shutdown() storing the labelled run.
 */
class MeasuredRequestTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_all_actions( 'template_redirect' );
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Start each test with empty queues.
		$GLOBALS['wp_styles']  = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Start each test with empty queues.
		if ( is_multisite() ) {
			wp_get_active_network_plugins();
		}
		$_SERVER['REQUEST_URI'] = '/';
	}

	public function tear_down() {
		Session::reset();
		Lab::remove();
		remove_action( 'init', array( TokenGuard::class, 'check' ), 0 );
		TokenGuard::read_request( array() );
		unset( $_SERVER['REQUEST_URI'], $_GET[ TokenGuard::PARAM ] );
		parent::tear_down();
	}

	/**
	 * Run the request's hooks in order. The shutdown callback is called directly, as PHP would at the end.
	 *
	 * @param string $mode ok, expired, reused, redirect or fatal.
	 */
	private function request( string $mode ): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}
		Lab::install( 'lab-queries' );
		Lab::load( 'lab-queries' );
		update_option( 'active_plugins', array( 'lab-queries/lab-queries.php' ) );
		// For the measuring admin, core's admin bar builds the script and style registries at template_redirect
		// priority 0, before any plugin; set_up() removed that hook. Left to the lab's first enqueue, the build's
		// one-time queries (nonce salts, among others) would count as lab-queries', and how many depends on the
		// WordPress version and on the tests that ran before: 8 on WordPress 6.8, 9 for this class alone on 7.2.
		wp_scripts();
		wp_styles();

		$now   = time();
		$store = new Store( fn() => 'expired' === $mode ? $now - 1000 : $now );
		$token = $store->create( $user );
		if ( 'reused' === $mode ) {
			$this->assertTrue( $store->consume( $token, $user ) );
		}

		global $wpdb;
		$wpdb->queries             = array();
		$_GET[ TokenGuard::PARAM ] = $token; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Simulates the request.
		Session::maybe_start();
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		ob_start();
		wp_head();
		wp_footer();
		ob_end_clean();
		if ( 'redirect' === $mode ) {
			apply_filters( 'wp_redirect', '/elsewhere' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		}
		// The readers run at shutdown before Session, in this order.
		QueryReader::read();
		AutoloadReader::read();
		Session::shutdown( 'fatal' === $mode ? array( 'type' => E_ERROR ) : null );
	}

	public function test_valid_token_stores_a_labelled_run_within_budget(): void {
		$this->request( 'ok' );

		$runs = ( new RunStore() )->runs( '/' );
		$this->assertCount( 1, $runs );
		$rows = array();
		foreach ( $runs[0]['report']['rows'] as $row ) {
			$rows[ $row['kind'] . '|' . $row['slug'] ] = $row;
		}
		$this->assertSame( 7, $rows['plugin|lab-queries']['queries'] );
		$this->assertLessThanOrEqual( 2, $runs[0]['report']['own_queries'] );
		$this->assertArrayNotHasKey( 'parts', $runs[0] );
	}

	/**
	 * A discarded request leaves no run.
	 *
	 * @dataProvider provide_unstored
	 *
	 * @param string $mode Request mode.
	 */
	public function test_discarded_requests_store_nothing( string $mode ): void {
		$this->request( $mode );
		$this->assertSame( array(), ( new RunStore() )->runs( '/' ) );
	}

	/**
	 * Request modes that must store nothing.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function provide_unstored(): array {
		return array(
			'expired token' => array( 'expired' ),
			'reused token'  => array( 'reused' ),
			'redirect'      => array( 'redirect' ),
			'fatal error'   => array( 'fatal' ),
		);
	}
}
