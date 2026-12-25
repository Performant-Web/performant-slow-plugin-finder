<?php
/**
 * Attribute\Labeler: per-plugin report rows with method labels (SPEC §9 #9, F2, F3, F6).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Capture\AutoloadReader;
use Performant\SlowPluginFinder\Capture\QueryReader;
use Performant\SlowPluginFinder\Capture\Session;
use WP_UnitTestCase;

/**
 * Covers src/Attribute/Labeler.php.
 */
class LabelerTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_all_actions( 'template_redirect' );
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Start each test with empty queues.
		$GLOBALS['wp_styles']  = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Start each test with empty queues.
		if ( is_multisite() ) {
			wp_get_active_network_plugins(); // Core reads this at boot, so the labeler finds it cached.
		}
	}

	public function tear_down() {
		Session::reset();
		Lab::remove();
		parent::tear_down();
	}

	/**
	 * Labels a hand-built run.
	 *
	 * @param array<string, mixed> $parts Reader parts.
	 * @return array<string, mixed> The report.
	 */
	private function label( array $parts ): array {
		$run = Labeler::label(
			array(
				'path'    => '/',
				'time'    => 1,
				'wp'      => '6',
				'version' => '1',
				'flags'   => array(),
				'parts'   => $parts,
			)
		);
		return $run['report'];
	}

	/**
	 * One query row as QueryReader makes it.
	 *
	 * @param float         $ms    Time.
	 * @param string[]|null $files Stack files.
	 * @param bool          $ours  Ours.
	 * @return array<string, mixed>
	 */
	private function query( float $ms, ?array $files, bool $ours = false ): array {
		return array(
			'ms'    => $ms,
			'files' => $files,
			'ours'  => $ours,
		);
	}

	/**
	 * A queries part.
	 *
	 * @param array<int, array<string, mixed>> $rows    Rows.
	 * @param int                              $unsaved Unsaved.
	 * @return array<string, mixed>
	 */
	private function queries_part( array $rows, int $unsaved = 0 ): array {
		return array(
			'rows'    => $rows,
			'unsaved' => $unsaved,
		);
	}

	/**
	 * Rows by "kind|slug".
	 *
	 * @param array<string, mixed> $report Report.
	 * @return array<string, array<string, mixed>>
	 */
	private function rows( array $report ): array {
		$by = array();
		foreach ( $report['rows'] as $row ) {
			$by[ $row['kind'] . '|' . $row['slug'] ] = $row;
		}
		return $by;
	}

	/**
	 * Measures the given plugins in a session and returns the labelled report.
	 *
	 * @param string[] $plugins Lab plugins, already installed.
	 * @return array<string, mixed>
	 */
	private function measure( array $plugins ): array {
		global $wpdb;
		foreach ( $plugins as $name ) {
			Lab::load( $name );
		}
		update_option( 'active_plugins', array_map( fn( $n ) => "$n/$n.php", $plugins ) );
		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		$wpdb->queries = array();
		Session::start();
		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		ob_start();
		wp_head();
		wp_footer();
		ob_end_clean();
		QueryReader::read();
		AutoloadReader::read();
		$run = Session::finish( array(), false );
		$this->assertIsArray( $run );
		$before = $wpdb->num_queries;
		$report = Labeler::label( $run )['report'];
		$this->assertSame( $before, $wpdb->num_queries, 'Labelling runs no query.' );
		return $report;
	}

	public function test_lab_queries_row_and_combined_file() {
		Lab::install( 'lab-queries' );
		$report = $this->measure( array( 'lab-queries' ) );
		$row    = $this->rows( $report )['plugin|lab-queries'];

		$this->assertSame( 7, $row['queries'] );
		$this->assertSame( 2, $row['scripts'] );
		$this->assertSame( 1, $row['styles'] );
		$this->assertSame( 300, $row['autoload_bytes'] );
		$this->assertSame( 'Lab Queries', $row['name'] );
		$this->assertSame( 1, $this->rows( $report )['unattributed|unattributed']['scripts'], 'The combined file is unattributed.' );
		$this->assertStringNotContainsString( ABSPATH, (string) wp_json_encode( $report ) );
		$this->assertStringNotContainsString( WP_CONTENT_DIR, (string) wp_json_encode( $report ) );
	}

	public function test_helper_query_goes_to_the_first_plugin_in_the_stack() {
		Lab::install( 'lab-helper', 'lab-caller' );
		$rows = $this->rows( $this->measure( array( 'lab-helper', 'lab-caller' ) ) );

		$this->assertSame( 1, $rows['plugin|lab-helper']['queries'] );
		$this->assertSame( 1, $rows['plugin|lab-helper']['shared_stack'] );
		$this->assertSame( 0, $rows['plugin|lab-caller']['queries'] );
	}

	public function test_core_unattributed_and_ours() {
		$core   = ABSPATH . 'wp-includes/post.php';
		$rows   = $this->rows(
			$this->label(
				array(
					'queries' => $this->queries_part(
						array(
							$this->query( 1.5, array( $core ) ),
							$this->query( 2.0, null ),
							$this->query( 9.0, array( $core ), true ),
						),
						3
					),
				)
			)
		);
		$report = $this->label( array( 'queries' => $this->queries_part( array( $this->query( 1, null, true ) ) ) ) );

		$this->assertSame( 1, $rows['core|core']['queries'] );
		$this->assertSame( 1.5, $rows['core|core']['query_ms'] );
		$this->assertSame( 4, $rows['unattributed|unattributed']['queries'] );
		$this->assertSame( 1, $report['own_queries'] );
		$this->assertSame( 0, $this->rows( $report )['unattributed|unattributed']['queries'] );
	}

	public function test_empty_plugin_not_measured_and_unknown_autoload() {
		Lab::install( 'lab-queries', 'lab-helper' );
		Lab::load( 'lab-queries' );
		update_option( 'active_plugins', array( 'lab-queries/lab-queries.php', 'lab-helper/lab-helper.php' ) );
		$timed = array(
			'file' => WP_PLUGIN_DIR . '/lab-queries/lab-queries.php',
			'ms'   => 2.5,
		);
		$none  = array(
			'name'  => 'zz_nobody_option',
			'bytes' => 40,
		);
		$ours  = array(
			'name'  => 'lab_queries_a',
			'bytes' => 100,
		);

		$report = $this->label(
			array(
				'load'     => array(
					'timed'        => array( $timed ),
					'not_measured' => array( WP_PLUGIN_DIR . '/lab-helper/lab-helper.php' ),
				),
				'autoload' => array( $none, $ours ),
			)
		);
		$rows   = $this->rows( $report );

		$this->assertSame( 2.5, $rows['plugin|lab-queries']['load_ms'] );
		$this->assertNull( $rows['plugin|lab-helper']['load_ms'] );
		foreach ( array( 'queries', 'scripts', 'styles', 'autoload_bytes', 'shared_stack' ) as $field ) {
			$this->assertSame( 0, $rows['plugin|lab-helper'][ $field ], $field );
		}
		$this->assertSame( 40, $report['autoload_unknown_bytes'] );
		$this->assertSame( 100, $rows['plugin|lab-queries']['autoload_bytes'] );
		$this->assertSame( Labeler::METHODS, $report['methods'] );
		$this->assertNotSame( '', Labeler::method_text( 'call_stack' ) );
		$this->assertNotSame( '', Labeler::shared_text() );
	}

	public function test_missing_parts_leave_zeros() {
		$rows = $this->rows( $this->label( array() ) );
		$this->assertSame( 0, $rows['core|core']['queries'] );
		$this->assertNull( $rows['core|core']['load_ms'] );
	}
}
