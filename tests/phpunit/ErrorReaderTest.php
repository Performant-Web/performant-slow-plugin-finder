<?php
/**
 * Capture\ErrorReader: PHP errors per plugin, passed on unchanged (SPEC §9 #19, F12).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Capture\ErrorReader;
use Performant\SlowPluginFinder\Capture\Session;
use WP_UnitTestCase;

/**
 * Covers src/Capture/ErrorReader.php and the error figures in src/Attribute/Labeler.php.
 */
class ErrorReaderTest extends WP_UnitTestCase {

	/**
	 * Errors the earlier handler received.
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private $received = array();

	public function set_up() {
		parent::set_up();
		$this->received = array();
		Lab::install( 'lab-errors' );
		Lab::load( 'lab-errors' );
	}

	public function tear_down() {
		ErrorReader::unregister();
		Session::reset();
		Lab::remove();
		parent::tear_down();
	}

	/**
	 * Sets a handler of the test's own, which the reader must pass errors on to.
	 *
	 * @return void
	 */
	private function earlier_handler(): void {
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Test.
			function ( ...$args ) {
				$this->received[] = $args;
				return true;
			}
		);
	}

	/**
	 * Runs a callback with the reader on and returns the stored owners.
	 *
	 * @param callable $raise Raises the errors.
	 * @return array<string, array<string, int>>
	 */
	private function owners( callable $raise ): array {
		Session::start();
		ErrorReader::register();
		$raise();
		ErrorReader::read();
		$run = Session::finish( array(), false );
		$this->assertIsArray( $run );
		return $run['parts']['errors']['owners'];
	}

	public function test_lab_errors_counted_and_passed_on_with_same_arguments() {
		$this->earlier_handler();
		$owners = $this->owners( 'lab_errors_run' );
		$this->assertSame( 1, $owners['plugin|lab-errors']['warning'] );
		$this->assertSame( 1, $owners['plugin|lab-errors']['deprecated'] );
		$this->assertSame( 0, $owners['plugin|lab-errors']['notice'] );
		$this->assertCount( 2, $this->received );
		$this->assertSame( E_USER_WARNING, $this->received[0][0] );
		$this->assertSame( 'lab-secret-warning', $this->received[0][1] );
		$this->assertStringContainsString( 'lab-errors.php', $this->received[0][2] );
		$this->assertIsInt( $this->received[0][3] );
		$this->assertSame( E_USER_DEPRECATED, $this->received[1][0] );
		ErrorReader::unregister();
		restore_error_handler();
	}

	public function test_stored_run_holds_no_message() {
		$this->earlier_handler();
		Session::start();
		ErrorReader::register();
		lab_errors_run();
		ErrorReader::read();
		$json = wp_json_encode( Session::finish( array(), false ) );
		$this->assertStringNotContainsString( 'lab-secret', $json );
		$this->assertStringNotContainsString( 'lab-errors.php', $json );
		ErrorReader::unregister();
		restore_error_handler();
	}

	public function test_suppressed_warning_is_passed_on_and_not_counted() {
		$this->earlier_handler();
		$owners = $this->owners(
			static function () {
				@trigger_error( 'quiet', E_USER_WARNING ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- Test.
			}
		);
		$this->assertSame( array(), $owners );
		$this->assertCount( 1, $this->received );
		ErrorReader::unregister();
		restore_error_handler();
	}

	public function test_returns_false_without_previous_handler() {
		restore_error_handler();
		set_error_handler( null ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Test: no handler set.
		ErrorReader::register();
		$this->assertFalse( ErrorReader::handle( E_USER_WARNING, 'x', __FILE__, 1 ) );
		ErrorReader::unregister();
		restore_error_handler();
	}

	public function test_error_from_unmapped_file_is_unattributed() {
		$this->earlier_handler();
		$owners = $this->owners(
			static function () {
				ErrorReader::handle( E_USER_NOTICE, 'x', '/nowhere/else.php', 1 );
			}
		);
		$this->assertSame( 1, $owners['unattributed|unattributed']['notice'] );
		ErrorReader::unregister();
		restore_error_handler();
	}

	public function test_unregister_restores_previous_handler() {
		$this->earlier_handler();
		ErrorReader::register();
		ErrorReader::unregister();
		trigger_error( 'after', E_USER_NOTICE ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- Test.
		$this->assertCount( 1, $this->received );
		restore_error_handler();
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

	public function test_labeler_zero_without_errors_and_figures_with_them() {
		update_option( 'active_plugins', array( 'lab-errors/lab-errors.php' ) );
		$run  = $this->label( array( 'errors' => array( 'owners' => array() ) ) );
		$rows = array_column( $run['report']['rows'], null, 'slug' );
		$this->assertSame( 0, $rows['lab-errors']['errors'] );
		$this->assertSame(
			array(
				'notice'     => 0,
				'warning'    => 0,
				'deprecated' => 0,
			),
			$rows['lab-errors']['errors_by_level']
		);

		$owners = array(
			'plugin|lab-errors' => array(
				'notice'     => 0,
				'warning'    => 1,
				'deprecated' => 1,
			),
		);
		$run    = $this->label( array( 'errors' => array( 'owners' => $owners ) ) );
		$rows   = array_column( $run['report']['rows'], null, 'slug' );
		$this->assertSame( 2, $rows['lab-errors']['errors'] );
		$this->assertSame( 1, $rows['lab-errors']['errors_by_level']['warning'] );
		$this->assertNotContains( 'errors_not_counted', $run['flags'] );
	}

	public function test_missing_errors_part_is_null_with_flag() {
		$run = $this->label( array() );
		foreach ( $run['report']['rows'] as $row ) {
			$this->assertNull( $row['errors'] );
			$this->assertNull( $row['errors_by_level'] );
		}
		$this->assertContains( 'errors_not_counted', $run['flags'] );
		$this->assertSame( 'PHP errors could not be counted, so the Errors column is not measured. Fix: measure again.', Labeler::flag_texts()['errors_not_counted'] );
	}

	public function test_method_text() {
		$this->assertSame( 'errors: file path of the error', Labeler::method_text( 'error_path' ) );
	}
}
