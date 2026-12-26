<?php
/**
 * Admin\ReportScreen and ReportTable (SPEC §9 #12, F1, F2, F3, F6, §10).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Admin\ReportScreen;
use Performant\SlowPluginFinder\Report\RunStore;
use WP_UnitTestCase;

/**
 * Covers src/Admin/*.
 */
class ReportScreenTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		$_SERVER['REQUEST_URI'] = '/wp-admin/tools.php?page=performant-slow-plugin-finder'; // The list table builds its links from it.
	}

	public function tear_down(): void {
		unset( $_POST['keep_data'], $_POST['_wpnonce'], $_REQUEST['_wpnonce'], $_GET['compare'], $_GET['orderby'], $_GET['order'], $_GET['path'], $_GET['run'] );
		wp_dequeue_script( 'perfslow-report-screen' );
		parent::tear_down();
	}

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		if ( 'administrator' === $role && is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
	}

	private function save( array $rows, string $path = '/' ): int {
		return ( new RunStore() )->save(
			array(
				'path'    => $path,
				'time'    => time(),
				'wp'      => '6.9',
				'version' => '0.1.0',
				'flags'   => array(),
				'report'  => array(
					'rows'                   => $rows,
					'own_queries'            => 3,
					'autoload_unknown_bytes' => 0,
				),
			)
		);
	}

	private function render(): string {
		ob_start();
		ReportScreen::render();
		return (string) ob_get_clean();
	}

	public function test_editor_is_refused_the_screen() {
		$this->as_role( 'editor' );
		ReportScreen::add_page();
		$this->assertSame( '', ReportScreen::hook() );
		$this->as_role( 'administrator' );
		ReportScreen::add_page();
		$this->assertNotSame( '', ReportScreen::hook() );
	}

	public function test_script_is_enqueued_on_our_screen_only() {
		$this->as_role( 'administrator' );
		ReportScreen::add_page();
		$hook = ReportScreen::hook();
		ReportScreen::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( 'perfslow-report-screen', 'enqueued' ) );
		ReportScreen::enqueue( 'plugins.php' );
		$this->assertFalse( wp_script_is( 'perfslow-report-screen', 'enqueued' ) );
		ReportScreen::enqueue( $hook );
		$this->assertTrue( wp_script_is( 'perfslow-report-screen', 'enqueued' ) );
	}

	public function test_delete_confirm_strings_are_in_the_inline_config() {
		$this->as_role( 'administrator' );
		ReportScreen::add_page();
		ReportScreen::enqueue( ReportScreen::hook() );
		$inline = implode( "\n", (array) wp_scripts()->get_data( 'perfslow-report-screen', 'before' ) );
		$this->assertMatchesRegularExpression( '/"confirmOne":"[^"]*%s[^"]*"/', $inline, 'Delete results must name the address in its confirm().' );
		$this->assertMatchesRegularExpression( '/"confirmAll":"[^"]+"/', $inline, 'Delete all results must name what will go.' );
	}

	public function test_empty_state_and_no_figures_print_zero_and_not_measured() {
		$this->as_role( 'administrator' );
		$this->assertStringContainsString( 'No measurements yet.', $this->render() );

		$this->save(
			array(
				array(
					'kind'    => 'plugin',
					'slug'    => 'quiet',
					'name'    => 'Quiet',
					'load_ms' => null,
				),
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( 'not measured: install the early loader', $html );
		$this->assertSame( 5, substr_count( $html, '>0</td>' ), 'queries, query time, scripts, styles, autoload' );
		$this->assertStringContainsString( 'queries: call stack', $html );
		$this->assertStringContainsString( 'Our own 3 queries are left out of the counts.', $html );
	}

	public function test_orderby_scripts_ascending_then_name() {
		$this->as_role( 'administrator' );
		$rows = array(
			array(
				'kind'    => 'plugin',
				'slug'    => 'b',
				'name'    => 'Bravo',
				'scripts' => 2,
			),
			array(
				'kind'    => 'plugin',
				'slug'    => 'c',
				'name'    => 'Charlie',
				'scripts' => 0,
			),
			array(
				'kind'    => 'plugin',
				'slug'    => 'a',
				'name'    => 'Alpha',
				'scripts' => 2,
			),
			array(
				'kind'    => 'core',
				'slug'    => 'core',
				'name'    => 'WordPress',
				'scripts' => 1,
			),
		);
		$this->save( $rows );
		$_GET['orderby'] = 'scripts';
		$_GET['order']   = 'asc';
		$html            = $this->render();
		$positions       = array();
		foreach ( array( 'Charlie', 'WordPress core', 'Alpha', 'Bravo' ) as $name ) {
			$positions[] = strpos( $html, '>' . $name );
		}
		$this->assertNotContains( false, $positions );
		$sorted = $positions;
		sort( $sorted );
		$this->assertSame( $sorted, $positions );
	}

	public function test_screen_runs_at_most_eight_queries_with_50_addresses_of_10_runs() {
		global $wpdb;
		$this->as_role( 'administrator' );
		add_filter(
			'perfslow_max_urls',
			static function () {
				return 50;
			}
		);
		for ( $a = 0; $a < 50; $a++ ) {
			for ( $r = 0; $r < 10; $r++ ) {
				$this->save(
					array(
						array(
							'kind'    => 'plugin',
							'slug'    => 'p' . $r,
							'name'    => 'P' . $r,
							'queries' => $r,
						),
					),
					'/page-' . $a . '/'
				);
			}
		}
		wp_cache_flush();
		$before = $wpdb->num_queries;
		$this->render();
		$this->assertLessThanOrEqual( 8, $wpdb->num_queries - $before );
	}

	private function save_run( string $path, int $time, array $rows ): int {
		return ( new RunStore() )->save(
			array(
				'path'    => $path,
				'time'    => $time,
				'wp'      => '6.9',
				'version' => '0.1.0',
				'flags'   => array(),
				'report'  => array( 'rows' => $rows ),
			)
		);
	}

	private function lab( string $slug, int $queries ): array {
		return array(
			'kind'    => 'plugin',
			'slug'    => $slug,
			'name'    => $slug,
			'queries' => $queries,
		);
	}

	public function test_compare_view_shows_both_values_the_difference_and_not_active() {
		$this->as_role( 'administrator' );
		$old = $this->save_run( '/', 1000, array( $this->lab( 'lab-queries', 7 ) ) );
		$new = $this->save_run( '/', 2000, array( $this->lab( 'lab-queries', 9 ), $this->lab( 'lab-new', 3 ) ) );

		$_GET['path']    = '/';
		$_GET['compare'] = $old . ',' . $new;
		$html            = $this->render();
		$this->assertMatchesRegularExpression( '#lab-queries.*?7 → 9 <strong>\+2</strong>#s', $html );
		$this->assertMatchesRegularExpression( '#lab-new.*?<em>not active</em> → 3#s', $html );
	}

	public function test_compare_of_runs_of_different_addresses_shows_an_error() {
		$this->as_role( 'administrator' );
		$a = $this->save_run( '/', 1000, array() );
		$b = $this->save_run( '/other/', 2000, array() );

		$_GET['path']    = '/';
		$_GET['compare'] = $a . ',' . $b;
		$this->assertStringContainsString( 'notice-error', $this->render() );
	}

	public function test_addresses_by_last_measured_and_one_run_says_measure_again() {
		$this->as_role( 'administrator' );
		$this->save_run( '/old/', 1000, array() );
		$this->save_run( '/new/', 2000, array() );
		$_GET['path'] = '/new/';
		$html         = $this->render();
		$this->assertLessThan( strpos( $html, '>/old/<' ), strpos( $html, '>/new/<' ) );
		$this->assertStringContainsString( 'Measure again to compare.', $html );
	}

	public function test_keep_data_needs_a_nonce_and_the_capability() {
		add_filter( 'wp_redirect', '__return_false' );
		$this->as_role( 'administrator' );
		$_POST['keep_data'] = '1';
		try {
			ReportScreen::save_keep_data();
			$this->fail( 'No nonce must be refused.' );
		} catch ( \WPDieException $e ) {
			$this->assertEmpty( get_option( 'perfslow_keep_data' ) );
		}

		$nonce                = wp_create_nonce( 'perfslow_keep_data' );
		$_POST['_wpnonce']    = $nonce;
		$_REQUEST['_wpnonce'] = $nonce;
		ReportScreen::save_keep_data();
		$this->assertSame( '1', (string) get_option( 'perfslow_keep_data' ) );

		update_option( 'perfslow_keep_data', 0 );
		$this->as_role( 'editor' );
		$nonce                = wp_create_nonce( 'perfslow_keep_data' );
		$_POST['_wpnonce']    = $nonce;
		$_REQUEST['_wpnonce'] = $nonce;
		try {
			ReportScreen::save_keep_data();
			$this->fail( 'An editor must be refused.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( '0', (string) get_option( 'perfslow_keep_data' ) );
		}
	}

	public function test_compare_view_runs_at_most_eight_queries_with_50_addresses_of_10_runs() {
		global $wpdb;
		$this->as_role( 'administrator' );
		add_filter( 'perfslow_max_urls', static fn() => 50 );
		for ( $a = 0; $a < 50; $a++ ) {
			for ( $r = 0; $r < 10; $r++ ) {
				$last = $this->save_run( '/page-' . $a . '/', 1000 + $r, array( $this->lab( 'common', $r ), $this->lab( 'p' . $r, $r ) ) );
			}
		}
		$_GET['path']    = '/page-49/';
		$_GET['compare'] = ( $last - 1 ) . ',' . $last;
		wp_cache_flush();
		$before = $wpdb->num_queries;
		$html   = $this->render();
		$this->assertStringContainsString( '<strong>', $html );
		$this->assertLessThanOrEqual( 8, $wpdb->num_queries - $before );
	}
}
