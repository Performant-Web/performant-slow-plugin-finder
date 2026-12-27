<?php
/**
 * Capture\HookReader: callbacks registered per plugin (SPEC §9 #17, F10).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Capture\HookReader;
use Performant\SlowPluginFinder\Capture\Session;
use WP_UnitTestCase;

/**
 * Covers src/Capture/HookReader.php and the hooks figure in src/Attribute/Labeler.php.
 */
class HookReaderTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Lab::install( 'lab-hooks' );
		Lab::load( 'lab-hooks' );
	}

	public function tear_down() {
		Session::reset();
		Lab::remove();
		parent::tear_down();
	}

	/**
	 * Reads as shutdown would and returns the counts.
	 *
	 * @return array<string, int>
	 */
	private function counts(): array {
		Session::start();
		HookReader::read();
		$run = Session::finish( array(), false );
		$this->assertIsArray( $run );
		return $run['parts']['hooks']['counts'];
	}

	public function test_lab_hooks_counts_four_and_one_unattributed() {
		$counts = $this->counts();
		$this->assertSame( 4, $counts['plugin|lab-hooks'] ?? null );
		$this->assertArrayHasKey( 'unattributed|unattributed', $counts );
		$this->assertGreaterThanOrEqual( 1, $counts['unattributed|unattributed'] );
	}

	public function test_missing_function_is_the_one_unattributed() {
		remove_all_actions( 'lab_hooks_probe' );
		$before = $this->counts()['unattributed|unattributed'] ?? 0;
		Session::reset();
		add_action( 'lab_hooks_probe', 'lab_hooks_function_that_does_not_exist' );
		$this->assertSame( $before + 1, $this->counts()['unattributed|unattributed'] );
	}

	public function test_built_in_callback_is_unattributed() {
		$before = $this->counts()['unattributed|unattributed'] ?? 0;
		Session::reset();
		add_filter( 'perfslow_test_builtin', 'trim' );
		$this->assertSame( $before + 1, $this->counts()['unattributed|unattributed'] );
	}

	public function test_capture_callbacks_registered_during_read_are_left_out() {
		Session::start();
		$total = 0;
		foreach ( $GLOBALS['wp_filter'] as $hook ) {
			foreach ( $hook->callbacks as $callbacks ) {
				$total += count( $callbacks );
			}
		}
		HookReader::register();
		HookReader::read();
		$run    = Session::finish( array(), false );
		$counts = $run['parts']['hooks']['counts'];
		$this->assertGreaterThan( 0, $total );
		$this->assertLessThan( $total, array_sum( $counts ), 'Session, LoadTimer, QueryReader and HookReader callbacks are not in the counts.' );
	}

	/**
	 * Labels a run with the given parts.
	 *
	 * @param array<string, mixed> $parts Parts.
	 * @return array<string, mixed>
	 */
	private function label( array $parts ): array {
		return Labeler::label(
			array(
				'path'    => '/',
				'time'    => 1,
				'wp'      => '6',
				'version' => '1',
				'flags'   => array(),
				'parts'   => $parts,
			)
		);
	}

	public function test_plugin_without_callbacks_reads_zero() {
		update_option( 'active_plugins', array( 'lab-hooks/lab-hooks.php' ) );
		$run  = $this->label( array( 'hooks' => array( 'counts' => array() ) ) );
		$rows = array_column( $run['report']['rows'], null, 'slug' );
		$this->assertSame( 0, $rows['lab-hooks']['hooks'] );
		$this->assertNotContains( 'hooks_not_read', $run['flags'] );
	}

	public function test_counts_go_to_rows_and_unknown_keys_to_unattributed() {
		update_option( 'active_plugins', array( 'lab-hooks/lab-hooks.php' ) );
		$run  = $this->label(
			array(
				'hooks' => array(
					'counts' => array(
						'plugin|lab-hooks'          => 4,
						'plugin|gone'               => 2,
						'unattributed|unattributed' => 1,
					),
				),
			)
		);
		$rows = array_column( $run['report']['rows'], null, 'slug' );
		$this->assertSame( 4, $rows['lab-hooks']['hooks'] );
		$this->assertSame( 3, $rows['unattributed']['hooks'] );
	}

	public function test_missing_hooks_part_is_null_with_flag() {
		$run = $this->label( array() );
		foreach ( $run['report']['rows'] as $row ) {
			$this->assertNull( $row['hooks'] );
		}
		$this->assertContains( 'hooks_not_read', $run['flags'] );
		$this->assertArrayHasKey( 'hooks_not_read', Labeler::flag_texts() );
	}

	public function test_method_text() {
		$this->assertSame( "hooks: callback's file path; registered, not run time", Labeler::method_text( 'hook_path' ) );
	}
}
