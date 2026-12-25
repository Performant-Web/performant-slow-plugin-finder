<?php
/**
 * Capture\AssetReader: printed scripts and styles with their src paths (SPEC §9 #6, F2, F3).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Capture\AssetReader;
use Performant\SlowPluginFinder\Capture\Session;
use WP_UnitTestCase;

/**
 * Covers src/Capture/AssetReader.php.
 */
class AssetReaderTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_all_actions( 'template_redirect' );
	}

	public function tear_down() {
		Session::reset();
		Lab::remove();
		parent::tear_down();
	}

	/**
	 * Prints head and footer the way a theme does, and returns the output.
	 *
	 * @return string
	 */
	private function print_page(): string {
		ob_start();
		wp_head();
		wp_footer();
		return (string) ob_get_clean();
	}

	/**
	 * Finishes the session and returns the assets part, keyed by handle.
	 *
	 * @return array<string, array{type: string, handle: string, src: string}>
	 */
	private function finish_by_handle(): array {
		$run = Session::finish( array(), false );
		$this->assertIsArray( $run );
		$by_handle = array();
		foreach ( $run['parts']['assets'] as $asset ) {
			$by_handle[ $asset['handle'] ] = $asset;
		}
		return $by_handle;
	}

	public function test_printed_handles_with_their_src_paths() {
		Lab::install( 'lab-queries' );
		Lab::load( 'lab-queries' );
		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		Session::start();
		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		$this->print_page();

		$assets = $this->finish_by_handle();

		foreach ( array( 'lab-queries-a', 'lab-queries-b', 'lab-combined' ) as $handle ) {
			$this->assertSame( 'script', $assets[ $handle ]['type'] ?? null, "$handle is a printed script." );
		}
		$this->assertSame( 'style', $assets['lab-queries']['type'] ?? null, 'lab-queries is a printed style.' );
		$this->assertStringEndsWith( 'wp-content/cache/lab/combined.min.js', $assets['lab-combined']['src'] );
		foreach ( array( 'lab-queries-a', 'lab-queries-b', 'lab-combined', 'lab-queries' ) as $handle ) {
			$this->assertStringNotContainsString( '?', $assets[ $handle ]['src'], "$handle src has no query string." );
			$this->assertStringNotContainsString( 'ver=', $assets[ $handle ]['src'], "$handle src has no version." );
		}
	}

	public function test_empty_src_and_unprinted_handles_are_absent() {
		wp_register_script( 'perfslow-alias', false, array(), '1.0.0', true ); // An alias: loads no file.
		wp_enqueue_script( 'perfslow-alias' );
		wp_register_script( 'perfslow-unprinted', 'https://example.test/unprinted.js', array(), '1.0.0', true );
		wp_register_script( 'perfslow-printed', 'https://example.test/printed.js', array(), '1.0.0', true );
		wp_enqueue_script( 'perfslow-printed' );

		Session::start();
		$this->print_page();
		$assets = $this->finish_by_handle();

		$this->assertArrayHasKey( 'perfslow-printed', $assets );
		$this->assertArrayNotHasKey( 'perfslow-alias', $assets );
		$this->assertArrayNotHasKey( 'perfslow-unprinted', $assets );
	}

	public function test_reading_leaves_the_queues_unchanged() {
		wp_register_script( 'perfslow-printed', 'https://example.test/printed.js', array(), '1.0.0', true );
		wp_enqueue_script( 'perfslow-printed' );
		Session::start();
		$this->print_page();

		$queue_before = wp_scripts()->queue;
		$done_before  = wp_scripts()->done;
		AssetReader::read();
		$this->finish_by_handle();

		$this->assertSame( $queue_before, wp_scripts()->queue );
		$this->assertSame( $done_before, wp_scripts()->done );
	}

	public function test_idle_request_registers_nothing_and_adds_nothing() {
		Session::reset();
		$this->assertFalse( has_action( 'wp_print_footer_scripts', array( AssetReader::class, 'read' ) ) );

		wp_register_script( 'perfslow-printed', 'https://example.test/printed.js', array(), '1.0.0', true );
		wp_enqueue_script( 'perfslow-printed' );
		$this->print_page();

		$this->assertNull( Session::finish( array(), false ) );
	}

	public function test_hook_is_registered_only_with_a_session() {
		Session::start();
		$this->assertNotFalse( has_action( 'wp_print_footer_scripts', array( AssetReader::class, 'read' ) ) );
		Session::reset();
		$this->assertFalse( has_action( 'wp_print_footer_scripts', array( AssetReader::class, 'read' ) ) );
		$this->assertFalse( has_action( 'shutdown', array( AssetReader::class, 'read' ) ) );
	}
}
