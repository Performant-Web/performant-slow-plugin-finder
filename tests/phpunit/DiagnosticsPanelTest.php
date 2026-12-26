<?php
/**
 * Admin\DiagnosticsPanel and GET /diagnostics (SPEC §7, §9 #12).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Admin\DiagnosticsPanel;
use Performant\SlowPluginFinder\Diagnostics;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The panel prints no diagnostics text; the route serves it.
 */
class DiagnosticsPanelTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		rest_get_server();
	}

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		if ( 'administrator' === $role && is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
	}

	private function get(): \WP_REST_Response {
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/performant-slow-plugin-finder/v1/diagnostics' ) );
	}

	public function test_panel_has_heading_privacy_line_and_button_but_no_text_and_no_queries() {
		global $wpdb;
		$before = $wpdb->num_queries;
		ob_start();
		DiagnosticsPanel::render();
		$html = ob_get_clean();

		$this->assertSame( $before, $wpdb->num_queries );
		$this->assertStringContainsString( 'Copy diagnostics', $html );
		$this->assertStringContainsString( 'It holds no personal data.', $html );
		$this->assertStringContainsString( 'perfslow-diagnostics-copy', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		$this->assertStringNotContainsString( 'WordPress:', $html );
	}

	public function test_admin_gets_the_text() {
		$this->as_role( 'administrator' );
		$response = $this->get();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Diagnostics::text(), $response->get_data()['text'] );
	}

	public function test_non_admin_is_refused() {
		$this->as_role( 'editor' );
		$this->assertContains( $this->get()->get_status(), array( 401, 403 ) );
	}
}
