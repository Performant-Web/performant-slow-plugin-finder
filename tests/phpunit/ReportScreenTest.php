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
		unset( $_GET['orderby'], $_GET['order'], $_GET['path'], $_GET['run'] );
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
}
