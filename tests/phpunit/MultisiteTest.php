<?php
/**
 * The network rules end to end: plugins listed once, super admin only, results per site (SPEC F2, §11, §6.5).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Admin\ReportScreen;
use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Report\RunStore;
use Performant\SlowPluginFinder\Request\TokenGuard;
use Performant\SlowPluginFinder\Token\Store;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Runs on the multisite pass of bin/check; skips on a single site.
 */
class MultisiteTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Fresh server, so routes register again.
		rest_get_server();
	}

	public function tear_down(): void {
		remove_action( 'init', array( TokenGuard::class, 'check' ), 0 );
		TokenGuard::read_request( array() );
		Lab::remove();
		parent::tear_down();
	}

	private function save_run( string $path ): void {
		( new RunStore() )->save(
			array(
				'path'    => $path,
				'time'    => time(),
				'wp'      => '6.9',
				'version' => '0.1.0',
				'flags'   => array(),
				'report'  => array(),
			)
		);
	}

	private function site_paths( int $blog_id ): array {
		switch_to_blog( $blog_id );
		$paths = wp_list_pluck( ( new RunStore() )->paths(), 'path' );
		restore_current_blog();
		return $paths;
	}

	public function test_network_active_plugin_that_is_also_site_active_is_listed_once(): void {
		Lab::install( 'lab-helper' );
		$file = 'lab-helper/lab-helper.php';
		update_site_option( 'active_sitewide_plugins', array( $file => time() ) );
		update_option( 'active_plugins', array( $file ) );

		$run  = Labeler::label(
			array(
				'path'    => '/',
				'time'    => 1,
				'wp'      => '6',
				'version' => '1',
				'flags'   => array(),
				'parts'   => array(),
			)
		);
		$rows = wp_list_filter( $run['report']['rows'], array( 'slug' => 'lab-helper' ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'plugin', array_values( $rows )[0]['kind'] );
	}

	public function test_site_admin_who_is_not_super_admin_is_refused_everywhere_and_a_super_admin_is_allowed(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$this->assertTrue( current_user_can( 'manage_options' ) );
		$this->assertFalse( is_super_admin( $admin ) );

		$request = new WP_REST_Request( 'POST', '/performant-slow-plugin-finder/v1/measure' );
		$request->set_param( 'url', '/' );
		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );

		ReportScreen::add_page();
		$this->assertSame( '', ReportScreen::hook() );

		$token = ( new Store() )->create( $admin );
		TokenGuard::read_request( array( TokenGuard::PARAM => $token ) );
		TokenGuard::check();
		$this->assertSame( 'refused', TokenGuard::state() );

		grant_super_admin( $admin );
		wp_set_current_user( $admin );
		$this->assertSame( 201, rest_get_server()->dispatch( $request )->get_status() );
	}

	public function test_runs_are_kept_per_site(): void {
		$site2 = self::factory()->blog->create();
		$this->save_run( '/one' );
		switch_to_blog( $site2 );
		$this->save_run( '/two' );
		restore_current_blog();

		$this->assertSame( array( '/one' ), $this->site_paths( get_current_blog_id() ) );
		$this->assertSame( array( '/two' ), $this->site_paths( $site2 ) );
	}

	public function test_deleting_all_results_on_one_site_keeps_the_other_sites_runs(): void {
		$site1 = get_current_blog_id();
		$site2 = self::factory()->blog->create();
		$this->save_run( '/one' );
		switch_to_blog( $site2 );
		$this->save_run( '/two' );
		( new RunStore() )->delete_all();
		restore_current_blog();

		$this->assertSame( array(), $this->site_paths( $site2 ) );
		$this->assertSame( array( '/one' ), $this->site_paths( $site1 ) );
	}
}
