<?php
/**
 * One-time, user-bound, five-minute tokens for a measured request (SPEC §6.8, §9, §13).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Token;

/**
 * Stores only a keyed hash of each token, in the options table in the transient format. The rows are written
 * and read with $wpdb, not the Transients API, so a persistent object cache cannot keep a consumed token alive.
 */
final class Store {

	/**
	 * Seconds a token stays valid after it is created (SPEC §6.8).
	 */
	public const TTL = 300;

	/**
	 * Option-name prefix for the token rows, as the Lifecycle registry lists it.
	 */
	private const PREFIX = '_transient_perfslow_token_';

	/**
	 * Returns the current Unix time. Injected so tests can move time.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param callable|null $clock Returns the current Unix time in seconds; defaults to time().
	 */
	public function __construct( ?callable $clock = null ) {
		$this->clock = $clock ?? 'time';
	}

	/**
	 * Create a token for one user. Returns it once; only its hash is kept.
	 *
	 * @param int $user_id The user the token belongs to.
	 * @return string 32 lowercase hexadecimal characters.
	 */
	public function create( int $user_id ): string {
		global $wpdb;

		$token  = bin2hex( random_bytes( 16 ) );
		$hash   = $this->hash( $token, $user_id );
		$expiry = (string) ( $this->now() + self::TTL );

		// A failed insert leaves no row, so the token simply never consumes; nothing else depends on it.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transient-format rows, see class doc.
			$wpdb->options,
			array(
				'option_name'  => self::PREFIX . $hash,
				'option_value' => $expiry,
				'autoload'     => 'no',
			)
		);
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transient-format rows, see class doc.
			$wpdb->options,
			array(
				'option_name'  => '_transient_timeout_perfslow_token_' . $hash,
				'option_value' => $expiry,
				'autoload'     => 'no',
			)
		);

		return $token;
	}

	/**
	 * Use a token once. It succeeds only for the user it was made for, and only within the TTL.
	 *
	 * @param string $token   The token the visitor sent.
	 * @param int    $user_id The user asking.
	 * @return bool True when the token was valid and is now used up.
	 */
	public function consume( string $token, int $user_id ): bool {
		// Malformed input cannot be a token we issued, so it costs no query.
		if ( ! preg_match( '/\A[0-9a-f]{32}\z/', $token ) ) {
			return false;
		}

		$hash = $this->hash( $token, $user_id );
		if ( ! $this->delete_live_row( $hash ) ) {
			return false;
		}

		global $wpdb;
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transient-format rows, see class doc.
			$wpdb->options,
			array( 'option_name' => '_transient_timeout_perfslow_token_' . $hash )
		);

		return true;
	}

	/**
	 * Delete the token row only if it has not expired. One atomic query, so two requests cannot both win.
	 *
	 * @param string $hash The token's hash.
	 * @return bool True when exactly one live row was deleted.
	 */
	private function delete_live_row( string $hash ): bool {
		global $wpdb;

		$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One atomic DELETE, see class doc.
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) >= %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is trusted.
				self::PREFIX . $hash,
				$this->now()
			)
		);

		return 1 === $deleted;
	}

	/**
	 * Keyed hash of a token, tied to its user, so a different user's token simply has no row.
	 *
	 * @param string $token   The token.
	 * @param int    $user_id The user.
	 * @return string
	 */
	private function hash( string $token, int $user_id ): string {
		return hash_hmac( 'sha256', $token . '|' . $user_id, wp_salt( 'auth' ) );
	}

	/**
	 * Current Unix time from the injected clock.
	 *
	 * @return int
	 */
	private function now(): int {
		return (int) ( $this->clock )();
	}
}
