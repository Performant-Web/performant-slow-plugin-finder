<?php
/**
 * Capture\QueryReader: saved queries with their call-stack files, no SQL text (SPEC §9 #5, F2, F3).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Capture\QueryReader;
use Performant\SlowPluginFinder\Capture\Session;
use WP_UnitTestCase;

/**
 * Covers src/Capture/QueryReader.php.
 */
class QueryReaderTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		global $wpdb;
		$wpdb->save_queries = true; // Stands in for SAVEQUERIES being on when core booted.
		remove_all_actions( 'template_redirect' );
	}

	public function tear_down() {
		Session::reset();
		Lab::remove();
		$GLOBALS['wpdb']->save_queries = false;
		parent::tear_down();
	}

	/**
	 * Reads the reader's data from a started session.
	 *
	 * @return array<string, mixed>
	 */
	private function read(): array {
		QueryReader::read();
		$run = Session::finish( array(), false );
		$this->assertIsArray( $run );
		return $run['parts']['queries'];
	}

	public function test_lab_plugin_has_seven_rows() {
		global $wpdb;
		Lab::install( 'lab-queries' );
		Lab::load( 'lab-queries' );
		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		$wpdb->queries = array();
		Session::start();

		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		$data = $this->read();

		// The lab's queries run from lab-run.php, which its main file requires: match the plugin's folder.
		$dir   = WP_PLUGIN_DIR . '/lab-queries/';
		$count = 0;
		foreach ( $data['rows'] as $row ) {
			foreach ( (array) $row['files'] as $file ) {
				if ( 0 === strpos( $file, $dir ) ) {
					++$count;
					$this->assertGreaterThanOrEqual( 0, $row['ms'] );
					break;
				}
			}
		}
		$this->assertSame( 7, $count );
	}

	public function test_no_sql_or_caller_and_ours_and_unsaved() {
		global $wpdb;
		Session::start();
		$wpdb->queries = array();
		$before        = $wpdb->num_queries;
		$wpdb->get_var( 'SELECT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$caller = $wpdb->queries[0][2] ?? '';
		$this->assertNotSame( '', $caller );

		$data = $this->read();

		$this->assertStringNotContainsString( 'SELECT', (string) wp_json_encode( $data ) );
		$this->assertStringNotContainsString( $caller, (string) wp_json_encode( $data ) );
		$this->assertFalse( $data['rows'][0]['ours'], 'A query from a test or vendor file in the plugin folder is not ours.' );
		$this->assertSame( $wpdb->num_queries - count( $data['rows'] ), $data['unsaved'] );
		$this->assertGreaterThanOrEqual( 1, $wpdb->num_queries - $before );
	}

	public function test_query_run_from_src_is_ours() {
		// wp_salt() saves the auth keys on its first call in a fresh test database; those setup queries are not ours.
		wp_salt();
		Session::start();
		$GLOBALS['wpdb']->queries = array();
		( new \Performant\SlowPluginFinder\Token\Store() )->consume( str_repeat( '0', 32 ), 1 );

		$data = $this->read();

		$this->assertCount( 1, $data['rows'] );
		$this->assertTrue( $data['rows'][0]['ours'], 'A query run from a file under src/ is ours.' );
	}

	/**
	 * With SAVEQUERIES off, core saves no queries: the reader gives no rows and an honest unsaved count (SPEC §15 q2, §6.4).
	 *
	 * Source: WordPress 7.2 (the dev image's pinned version), wp-includes/class-wpdb.php, read in the dev image:
	 * - wpdb::query(), lines 2246-2368, calls wpdb::_do_query() (lines 2299 and 2316).
	 * - wpdb::_do_query(), lines 2379-2399: the `defined( 'SAVEQUERIES' ) && SAVEQUERIES` guard is at line 2390, and
	 *   log_query() is called from line 2391. With SAVEQUERIES off nothing is logged.
	 * - wpdb::log_query(), lines 2412-2436: apply_filters( 'log_query_custom_data' ) is at line 2427, and the entry
	 *   `array( $query, $query_time, $query_callstack, $query_start, $query_data )` is appended from line 2429 to 2435.
	 *   The fifth element, $query_data, is index 4.
	 * Line numbers apply to WordPress 7.2 only. SAVEQUERIES cannot be undefined in one process, so the test sets the flag instead.
	 */
	public function test_saving_off_gives_no_rows_and_an_unsaved_count() {
		global $wpdb;
		Session::start();
		Session::flag( 'queries_not_saved' ); // What Session::start() sets when SAVEQUERIES is defined false.
		$wpdb->get_var( 'SELECT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->queries = array(); // What a site with saving off leaves behind.

		QueryReader::read();
		$run = Session::finish( array(), false );

		$this->assertIsArray( $run );
		$this->assertSame( array(), $run['parts']['queries']['rows'] );
		$this->assertSame( $wpdb->num_queries, $run['parts']['queries']['unsaved'] );
		$this->assertContains( 'queries_not_saved', $run['flags'] );
	}

	public function test_no_filter_without_a_session() {
		Session::reset();
		$this->assertFalse( has_filter( 'log_query_custom_data', array( QueryReader::class, 'add_files' ) ) );
		Session::start();
		$this->assertNotFalse( has_filter( 'log_query_custom_data', array( QueryReader::class, 'add_files' ) ) );
	}
}
