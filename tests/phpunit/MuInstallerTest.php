<?php
/**
 * Loader\MuInstaller: the early loader written and removed on the owner's press (SPEC §9 #13, F6, §10, §14).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Admin\ReportScreen;
use Performant\SlowPluginFinder\Capture\Session;
use Performant\SlowPluginFinder\Loader\MuInstaller;
use Performant\SlowPluginFinder\Request\TokenGuard;
use WP_UnitTestCase;

/**
 * Covers src/Loader/MuInstaller.php and the screen's early-loader section.
 */
class MuInstallerTest extends WP_UnitTestCase {

	/**
	 * A temporary mu-plugins folder.
	 *
	 * @var string
	 */
	private string $dir = '';

	public function set_up(): void {
		parent::set_up();
		$_SERVER['REQUEST_URI'] = '/wp-admin/tools.php?page=performant-slow-plugin-finder'; // wp_nonce_field() adds the referer from it.
		$this->dir              = get_temp_dir() . 'perfslow-mu-' . wp_generate_password( 8, false );
	}

	public function tear_down(): void {
		if ( file_exists( $this->dir . '/' . MuInstaller::FILE_NAME ) ) {
			unlink( $this->dir . '/' . MuInstaller::FILE_NAME ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		unset( $_GET['perfslow_run'], $_GET['loader_error'], $_POST['loader'], $_POST['_wpnonce'], $_REQUEST['_wpnonce'] );
		Session::reset();
		TokenGuard::read_request( array() );
		parent::tear_down();
	}

	private function installer(): MuInstaller {
		return new MuInstaller( $this->dir );
	}

	private function write_foreign(): string {
		mkdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		$contents = "<?php\n// Someone else's file.\n";
		file_put_contents( $this->dir . '/' . MuInstaller::FILE_NAME, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $contents;
	}

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		if ( 'administrator' === $role && is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
	}

	public function test_install_writes_our_file_and_remove_deletes_it(): void {
		$installer = $this->installer();
		$this->assertSame( 'absent', $installer->status() );

		$this->assertTrue( $installer->install() );
		$this->assertSame( 'ours', $installer->status() );
		$this->assertStringContainsString( MuInstaller::HEADER, (string) file_get_contents( $installer->path() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( $this->dir . '/performant-slow-plugin-finder-loader.php', $installer->path() );

		$this->assertTrue( $installer->remove() );
		$this->assertSame( 'absent', $installer->status() );
		$this->assertFileDoesNotExist( $installer->path() );
	}

	public function test_written_file_is_valid_php(): void {
		$tokens = token_get_all( $this->installer()->contents(), TOKEN_PARSE ); // Throws ParseError on a syntax error.
		$this->assertSame( T_OPEN_TAG, $tokens[0][0] );
	}

	public function test_not_direct_filesystem_is_not_writable_and_the_screen_shows_path_and_contents(): void {
		add_filter( 'filesystem_method', static fn() => 'ftpext' );
		$installer = $this->installer();

		$result = $installer->install();

		$this->assertWPError( $result );
		$this->assertSame( 'perfslow_loader_not_writable', $result->get_error_code() );
		$this->assertSame( 'absent', $installer->status() );

		$_GET['loader_error'] = 'perfslow_loader_not_writable';
		ob_start();
		ReportScreen::loader_section( $installer );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'The mu-plugins folder is not writable. Create this file by hand:', $html );
		$this->assertStringContainsString( esc_html( $installer->path() ), $html );
		$this->assertStringContainsString( esc_textarea( $installer->contents() ), $html );
		$this->assertMatchesRegularExpression( '/<textarea[^>]*readonly/', $html );
	}

	public function test_screen_shows_status_and_the_right_button(): void {
		$installer = $this->installer();
		ob_start();
		ReportScreen::loader_section( $installer );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Not installed: plugins that load before this one are not timed.', $html );
		$this->assertStringContainsString( 'Install early loader', $html );
		$this->assertStringNotContainsString( '<textarea', $html );

		$installer->install();
		ob_start();
		ReportScreen::loader_section( $installer );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Installed.', $html );
		$this->assertStringContainsString( 'value="remove"', $html );
	}

	public function test_foreign_file_is_never_overwritten_or_deleted(): void {
		$contents  = $this->write_foreign();
		$installer = $this->installer();

		$this->assertSame( 'foreign', $installer->status() );
		$this->assertSame( 'perfslow_loader_foreign', $installer->install()->get_error_code() );
		$this->assertSame( $contents, file_get_contents( $installer->path() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( 'perfslow_loader_foreign', $installer->remove()->get_error_code() );
		$this->assertSame( $contents, file_get_contents( $installer->path() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_loader_without_perfslow_run_adds_no_query_and_no_output(): void {
		global $wpdb;
		$installer = $this->installer();
		$installer->install();
		$before = $wpdb->num_queries;

		ob_start();
		include $installer->path();
		$output = (string) ob_get_clean();

		$this->assertSame( 0, $wpdb->num_queries - $before );
		$this->assertSame( '', $output );
		$this->assertFalse( Session::is_active() );
		$this->assertFalse( defined( 'PERFSLOW_EARLY_LOADER' ) );
	}

	public function test_loader_starts_no_session_while_the_plugin_is_not_active(): void {
		update_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			update_site_option( 'active_sitewide_plugins', array() );
		}
		$installer = $this->installer();
		$installer->install();
		$_GET['perfslow_run'] = str_repeat( 'a', 32 );

		ob_start();
		include $installer->path();
		$output = (string) ob_get_clean();

		$this->assertSame( '', $output );
		$this->assertFalse( Session::is_active() );
		$this->assertFalse( defined( 'PERFSLOW_EARLY_LOADER' ) );
	}

	public function test_loader_handler_refuses_a_missing_nonce_and_an_editor(): void {
		add_filter( 'wp_redirect', '__return_false' );
		$installer = $this->installer();
		$this->as_role( 'administrator' );
		try {
			ReportScreen::save_loader( $installer );
			$this->fail( 'No nonce must be refused.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 'absent', $installer->status() );
		}

		$this->as_role( 'editor' );
		$nonce                = wp_create_nonce( 'perfslow_loader' );
		$_POST['_wpnonce']    = $nonce;
		$_REQUEST['_wpnonce'] = $nonce;
		try {
			ReportScreen::save_loader( $installer );
			$this->fail( 'An editor must be refused.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 'absent', $installer->status() );
		}

		$this->as_role( 'administrator' );
		$nonce                = wp_create_nonce( 'perfslow_loader' );
		$_POST['_wpnonce']    = $nonce;
		$_REQUEST['_wpnonce'] = $nonce;
		ReportScreen::save_loader( $installer );
		$this->assertSame( 'ours', $installer->status() );

		$_POST['loader'] = 'remove';
		ReportScreen::save_loader( $installer );
		$this->assertSame( 'absent', $installer->status() );
	}

	public function test_handlers_are_hooked_on_admin_post(): void {
		ReportScreen::register();
		$this->assertNotFalse( has_action( 'admin_post_perfslow_loader', array( ReportScreen::class, 'save_loader' ) ) );
	}
}
