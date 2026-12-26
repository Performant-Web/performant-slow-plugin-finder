<?php
/**
 * Tools → Slow Plugin Finder: measure an address and read the per-plugin report (SPEC §9 #12, F1, F2, F3, F6, F7).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Admin;

use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Lifecycle;
use Performant\SlowPluginFinder\Loader\MuInstaller;
use Performant\SlowPluginFinder\Report\Comparer;
use Performant\SlowPluginFinder\Report\RunStore;
use Performant\SlowPluginFinder\Rest\Routes;
use Performant\SlowPluginFinder\Token\Store;
use WP_Error;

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
		add_action( 'admin_post_perfslow_keep_data', array( self::class, 'save_keep_data' ) );
		add_action( 'admin_post_perfslow_loader', array( self::class, 'save_loader' ) );
	}

	/**
	 * Who may use the screen: super admin on multisite, manage_options otherwise.
	 *
	 * @return string
	 */
	private static function capability(): string {
		return is_multisite() ? 'manage_network' : 'manage_options';
	}

	/**
	 * Save the keep-data tick box (SPEC §14): nonce and capability first, then the option.
	 */
	public static function save_keep_data(): void {
		check_admin_referer( 'perfslow_keep_data' );
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-slow-plugin-finder' ), '', array( 'response' => 403 ) );
		}
		$keep = isset( $_POST['keep_data'] ) && '1' === $_POST['keep_data']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
		update_option( Lifecycle::OPTION_KEEP_DATA, $keep ? 1 : 0, false );
		if ( wp_safe_redirect( admin_url( 'tools.php?page=' . self::SLUG ) ) ) {
			exit;
		}
	}

	/**
	 * Install or remove the early loader on the owner's press (F6, SPEC §6.6): nonce and capability first.
	 *
	 * @param mixed $installer The installer; injected for tests (admin-post passes an empty string).
	 */
	public static function save_loader( $installer = null ): void {
		check_admin_referer( 'perfslow_loader' );
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-slow-plugin-finder' ), '', array( 'response' => 403 ) );
		}
		$installer = $installer instanceof MuInstaller ? $installer : new MuInstaller();
		$result    = isset( $_POST['loader'] ) && 'remove' === $_POST['loader'] ? $installer->remove() : $installer->install(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
		$url       = admin_url( 'tools.php?page=' . self::SLUG );
		if ( $result instanceof WP_Error ) {
			$url = add_query_arg( 'loader_error', $result->get_error_code(), $url );
		}
		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	/**
	 * Add the submenu under Tools. Same rule as the REST routes: super admin on multisite, manage_options otherwise.
	 */
	public static function add_page(): void {
		self::$hook = '';
		$hook       = add_management_page(
			__( 'Slow Plugin Finder', 'performant-slow-plugin-finder' ),
			__( 'Slow Plugin Finder', 'performant-slow-plugin-finder' ),
			self::capability(),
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
					/* translators: %s: the address whose stored results will be deleted. */
					'confirmOne'  => __( 'Delete the stored results for %s?', 'performant-slow-plugin-finder' ),
					'confirmAll'  => __( 'Delete all stored results for every address?', 'performant-slow-plugin-finder' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		$store   = new RunStore();
		$path    = self::requested_path( $store );
		$compare = '' === $path ? null : self::requested_compare( $store, $path );
		$run     = ( '' === $path || null !== $compare ) ? null : self::requested_run( $store, $path );

		echo '<div class="wrap"><h1>' . esc_html__( 'Slow Plugin Finder', 'performant-slow-plugin-finder' ) . '</h1>';
		echo '<div id="perfslow-notices">';
		if ( $run ) {
			self::flag_notices( (array) ( $run['flags'] ?? array() ) );
		}
		if ( $compare instanceof WP_Error ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $compare->get_error_message() ) . '</p></div>';
		}
		echo '</div>';
		self::form( '' === $path ? '/' : $path );

		if ( is_array( $compare ) ) {
			self::comparison( $compare );
		} else {
			self::single_report( $run );
		}
		self::addresses( $store );
		if ( '' !== $path ) {
			self::runs_list( $store, $path );
		}
		self::loader_section( new MuInstaller() );
		self::keep_data_form();
		echo '</div>';
	}

	/**
	 * The report of one run (F2, F3).
	 *
	 * @param array<string, mixed>|null $run The run, if any.
	 */
	private static function single_report( ?array $run ): void {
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
	}

	/**
	 * Two runs of the address, if `compare=<id>,<id>` asks for them (F4).
	 *
	 * @param RunStore $store Run store.
	 * @param string   $path  Address path.
	 * @return array<string, mixed>|WP_Error|null Null when nothing is asked.
	 */
	private static function requested_compare( RunStore $store, string $path ) {
		$raw = isset( $_GET['compare'] ) ? sanitize_text_field( wp_unslash( $_GET['compare'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view.
		if ( '' === $raw ) {
			return null;
		}
		$ids  = array_map( 'absint', explode( ',', $raw ) );
		$runs = array_map( array( $store, 'get' ), array_slice( $ids, 0, 2 ) );
		if ( 2 !== count( $ids ) || in_array( null, $runs, true ) ) {
			return new WP_Error( 'perfslow_compare_unknown', __( 'Pick two runs that still exist.', 'performant-slow-plugin-finder' ) );
		}
		$result = Comparer::compare( $runs[0], $runs[1] );
		if ( is_array( $result ) && $result['path'] !== $path ) {
			return new WP_Error( 'perfslow_compare_paths', __( 'Only two runs of the same address can be compared.', 'performant-slow-plugin-finder' ) );
		}
		return $result;
	}

	/**
	 * The compare view: run times as headings, then the table.
	 *
	 * @param array<string, mixed> $result Comparer::compare() result.
	 */
	private static function comparison( array $result ): void {
		foreach ( array(
			'before' => __( 'Before', 'performant-slow-plugin-finder' ),
			'after'  => __( 'After', 'performant-slow-plugin-finder' ),
		) as $side => $label ) {
			$meta = $result[ $side ];
			/* translators: 1: Before or After, 2: date and time in site time, 3: WordPress version, 4: plugin version. */
			$text = __( '%1$s: %2$s (WordPress %3$s, plugin %4$s)', 'performant-slow-plugin-finder' );
			echo '<h2>' . esc_html( sprintf( $text, $label, wp_date( 'Y-m-d H:i', (int) $meta['time'] ), (string) $meta['wp'], (string) $meta['version'] ) ) . '</h2>';
		}
		$table = new CompareTable(
			$result['rows'],
			isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'queries', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a sort.
			isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc' // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a sort.
		);
		$table->prepare_items();
		$table->display();
	}

	/**
	 * Measured addresses, latest first, each linking to its report, with delete buttons (F5).
	 *
	 * @param RunStore $store Run store.
	 */
	private static function addresses( RunStore $store ): void {
		$paths = $store->paths();
		if ( ! $paths ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Measured addresses', 'performant-slow-plugin-finder' ) . '</h2>';
		echo '<table class="widefat striped" id="perfslow-addresses"><thead><tr><th>' . esc_html__( 'Address', 'performant-slow-plugin-finder' ) . '</th><th>' . esc_html__( 'Last measured', 'performant-slow-plugin-finder' ) . '</th><th>' . esc_html__( 'Runs', 'performant-slow-plugin-finder' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $paths as $row ) {
			$link = add_query_arg( 'path', rawurlencode( $row['path'] ), admin_url( 'tools.php?page=' . self::SLUG ) );
			echo '<tr><td><a href="' . esc_url( $link ) . '">' . esc_html( $row['path'] ) . '</a></td>';
			echo '<td>' . esc_html( (string) wp_date( 'Y-m-d H:i', $row['last'] ) ) . '</td><td>' . (int) $row['count'] . '</td>';
			echo '<td><button type="button" class="button-link-delete perfslow-delete" data-path="' . esc_attr( $row['path'] ) . '">' . esc_html__( 'Delete results', 'performant-slow-plugin-finder' ) . '</button></td></tr>';
		}
		echo '</tbody></table><p><button type="button" class="button perfslow-delete" data-all="1">' . esc_html__( 'Delete all results', 'performant-slow-plugin-finder' ) . '</button></p>';
	}

	/**
	 * The runs of one address, each with a tick box; Compare takes exactly two.
	 *
	 * @param RunStore $store Run store.
	 * @param string   $path  Address path.
	 */
	private static function runs_list( RunStore $store, string $path ): void {
		$runs = $store->runs( $path );
		if ( ! $runs ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Runs of this address', 'performant-slow-plugin-finder' ) . '</h2>';
		if ( count( $runs ) < 2 ) {
			echo '<p>' . esc_html__( 'Measure again to compare.', 'performant-slow-plugin-finder' ) . '</p>';
		}
		echo '<form id="perfslow-compare" method="get" action="' . esc_url( admin_url( 'tools.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="path" value="' . esc_attr( $path ) . '"><input type="hidden" name="compare" value="">';
		echo '<ul>';
		foreach ( $runs as $run ) {
			$label = sprintf( '%s, WordPress %s, plugin %s', wp_date( 'Y-m-d H:i:s', (int) $run['time'] ), (string) ( $run['wp'] ?? '' ), (string) ( $run['version'] ?? '' ) );
			echo '<li><label><input type="checkbox" class="perfslow-pick" value="' . (int) $run['id'] . '"> ' . esc_html( $label ) . '</label></li>';
		}
		echo '</ul><button type="submit" class="button" id="perfslow-compare-go" disabled>' . esc_html__( 'Compare', 'performant-slow-plugin-finder' ) . '</button></form>';
	}

	/**
	 * The early loader's status and its button; the contents to place by hand when the folder is not writable (F6).
	 *
	 * @param MuInstaller $installer The installer.
	 */
	public static function loader_section( MuInstaller $installer ): void {
		$status = $installer->status();
		$error  = isset( $_GET['loader_error'] ) ? sanitize_key( wp_unslash( $_GET['loader_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a message.
		echo '<h2>' . esc_html__( 'Early loader', 'performant-slow-plugin-finder' ) . '</h2>';
		if ( 'perfslow_loader_foreign' === $error || 'foreign' === $status ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'A file with the early loader\'s name exists but was not written by this plugin, so it was left as it is.', 'performant-slow-plugin-finder' ) . '</p></div>';
		}
		echo '<p id="perfslow-loader-status">' . esc_html( 'ours' === $status ? __( 'Installed.', 'performant-slow-plugin-finder' ) : __( 'Not installed: plugins that load before this one are not timed.', 'performant-slow-plugin-finder' ) ) . '</p>';
		if ( 'foreign' !== $status ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="perfslow_loader"><input type="hidden" name="loader" value="' . ( 'ours' === $status ? 'remove' : 'install' ) . '">';
			wp_nonce_field( 'perfslow_loader' );
			echo '<p><button type="submit" class="button">' . esc_html( 'ours' === $status ? __( 'Remove', 'performant-slow-plugin-finder' ) : __( 'Install early loader', 'performant-slow-plugin-finder' ) ) . '</button></p></form>';
		}
		if ( 'perfslow_loader_not_writable' === $error && 'ours' !== $status ) {
			echo '<p>' . esc_html__( 'The mu-plugins folder is not writable. Create this file by hand:', 'performant-slow-plugin-finder' ) . ' <code>' . esc_html( $installer->path() ) . '</code></p>';
			echo '<textarea id="perfslow-loader-contents" class="large-text code" rows="20" readonly>' . esc_textarea( $installer->contents() ) . '</textarea>';
		}
	}

	/**
	 * The keep-data tick box (SPEC §14): posts to admin-post.php with a nonce.
	 */
	private static function keep_data_form(): void {
		echo '<h2>' . esc_html__( 'When the plugin is deleted', 'performant-slow-plugin-finder' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="perfslow_keep_data">';
		wp_nonce_field( 'perfslow_keep_data' );
		echo '<p><label><input type="checkbox" name="keep_data" value="1"' . checked( (bool) get_option( Lifecycle::OPTION_KEEP_DATA ), true, false ) . '> ';
		echo esc_html__( 'Keep measurement results when the plugin is deleted', 'performant-slow-plugin-finder' ) . '</label></p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Save', 'performant-slow-plugin-finder' ) . '</button></p></form>';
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
