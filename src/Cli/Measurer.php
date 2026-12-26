<?php
/**
 * The request behind `wp slow-plugin-finder measure` (SPEC §9 #16, F9).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Cli;

use Performant\SlowPluginFinder\Report\RunStore;
use Performant\SlowPluginFinder\Request\TokenGuard;
use Performant\SlowPluginFinder\Token\Store;

/**
 * Picks the administrator, requests one address of this site with a one-use token and a 5-minute
 * cookie that is never stored or printed, and waits for the run to be stored.
 */
final class Measurer {

	/**
	 * Stored results.
	 *
	 * @var RunStore
	 */
	private RunStore $store;

	/**
	 * Seconds to wait for the run (F7: 30).
	 *
	 * @var int
	 */
	private int $wait;

	/**
	 * Set up.
	 *
	 * @param RunStore $store Results.
	 * @param int      $wait  Seconds to wait for the run.
	 */
	public function __construct( RunStore $store, int $wait ) {
		$this->store = $store;
		$this->wait  = $wait;
	}

	/**
	 * The user who passes the screen's rule.
	 *
	 * @param string $given Value of --user as code passes it; '' for the current user (WP-CLI sets it).
	 * @return int User id, or 0 when that user is not an administrator.
	 */
	public function administrator( string $given ): int {
		$user = '' === $given ? wp_get_current_user() : ( ctype_digit( $given ) ? get_user_by( 'id', (int) $given ) : get_user_by( 'login', $given ) );
		$user = $user && $user->exists() ? $user : false;
		$ok   = $user && ( is_multisite() ? is_super_admin( $user->ID ) : user_can( $user, 'manage_options' ) );
		return $ok ? (int) $user->ID : 0;
	}

	/**
	 * Requests the address and returns the run it stored, or null.
	 *
	 * @param array<string, mixed> $address Result of Routes::check_address().
	 * @param int                  $user_id Administrator.
	 * @return array<string, mixed>|null
	 */
	public function run( array $address, int $user_id ): ?array {
		$start = time();
		$url   = add_query_arg( TokenGuard::PARAM, ( new Store() )->create( $user_id ), $address['url'] );
		wp_remote_get(
			$url,
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
				'cookies'     => array( constant( 'LOGGED_IN_COOKIE' ) => wp_generate_auth_cookie( $user_id, time() + Store::TTL, 'logged_in' ) ),
			)
		);
		return $this->await( $address['path'], $start );
	}

	/**
	 * The newest run of the address stored at or after the start, waiting up to the limit.
	 *
	 * @param string $path  Stored path.
	 * @param int    $start Unix time the request was made.
	 * @return array<string, mixed>|null
	 */
	private function await( string $path, int $start ): ?array {
		$deadline = time() + $this->wait;
		do {
			foreach ( $this->store->runs( $path ) as $run ) {
				if ( (int) $run['time'] >= $start ) {
					return $run;
				}
			}
			if ( $this->wait > 0 ) {
				sleep( 1 );
			}
		} while ( time() < $deadline );
		return null;
	}
}
