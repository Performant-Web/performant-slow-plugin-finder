<?php
/**
 * Test helper: installs the lab fixtures (tests/fixtures/lab) into the test site and removes them.
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Not a test case: static helpers shared by tests.
 */
class Lab {

	const PLUGINS   = array( 'lab-queries', 'lab-helper', 'lab-caller', 'lab-mu-loaded', 'lab-hooks', 'lab-http', 'lab-errors' );
	const MU_FILES  = array( 'lab-mu-loader.php', 'lab-pages.php' );
	const LINK_NAME = 'lab-symlinked';

	/**
	 * Copies the named plugins (or mu files, by file name) into the site, and the combined cache file for lab-queries.
	 *
	 * @param string ...$names Plugin folder names, or mu file names such as lab-pages.php.
	 */
	public static function install( string ...$names ): void {
		foreach ( $names as $name ) {
			if ( in_array( $name, self::MU_FILES, true ) ) {
				wp_mkdir_p( WPMU_PLUGIN_DIR );
				copy( self::fixtures() . '/mu/' . $name, WPMU_PLUGIN_DIR . '/' . $name );
				continue;
			}
			self::copy_dir( self::fixtures() . '/plugins/' . $name, WP_PLUGIN_DIR . '/' . $name );
			if ( 'lab-queries' === $name ) {
				wp_mkdir_p( dirname( self::cache_file() ) );
				file_put_contents( self::cache_file(), '/* lab combined */' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	/**
	 * Requires the installed main file, so paths on the stack are real plugin paths.
	 *
	 * @param string $name Plugin folder name.
	 */
	public static function load( string $name ): void {
		require WP_PLUGIN_DIR . '/' . $name . '/' . $name . '.php';
	}

	/**
	 * Copies lab-queries outside WP_PLUGIN_DIR, links it as lab-symlinked and registers the real path.
	 *
	 * @param string $name Plugin folder name (lab-queries).
	 * @throws RuntimeException When the copy or the link fails.
	 */
	public static function install_symlinked( string $name ): void {
		$target = self::temp_dir() . '/' . $name;
		self::copy_dir( self::fixtures() . '/plugins/' . $name, $target );
		$link = WP_PLUGIN_DIR . '/' . self::LINK_NAME;
		// Fail loudly: a filesystem without symlinks must give a red test, never a silent pass.
		if ( ! @symlink( $target, $link ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_symlink
			throw new RuntimeException( 'Lab could not create the symlink ' . $link ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		wp_register_plugin_realpath( WP_PLUGIN_DIR . '/' . self::LINK_NAME . '/' . $name . '.php' );
	}

	/** Path of the combined cache file. */
	public static function cache_file(): string {
		return WP_CONTENT_DIR . '/cache/lab/combined.min.js';
	}

	/** Deletes every copy, the link, the cache file and the lab_queries_* options. */
	public static function remove(): void {
		$link = WP_PLUGIN_DIR . '/' . self::LINK_NAME;
		if ( is_link( $link ) ) {
			unlink( $link ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes a symlink, not a file's contents.
		}
		foreach ( self::PLUGINS as $name ) {
			self::delete_dir( WP_PLUGIN_DIR . '/' . $name );
		}
		foreach ( self::MU_FILES as $file ) {
			wp_delete_file( WPMU_PLUGIN_DIR . '/' . $file );
		}
		self::delete_dir( dirname( self::cache_file() ) );

		self::delete_dir( self::temp_dir() );
		delete_option( 'lab_queries_a' );
		delete_option( 'lab_queries_b' );
	}

	/** Folder of the lab fixtures. */
	private static function fixtures(): string {
		return dirname( __DIR__ ) . '/fixtures/lab';
	}

	/** Folder outside WP_PLUGIN_DIR that the symlinked plugin really lives in. */
	private static function temp_dir(): string {
		return get_temp_dir() . 'perfslow-lab';
	}

	/**
	 * Recursive copy.
	 *
	 * @param string $from Source folder.
	 * @param string $to   Destination folder.
	 * @throws RuntimeException When a file cannot be copied.
	 */
	private static function copy_dir( string $from, string $to ): void {
		wp_mkdir_p( $to );
		foreach ( (array) scandir( $from ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			if ( is_dir( "$from/$item" ) ) {
				self::copy_dir( "$from/$item", "$to/$item" );
			} elseif ( ! copy( "$from/$item", "$to/$item" ) ) {
				throw new RuntimeException( 'Lab could not copy ' . "$from/$item" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}
	}

	/**
	 * Recursive delete; does nothing when the folder is absent.
	 *
	 * @param string $dir Folder.
	 */
	private static function delete_dir( string $dir ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : wp_delete_file( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
