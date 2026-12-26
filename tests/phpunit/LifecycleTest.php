<?php
/**
 * Lifecycle: schema version, storage registry and uninstall with keep data (SPEC §9, §14).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Lifecycle;
use Performant\SlowPluginFinder\Loader\MuInstaller;
use WP_UnitTestCase;

/**
 * Covers src/Lifecycle.php.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function test_activation_stores_nothing_and_schedules_nothing() {
		do_action( 'activate_' . plugin_basename( PERFSLOW_FILE ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own activation hook.

		$this->assertSame( array(), $this->our_option_names() );
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				$this->assertStringStartsNotWith( 'perfslow_', (string) $hook );
			}
		}
	}

	public function test_maybe_upgrade_stores_the_version_autoloaded() {
		Lifecycle::maybe_upgrade();

		$this->assertSame( Lifecycle::DB_VERSION, (int) get_option( Lifecycle::OPTION_DB_VERSION ) );
		$this->assertSame( 1, Lifecycle::DB_VERSION );
		$this->assertContains( $this->autoload_of( Lifecycle::OPTION_DB_VERSION ), array( 'yes', 'on', 'auto-on' ) );
	}

	public function test_maybe_upgrade_twice_changes_nothing() {
		Lifecycle::maybe_upgrade();
		$before  = $this->our_options();
		$queries = get_num_queries();

		Lifecycle::maybe_upgrade();

		$this->assertSame( $queries, get_num_queries(), 'An up-to-date site writes nothing.' );
		$this->assertSame( $before, $this->our_options() );
	}

	public function test_maybe_upgrade_is_hooked_on_admin_init() {
		$this->assertNotFalse( has_action( 'admin_init', array( Lifecycle::class, 'maybe_upgrade' ) ) );
	}

	public function test_uninstall_without_keep_data_removes_everything_of_ours() {
		$this->seed();

		Lifecycle::uninstall();

		$this->assertSame( array( 'perfslow_runner_x_other' ), $this->our_option_names() );
		$this->assertSame( 'theirs', get_option( 'other_perfslow_run_a' ) );
	}

	public function test_uninstall_with_keep_data_keeps_runs_and_removes_tokens() {
		$this->seed();
		update_option( Lifecycle::OPTION_KEEP_DATA, '1' );

		Lifecycle::uninstall();

		$this->assertSame(
			array(
				'perfslow_db_version',
				'perfslow_keep_data',
				'perfslow_run_aaa',
				'perfslow_run_bbb',
				'perfslow_runner_x_other',
				'perfslow_runs_index',
			),
			$this->our_option_names()
		);
		$this->assertSame( 'theirs', get_option( 'other_perfslow_run_a' ) );
	}

	public function test_uninstall_clears_every_site_on_multisite() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only: bin/check runs PHPUnit multisite too.' );
		}
		$second = self::factory()->blog->create();
		$this->seed();
		switch_to_blog( $second );
		$this->seed();
		restore_current_blog();

		Lifecycle::uninstall();

		$this->assertSame( array( 'perfslow_runner_x_other' ), $this->our_option_names() );
		switch_to_blog( $second );
		$this->assertSame( array( 'perfslow_runner_x_other' ), $this->our_option_names() );
		restore_current_blog();
	}

	public function test_uninstall_removes_our_loader_with_and_without_keep_data() {
		$dir = get_temp_dir() . 'perfslow-mu-' . wp_generate_password( 8, false );
		foreach ( array( '0', '1' ) as $keep ) {
			update_option( Lifecycle::OPTION_KEEP_DATA, $keep );
			$loader = new MuInstaller( $dir );
			$this->assertTrue( $loader->install() );

			Lifecycle::uninstall( $loader );

			$this->assertSame( 'absent', $loader->status(), 'Keep data: ' . $keep );
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	public function test_uninstall_leaves_a_foreign_loader() {
		$dir = get_temp_dir() . 'perfslow-mu-' . wp_generate_password( 8, false );
		mkdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		$file = $dir . '/' . MuInstaller::FILE_NAME;
		file_put_contents( $file, "<?php\n// Theirs.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		Lifecycle::uninstall( new MuInstaller( $dir ) );

		$this->assertSame( "<?php\n// Theirs.\n", file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * Seed what a site with results holds, plus names that must not be touched.
	 */
	private function seed(): void {
		Lifecycle::maybe_upgrade();
		update_option( Lifecycle::OPTION_RUNS_INDEX, array( 'aaa', 'bbb' ), false );
		update_option( Lifecycle::RUN_OPTION_PREFIX . 'aaa', array( 'runs' => array() ), false );
		update_option( Lifecycle::RUN_OPTION_PREFIX . 'bbb', array( 'runs' => array() ), false );
		set_transient( 'perfslow_token_' . str_repeat( 'a', 32 ), array( 'user' => 1 ), 300 );
		update_option( 'perfslow_runner_x_other', 'not ours to delete', false );
		update_option( 'other_perfslow_run_a', 'theirs', false );
	}

	/**
	 * Names of options starting with `perfslow` or `_transient_` + our token prefix, from the database.
	 *
	 * @return string[]
	 */
	private function our_option_names(): array {
		return array_keys( $this->our_options() );
	}

	/**
	 * Our options and token rows as name => value, read from the database (not the cache).
	 *
	 * @return array<string, string>
	 */
	private function our_options(): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the table itself, past the cache.
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s ORDER BY option_name",
				$wpdb->esc_like( 'perfslow' ) . '%',
				$wpdb->esc_like( '_transient_perfslow' ) . '%',
				$wpdb->esc_like( '_transient_timeout_perfslow' ) . '%'
			)
		);

		$options = array();
		foreach ( $rows as $row ) {
			$options[ $row->option_name ] = $row->option_value;
		}
		return $options;
	}

	/**
	 * The stored autoload value of an option.
	 *
	 * @param string $name Option name.
	 */
	private function autoload_of( string $name ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the stored autoload flag.
	}
}
