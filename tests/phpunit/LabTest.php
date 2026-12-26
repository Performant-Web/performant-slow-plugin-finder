<?php
/**
 * The lab fixtures (SPEC §12) do what the later tests rely on.
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use WP_UnitTestCase;

/**
 * Covers tests/fixtures/lab and Lab.
 */
class LabTest extends WP_UnitTestCase {

	/**
	 * Calls the pre_http_request filter saw.
	 *
	 * @var int
	 */
	private $http_calls = 0;

	public function set_up() {
		parent::set_up();
		$this->http_calls = 0;
		// Core's canonical redirect sends headers, which a test run has already sent.
		remove_all_actions( 'template_redirect' );
		add_filter(
			'pre_http_request',
			function ( $pre ) {
				++$this->http_calls;
				return $pre;
			}
		);
	}

	public function tear_down() {
		Lab::remove();
		$this->assertSame( 0, $this->http_calls, 'No lab file makes an HTTP request.' );
		parent::tear_down();
	}

	public function test_lab_queries_runs_seven_queries_and_enqueues_known_assets() {
		global $wpdb;
		Lab::install( 'lab-queries' );
		Lab::load( 'lab-queries' );

		// Core reads some options lazily on the first enqueue (permalinks, salts); a first run warms them,
		// so the second run counts only the lab's own 7 queries.
		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.

		$before = $wpdb->num_queries;
		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		$delta = $wpdb->num_queries - $before;

		$this->assertSame( 7, $delta );
		$this->assertContains( 'lab-queries-a', wp_scripts()->queue );
		$this->assertContains( 'lab-queries-b', wp_scripts()->queue );
		$this->assertContains( 'lab-combined', wp_scripts()->queue );
		$this->assertContains( 'lab-queries', wp_styles()->queue );
		$this->assertFileExists( Lab::cache_file() );
	}

	public function test_lab_queries_options_are_autoloaded_with_known_sizes() {
		Lab::install( 'lab-queries' );
		Lab::load( 'lab-queries' );

		$alloptions = wp_load_alloptions( true );
		$this->assertSame( 100, strlen( $alloptions['lab_queries_a'] ) );
		$this->assertSame( 200, strlen( $alloptions['lab_queries_b'] ) );
	}

	public function test_lab_caller_runs_one_query_through_the_helper() {
		global $wpdb;
		Lab::install( 'lab-helper', 'lab-caller' );
		Lab::load( 'lab-helper' );
		Lab::load( 'lab-caller' );

		$before = $wpdb->num_queries;
		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		$this->assertSame( 1, $wpdb->num_queries - $before );
	}

	public function test_symlinked_plugin_really_lives_outside_the_plugins_folder() {
		Lab::install_symlinked( 'lab-queries' );

		$link = WP_PLUGIN_DIR . '/lab-symlinked';
		$this->assertTrue( is_link( $link ) );
		$real = realpath( $link );
		$this->assertNotFalse( $real );
		$this->assertStringStartsNotWith( realpath( WP_PLUGIN_DIR ) . '/', $real );
	}

	public function test_remove_deletes_everything() {
		Lab::install( 'lab-queries', 'lab-helper', 'lab-caller', 'lab-mu-loaded', 'lab-mu-loader.php', 'lab-pages.php' );
		Lab::install_symlinked( 'lab-queries' );
		Lab::load( 'lab-queries' );

		Lab::remove();

		foreach ( Lab::PLUGINS as $name ) {
			$this->assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/' . $name );
		}
		foreach ( Lab::MU_FILES as $file ) {
			$this->assertFileDoesNotExist( WPMU_PLUGIN_DIR . '/' . $file );
		}
		$this->assertFalse( is_link( WP_PLUGIN_DIR . '/lab-symlinked' ) );
		$this->assertFileDoesNotExist( Lab::cache_file() );
		// Literal paths, not read from the helper, so a helper that forgets a folder is caught.
		$this->assertDirectoryDoesNotExist( WP_CONTENT_DIR . '/cache/lab' );
		$this->assertDirectoryDoesNotExist( get_temp_dir() . 'perfslow-lab' );
		$this->assertFalse( get_option( 'lab_queries_a' ) );
		$this->assertFalse( get_option( 'lab_queries_b' ) );
	}

	public function test_install_symlinked_throws_when_the_link_cannot_be_made() {
		// A real folder already sits where the link goes, so symlink() returns false.
		$blocker = WP_PLUGIN_DIR . '/lab-symlinked';
		wp_mkdir_p( $blocker );
		try {
			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( $blocker );
			Lab::install_symlinked( 'lab-queries' );
		} finally {
			rmdir( $blocker ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	public function test_no_lab_test_is_skipped() {
		$this->assertDoesNotMatchRegularExpression( '/mark[T]estSkipped/', (string) file_get_contents( __FILE__ ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}
}
