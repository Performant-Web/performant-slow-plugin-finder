<?php
/**
 * Diagnostics (CORE C8, SPEC §7).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Diagnostics;
use Performant\SlowPluginFinder\Lifecycle;
use Performant\SlowPluginFinder\Report\RunStore;
use WP_UnitTestCase;

/**
 * Covers src/Diagnostics.php.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	private function save( string $path, int $time, array $flags = array() ): void {
		( new RunStore() )->save(
			array(
				'path'    => $path,
				'time'    => $time,
				'wp'      => '6.9',
				'version' => '0.1.0',
				'flags'   => $flags,
				'report'  => array( 'rows' => array() ),
			)
		);
	}

	public function test_block_has_versions_counts_and_no_paths() {
		update_option( Lifecycle::OPTION_KEEP_DATA, '1' );
		update_option( 'active_plugins', array( 'zeta/zeta.php', 'alpha/alpha.php' ) );
		$this->save( '/shop/?x=1', 100 );
		$this->save( '/shop/?x=1', 200 );

		$text = Diagnostics::text();

		$this->assertStringContainsString( PERFSLOW_VERSION, $text );
		$this->assertStringContainsString( 'Keep data: yes', $text );
		$this->assertStringContainsString( 'Results: 1 addresses, 2 runs', $text );
		$this->assertStringNotContainsString( '/shop', $text );
		$this->assertStringNotContainsString( 'perfslow_run', $text );
		$this->assertStringNotContainsString( 'example.org/', $text );
		$this->assertStringContainsString( 'Site: ' . preg_replace( '#^(\w+://[^/]+).*$#', '$1', home_url() ), $text );
	}

	public function test_active_plugins_are_ordered_by_name() {
		$active = array_keys( get_plugins() );
		update_option( 'active_plugins', $active );
		$lines  = explode( "\n", Diagnostics::fields()['Active plugins'] );
		$sorted = $lines;
		uasort( $sorted, 'strcasecmp' );
		$this->assertSame( array_values( $sorted ), $lines );
	}

	public function test_latest_run_flag_puts_text_in_block() {
		$this->save( '/a', 100, array( 'autoload_failed' ) );
		$this->save( '/b', 300, array( 'queries_not_saved' ) );
		$text = Diagnostics::text();
		$this->assertStringContainsString( Labeler::flag_texts()['queries_not_saved'], $text );
		$this->assertStringNotContainsString( Labeler::flag_texts()['autoload_failed'], $text );
	}

	public function test_no_runs() {
		$fields = Diagnostics::fields();
		$this->assertSame( 'none', $fields['Results'] );
		$this->assertSame( 'none', $fields['Detected problems'] );
	}

	public function test_site_health_section_matches_fields() {
		Diagnostics::register();
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$this->assertArrayHasKey( 'performant-slow-plugin-finder', $info );
		$values = wp_list_pluck( $info['performant-slow-plugin-finder']['fields'], 'value' );
		$this->assertSame( array_values( Diagnostics::fields() ), array_values( $values ) );
	}
}
