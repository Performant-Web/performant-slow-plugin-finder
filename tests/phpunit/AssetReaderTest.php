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
		$this->assertArrayHasKey( 'assets', $run['parts'], 'The run has no assets part.' );
		$by_handle = array();
		foreach ( $run['parts']['assets'] as $asset ) {
			$by_handle[ $asset['handle'] ] = $asset;
		}
		return $by_handle;
	}

	public function test_printed_handles_with_their_src_paths() {
		Lab::install( 'lab-queries' );
		Lab::load( 'lab-queries' );
		// Warm-up, as in LabTest: core reads some options lazily on the first template_redirect, so that
		// happens before the session starts and the measured page is the one printed below.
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

	/**
	 * The queue and done lists for scripts and styles, the state the reader must leave alone (SPEC §7).
	 *
	 * @return array<string, array<int, string>>
	 */
	private function queues(): array {
		return array(
			'scripts_queue' => wp_scripts()->queue,
			'scripts_done'  => wp_scripts()->done,
			'styles_queue'  => wp_styles()->queue,
			'styles_done'   => wp_styles()->done,
		);
	}

	public function test_reading_leaves_the_queues_unchanged() {
		wp_register_script( 'perfslow-printed', 'https://example.test/printed.js', array(), '1.0.0', true );
		wp_enqueue_script( 'perfslow-printed' );
		wp_register_style( 'perfslow-styled', 'https://example.test/styled.css', array(), '1.0.0' );
		wp_enqueue_style( 'perfslow-styled' );
		Session::start();

		// Print without firing wp_print_footer_scripts, so the reader has not run yet. Core's footer
		// printing is print_footer_scripts() (script-loader.php:2162), which calls do_footer_items()
		// (script-loader.php:2168); calling them directly keeps the reader from running on print.
		ob_start();
		wp_head();
		wp_scripts()->do_footer_items();
		wp_styles()->do_footer_items();
		ob_end_clean();

		// Snapshot before the one real read. do_items() appends printed handles to done in print order
		// (class-wp-dependencies.php:151), so the snapshot is what the page printed.
		$before = $this->queues();
		AssetReader::read();

		$this->assertSame( $before, $this->queues() );
		$this->assertNotEmpty( $this->finish_by_handle(), 'The read must have run, or the test proves nothing.' );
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
