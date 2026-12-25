<?php
/**
 * Tools → Slow Plugin Finder: measure an address and read the per-plugin report (SPEC §9 #12, F1, F2, F3, F6, F7).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Admin;

use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Report\RunStore;
use Performant\SlowPluginFinder\Rest\Routes;
use Performant\SlowPluginFinder\Token\Store;

/**
 * Registered on admin hooks only. Loads its script on its own screen and reads stored runs only when rendering it.
 */
final class ReportScreen {

	public const SLUG = 'performant-slow-plugin-finder';

	/**
	 * Hook suffix of our screen, once registered.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hook the menu and the script.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Add the submenu under Tools. Same rule as the REST routes: super admin on multisite, manage_options otherwise.
	 */
	public static function add_page(): void {
		self::$hook = '';
		$hook       = add_management_page(
			__( 'Slow Plugin Finder', 'performant-slow-plugin-finder' ),
			__( 'Slow Plugin Finder', 'performant-slow-plugin-finder' ),
			is_multisite() ? 'manage_network' : 'manage_options',
			self::SLUG,
			array( self::class, 'render' )
		);
		if ( is_string( $hook ) ) {
			self::$hook = $hook;
		}
	}

	/**
	 * Hook suffix of our screen; empty when the current user may not see it.
	 *
	 * @return string
	 */
	public static function hook(): string {
		return self::$hook;
	}

	/**
	 * Load the script on our screen only (design-guidance 8).
	 *
	 * @param string $hook_suffix Current admin screen.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( '' === self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}
		wp_enqueue_script(
			'perfslow-report-screen',
			plugins_url( 'assets/js/report-screen.js', PERFSLOW_FILE ),
			array(),
			PERFSLOW_VERSION,
			true
		);
		wp_add_inline_script(
			'perfslow-report-screen',
			'window.perfslowReport = ' . wp_json_encode(
				array(
					'restUrl'     => esc_url_raw( rest_url( Routes::NAMESPACE ) ),
					'nonce'       => wp_create_nonce( 'wp_rest' ),
					'screenUrl'   => admin_url( 'tools.php?page=' . self::SLUG ),
					'ttl'         => Store::TTL,
					'timeout'     => 30,
					'interval'    => 2,
					'measuring'   => __( 'Measuring… measuring slows the page a little.', 'performant-slow-plugin-finder' ),
					'noResult'    => __( 'No result arrived within 30 seconds.', 'performant-slow-plugin-finder' ),
					'causes'      => array(
						__( 'A page cache served this page without running WordPress. Fix: exclude addresses containing `perfslow_run` from the page cache, or clear it and measure again.', 'performant-slow-plugin-finder' ),
						__( 'The page failed or redirected. Fix: open the address in a new tab and check it loads.', 'performant-slow-plugin-finder' ),
					),
					'requestFail' => __( 'The measurement could not be started.', 'performant-slow-plugin-finder' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		$store = new RunStore();
		$path  = self::requested_path( $store );
		$run   = '' === $path ? null : self::requested_run( $store, $path );

		echo '<div class="wrap"><h1>' . esc_html__( 'Slow Plugin Finder', 'performant-slow-plugin-finder' ) . '</h1>';
		echo '<div id="perfslow-notices">';
		if ( $run ) {
			self::flag_notices( (array) ( $run['flags'] ?? array() ) );
		}
		echo '</div>';
		self::form( '' === $path ? '/' : $path );

		$report = $run && isset( $run['report'] ) && is_array( $run['report'] ) ? $run['report'] : array();
		$table  = new ReportTable(
			isset( $report['rows'] ) && is_array( $report['rows'] ) ? $report['rows'] : array(),
			isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'queries', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a sort.
			isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc' // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a sort.
		);
		$table->prepare_items();
		$table->display();
		if ( $run ) {
			self::methods( $report );
		}
		echo '</div>';
	}

	/**
	 * The path to show: the requested one, else the most recently measured, else none.
	 *
	 * @param RunStore $store Run store.
	 * @return string
	 */
	private static function requested_path( RunStore $store ): string {
		$path = isset( $_GET['path'] ) ? sanitize_text_field( wp_unslash( $_GET['path'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view.
		if ( '' !== $path ) {
			return $path;
		}
		$paths = $store->paths();
		return $paths ? $paths[0]['path'] : '';
	}

	/**
	 * The run to show: the requested one if it belongs to the path, else the latest.
	 *
	 * @param RunStore $store Run store.
	 * @param string   $path  Address path.
	 * @return array<string, mixed>|null
	 */
	private static function requested_run( RunStore $store, string $path ): ?array {
		$id = isset( $_GET['run'] ) ? absint( wp_unslash( $_GET['run'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view.
		if ( $id > 0 ) {
			$run = $store->get( $id );
			if ( $run && ( $run['path'] ?? '' ) === $path ) {
				return $run;
			}
		}
		$runs = $store->runs( $path );
		return $runs ? $runs[0] : null;
	}

	/**
	 * The measure form and its status line (F1, SPEC §10).
	 *
	 * @param string $path Address to prefill (a path on this site).
	 */
	private static function form( string $path ): void {
		echo '<form id="perfslow-measure" method="get" action="' . esc_url( admin_url( 'tools.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<p><label for="perfslow-url">' . esc_html__( 'Address on this site', 'performant-slow-plugin-finder' ) . '</label> ';
		echo '<input type="text" id="perfslow-url" name="url" class="regular-text" value="' . esc_attr( home_url( $path ) ) . '"> ';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Measure', 'performant-slow-plugin-finder' ) . '</button> ';
		echo '<span class="spinner" id="perfslow-spinner" style="float:none"></span></p>';
		echo '<noscript><p>' . esc_html__( 'Measuring needs JavaScript', 'performant-slow-plugin-finder' ) . '</p></noscript>';
		echo '<p id="perfslow-status" aria-live="polite"></p>';
		echo '</form>';
	}

	/**
	 * Notices for what went wrong while measuring, each with cause and fix (SPEC §9 Admin UI).
	 *
	 * @param array<int, mixed> $flags Flags of the run.
	 */
	private static function flag_notices( array $flags ): void {
		$texts = array(
			'queries_not_saved'    => __( 'This site sets SAVEQUERIES to false, so queries could not be read. Fix: remove that line from wp-config.php while measuring.', 'performant-slow-plugin-finder' ),
			'autoload_failed'      => __( 'The autoloaded options could not be read, so the Autoloaded column may be incomplete. Fix: measure again.', 'performant-slow-plugin-finder' ),
			'query_monitor_active' => __( 'Query Monitor is active; its own work is included in the figures.', 'performant-slow-plugin-finder' ),
		);
		foreach ( $texts as $flag => $text ) {
			if ( in_array( $flag, $flags, true ) ) {
				echo '<div class="notice notice-warning"><p>' . esc_html( $text ) . '</p></div>';
			}
		}
	}

	/**
	 * How each figure was found, the unknown autoload total and our own queries (F3).
	 *
	 * @param array<string, mixed> $report The run's report.
	 */
	private static function methods( array $report ): void {
		echo '<h2>' . esc_html__( 'How these figures were found', 'performant-slow-plugin-finder' ) . '</h2><ul>';
		foreach ( Labeler::METHODS as $key ) {
			echo '<li>' . esc_html( Labeler::method_text( $key ) ) . '</li>';
		}
		echo '</ul><p>';
		/* translators: %s: number of bytes. */
		echo esc_html( sprintf( __( 'Autoloaded options that match no plugin or theme: %s bytes (unknown).', 'performant-slow-plugin-finder' ), number_format_i18n( (int) ( $report['autoload_unknown_bytes'] ?? 0 ) ) ) ) . '<br>';
		/* translators: %d: number of queries. */
		echo esc_html( sprintf( __( 'Our own %d queries are left out of the counts.', 'performant-slow-plugin-finder' ), (int) ( $report['own_queries'] ?? 0 ) ) );
		echo '</p>';
	}
}
