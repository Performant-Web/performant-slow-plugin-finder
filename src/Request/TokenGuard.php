<?php
/**
 * Decides whether this request carries a valid measurement token (SPEC §9 #1, F7, F8, §6.1, §6.5).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Request;

use Performant\SlowPluginFinder\Token\Store;

/**
 * Zero cost on a request without the parameter: no query, no hook, no output. Never stores or prints the token.
 */
final class TokenGuard {

	/**
	 * Query parameter that carries the token.
	 */
	public const PARAM = 'perfslow_run';

	/**
	 * One of none, pending, verified, refused.
	 *
	 * @var string
	 */
	private static $state = 'none';

	/**
	 * The well-formed token of this request, if any.
	 *
	 * @var string|null
	 */
	private static $candidate = null;

	/**
	 * Read the parameter and check its format. Adds one `init` callback only when a candidate exists.
	 *
	 * @param array<string, mixed>|null $query Query values; defaults to $_GET. Injected for tests.
	 * @return void
	 */
	public static function read_request( ?array $query = null ): void {
		self::$state     = 'none';
		self::$candidate = null;

		// v0.1 measures front-end addresses only (SPEC §7).
		if ( self::is_excluded_context() ) {
			return;
		}

		$query = $query ?? $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The token is the credential, checked at init.
		if ( ! isset( $query[ self::PARAM ] ) || ! is_string( $query[ self::PARAM ] ) ) {
			return;
		}
		if ( ! preg_match( '/\A[0-9a-f]{32}\z/', $query[ self::PARAM ] ) ) {
			return;
		}

		self::$candidate = $query[ self::PARAM ];
		self::$state     = 'pending';
		add_action( 'init', array( self::class, 'check' ), 0 );
	}

	/**
	 * The well-formed token, or null.
	 *
	 * @return string|null
	 */
	public static function candidate(): ?string {
		return self::$candidate;
	}

	/**
	 * One of none, pending, verified, refused.
	 *
	 * @return string
	 */
	public static function state(): string {
		return self::$state;
	}

	/**
	 * Confirm the user and consume the token. Silent on failure (F7). Hooked on `init` at priority 0.
	 *
	 * @return void
	 */
	public static function check(): void {
		if ( 'pending' !== self::$state || null === self::$candidate ) {
			return;
		}

		$token           = self::$candidate;
		self::$candidate = null; // The token is not kept once checked.
		self::$state     = 'refused';

		// Refuse before any query of ours (F1, Must never 5).
		if ( ! is_user_logged_in() ) {
			return;
		}
		$allowed = is_multisite() ? is_super_admin() : current_user_can( 'manage_options' );
		if ( ! $allowed ) {
			return;
		}

		if ( ( new Store() )->consume( $token, get_current_user_id() ) ) {
			self::$state = 'verified';
		}
	}

	/**
	 * Admin, AJAX, cron and WP-CLI requests are never measured.
	 *
	 * @return bool
	 */
	private static function is_excluded_context(): bool {
		return is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
	}
}
