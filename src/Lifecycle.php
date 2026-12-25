<?php
/**
 * Lifecycle: schema version, the registry of what the plugin stores, and uninstall (CORE C12, SPEC §9, §14).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder;

use Performant\SlowPluginFinder\Loader\MuInstaller;

/**
 * Install creates nothing; upgrade runs versioned, idempotent migrations on admin_init; uninstall removes
 * what is listed here, keeping results when the owner ticked "keep data". Components that store data use
 * these names and add theirs to this list, nothing else.
 */
final class Lifecycle {

	public const DB_VERSION = 1;

	public const OPTION_DB_VERSION = 'perfslow_db_version';
	public const OPTION_KEEP_DATA  = 'perfslow_keep_data';
	public const OPTION_RUNS_INDEX = 'perfslow_runs_index';
	public const RUN_OPTION_PREFIX = 'perfslow_run_';

	/**
	 * Option-row prefixes of measurement tokens (transients): always removed on uninstall.
	 */
	public const TOKEN_ROW_PREFIXES = array( '_transient_perfslow_token_', '_transient_timeout_perfslow_token_' );

	/**
	 * Options removed with the results, and kept when the owner keeps data (the version stays so a
	 * reinstall migrates the kept runs).
	 */
	private const RESULT_OPTIONS = array( self::OPTION_RUNS_INDEX, self::OPTION_DB_VERSION, self::OPTION_KEEP_DATA );

	/**
	 * Sites read per page while walking a network on uninstall.
	 */
	private const SITES_PER_PAGE = 100;

	/**
	 * Hook the upgrade check. Admin only: a front-end request does no work for us (SPEC §10).
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
	}

	/**
	 * Run each migration step above the stored version, in order, then store the new version.
	 * The version is autoloaded, so an up-to-date site pays no query here.
	 */
	public static function maybe_upgrade(): void {
		$stored = (int) get_option( self::OPTION_DB_VERSION, 0 );
		if ( $stored >= self::DB_VERSION ) {
			return;
		}
		for ( $version = $stored + 1; $version <= self::DB_VERSION; $version++ ) {
			self::migrate_to( $version );
		}
		update_option( self::OPTION_DB_VERSION, self::DB_VERSION, true );
	}

	/**
	 * Remove what we stored, on every site of a network, and the early loader if we wrote it.
	 *
	 * @param MuInstaller|null $loader The early-loader installer; injected for tests.
	 */
	public static function uninstall( ?MuInstaller $loader = null ): void {
		// The early loader is code, not results: it goes even when the owner keeps data, once for the network.
		$loader = $loader ?? new MuInstaller();
		if ( 'ours' === $loader->status() ) {
			$loader->remove();
		}
		if ( ! is_multisite() ) {
			self::uninstall_site();
			return;
		}
		$offset = 0;
		do {
			$site_ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => self::SITES_PER_PAGE,
					'offset'  => $offset,
					'orderby' => 'id',
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::uninstall_site();
				restore_current_blog();
			}
			$offset   += self::SITES_PER_PAGE;
			$full_page = count( $site_ids ) === self::SITES_PER_PAGE;
		} while ( $full_page );
	}

	/**
	 * One migration step. v1 has nothing to move: storing the version is the whole step.
	 *
	 * @param int $version The version this step brings the data to.
	 */
	private static function migrate_to( int $version ): void {
		// Later versions add `if ( 2 === $version ) { ... }` steps here; each must be safe to run twice.
	}

	/**
	 * Uninstall for the current site: tokens always go; results go unless the owner keeps data.
	 */
	private static function uninstall_site(): void {
		foreach ( self::TOKEN_ROW_PREFIXES as $prefix ) {
			self::delete_options_with_prefix( $prefix );
		}
		if ( get_option( self::OPTION_KEEP_DATA ) ) {
			return;
		}
		self::delete_options_with_prefix( self::RUN_OPTION_PREFIX );
		foreach ( self::RESULT_OPTIONS as $name ) {
			delete_option( $name );
		}
	}

	/**
	 * Delete every option whose name starts with the prefix, escaped so `_` matches only itself.
	 *
	 * @param string $prefix Option name prefix.
	 */
	private static function delete_options_with_prefix( string $prefix ): void {
		global $wpdb;
		$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall: no API lists options by prefix.
			$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' )
		);
		foreach ( $names as $name ) {
			delete_option( $name );
		}
	}
}
