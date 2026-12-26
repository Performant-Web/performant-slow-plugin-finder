<?php
/**
 * Writes or removes the early-loader file in mu-plugins, on the owner's press only (SPEC §9 #13, F6, §6.6).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Loader;

use WP_Error;

/**
 * Knows the file by its header line: a file of that name without it is someone else's and never touched.
 */
final class MuInstaller {

	public const FILE_NAME = 'performant-slow-plugin-finder-loader.php';

	public const HEADER = 'Performant Slow Plugin Finder early loader';

	/**
	 * The mu-plugins folder.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Basename of our main plugin file, e.g. `performant-slow-plugin-finder/performant-slow-plugin-finder.php`.
	 *
	 * @var string|null
	 */
	private ?string $basename;

	/**
	 * Injected for tests; defaults to WPMU_PLUGIN_DIR and our own main file.
	 *
	 * @param string|null $dir      The mu-plugins folder.
	 * @param string|null $basename Our main file, relative to the plugins folder.
	 */
	public function __construct( ?string $dir = null, ?string $basename = null ) {
		$this->dir      = untrailingslashit( $dir ?? WPMU_PLUGIN_DIR );
		$this->basename = $basename; // Read lazily: uninstall.php runs without our main file, so PERFSLOW_FILE is not defined there.
	}

	/**
	 * Full path of the loader file.
	 *
	 * @return string
	 */
	public function path(): string {
		return $this->dir . '/' . self::FILE_NAME;
	}

	/**
	 * `absent`, `ours` (our header is in it) or `foreign` (a file of that name without it).
	 *
	 * @return string
	 */
	public function status(): string {
		$path = $this->path();
		if ( ! file_exists( $path ) ) {
			return 'absent';
		}
		$head = (string) file_get_contents( $path, false, null, 0, 512 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file's first bytes.
		return str_contains( $head, self::HEADER ) ? 'ours' : 'foreign';
	}

	/**
	 * The loader's code. Free on every request without `perfslow_run` (SPEC §10); does nothing once
	 * our plugin is deactivated (§14); otherwise starts the session before the other plugins load.
	 *
	 * @return string
	 */
	public function contents(): string {
		$main  = var_export( $this->basename ?? plugin_basename( PERFSLOW_FILE ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a PHP string literal.
		$lines = array(
			'<?php',
			'/**',
			' * Plugin Name: Performant Slow Plugin Finder early loader',
			' * Description: Lets Performant Slow Plugin Finder time plugins that load before it. Does nothing unless a measurement was asked for. Remove it from Tools → Slow Plugin Finder.',
			' */',
			'',
			'if ( ! defined( \'ABSPATH\' ) || ! isset( $_GET[\'perfslow_run\'] ) || PHP_VERSION_ID < 80000 ) {',
			'	return;',
			'}',
			'',
			'call_user_func(',
			'	static function () {',
			'		$main = MAIN;',
			'		$file = WP_PLUGIN_DIR . \'/\' . $main;',
			'		$site = is_multisite() ? (array) get_site_option( \'active_sitewide_plugins\', array() ) : array();',
			'		if ( ! is_readable( $file ) || ( ! in_array( $main, (array) get_option( \'active_plugins\', array() ), true ) && ! isset( $site[ $main ] ) ) ) {',
			'			return;',
			'		}',
			'		require_once dirname( $file ) . \'/src/Autoloader.php\';',
			'		Performant\\SlowPluginFinder\\Autoloader::register( dirname( $file ) . \'/src\' );',
			'		define( \'PERFSLOW_EARLY_LOADER\', true );',
			'		Performant\\SlowPluginFinder\\Capture\\Session::maybe_start();',
			'	}',
			');',
			'',
		);
		return str_replace( 'MAIN;', $main . ';', implode( "\n", $lines ) );
	}

	/**
	 * Write the loader file. Never over someone else's file.
	 *
	 * @return true|WP_Error
	 */
	public function install() {
		$status = $this->status();
		if ( 'foreign' === $status ) {
			return $this->foreign_error();
		}
		$fs = $this->filesystem();
		if ( ! $fs ) {
			return $this->not_writable_error();
		}
		if ( ! $fs->is_dir( $this->dir ) && ! $fs->mkdir( $this->dir, FS_CHMOD_DIR ) ) {
			return $this->not_writable_error();
		}
		if ( ! $fs->put_contents( $this->path(), $this->contents(), FS_CHMOD_FILE ) ) {
			return $this->not_writable_error();
		}
		return true;
	}

	/**
	 * Delete the loader file if it is ours.
	 *
	 * @return true|WP_Error
	 */
	public function remove() {
		$status = $this->status();
		if ( 'absent' === $status ) {
			return true;
		}
		if ( 'foreign' === $status ) {
			return $this->foreign_error();
		}
		$fs = $this->filesystem();
		if ( ! $fs || ! $fs->delete( $this->path() ) ) {
			return $this->not_writable_error();
		}
		return true;
	}

	/**
	 * The direct filesystem, when the folder (or, before it exists, its parent) can be written; else null.
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	private function filesystem() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$context = is_dir( $this->dir ) ? $this->dir : dirname( $this->dir );
		if ( 'direct' !== get_filesystem_method( array(), $context, true ) ) {
			return null;
		}
		if ( ! WP_Filesystem( false, $context, true ) ) {
			return null;
		}
		global $wp_filesystem;
		return $wp_filesystem instanceof \WP_Filesystem_Base ? $wp_filesystem : null;
	}

	/**
	 * The folder cannot be written: the screen shows the contents to place by hand.
	 *
	 * @return WP_Error
	 */
	private function not_writable_error(): WP_Error {
		return new WP_Error( 'perfslow_loader_not_writable', __( 'The mu-plugins folder is not writable. Create this file by hand:', 'performant-slow-plugin-finder' ) );
	}

	/**
	 * A file of our name that we did not write.
	 *
	 * @return WP_Error
	 */
	private function foreign_error(): WP_Error {
		return new WP_Error( 'perfslow_loader_foreign', __( 'A file with the early loader\'s name exists but was not written by this plugin, so it was left as it is.', 'performant-slow-plugin-finder' ) );
	}
}
