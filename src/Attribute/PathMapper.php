<?php
/**
 * Maps a file path or a src URL to a plugin folder, must-use file, theme or core (SPEC §9 #8, F2, F3).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Attribute;

/**
 * Pure mapping: no hooks, no queries. The directory roots are read once per instance.
 */
final class PathMapper {

	/**
	 * Directory roots (normalised, trailing slash) with their kind.
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private $roots = array();

	/**
	 * Real path => plugin folder path, for symlinked plugins.
	 *
	 * @var array<string, string>
	 */
	private $links = array();

	/**
	 * URL roots: host (empty when unknown), path with trailing slash, directory with trailing slash, kind.
	 *
	 * @var array<int, array{0: string, 1: string, 2: string, 3: string}>
	 */
	private $url_roots = array();

	/**
	 * Read the roots from WordPress.
	 */
	public function __construct() {
		$plugins = $this->dir( WP_PLUGIN_DIR );
		$mu      = $this->dir( WPMU_PLUGIN_DIR );
		$themes  = $this->dir( get_theme_root() );
		$inc     = $this->dir( ABSPATH . 'wp-includes' );
		$admin   = $this->dir( ABSPATH . 'wp-admin' );

		$this->roots = array(
			array( $plugins, 'plugin' ),
			array( $mu, 'mu-plugin' ),
			array( $themes, 'theme' ),
			array( $inc, 'core' ),
			array( $admin, 'core' ),
		);

		global $wp_plugin_paths;
		foreach ( (array) $wp_plugin_paths as $link => $real ) {
			$this->links[ $this->dir( (string) $real ) ] = $this->dir( (string) $link );
		}

		$this->url_roots = array(
			$this->url_root( plugins_url(), $plugins, 'plugin' ),
			$this->url_root( (string) constant( 'WPMU_PLUGIN_URL' ), $mu, 'mu-plugin' ),
			$this->url_root( get_theme_root_uri(), $themes, 'theme' ),
			$this->url_root( includes_url(), $inc, 'core' ),
			$this->url_root( admin_url(), $admin, 'core' ),
		);
	}

	/**
	 * Map a file path.
	 *
	 * @param string $path Absolute file path.
	 * @return array{kind: string, slug: string}
	 */
	public function map_file( string $path ): array {
		if ( '' === $path ) {
			return $this->result( 'unknown' );
		}
		$path = wp_normalize_path( $path );

		foreach ( $this->links as $real => $link ) {
			if ( 0 === strpos( $path, $real ) ) {
				$path = $link . substr( $path, strlen( $real ) );
				break;
			}
		}

		foreach ( $this->roots as list( $root, $kind ) ) {
			if ( 0 !== strpos( $path, $root ) ) {
				continue;
			}
			$rest = substr( $path, strlen( $root ) );
			if ( '' === $rest ) {
				return $this->result( 'unknown' );
			}
			return 'core' === $kind ? $this->result( 'core' ) : $this->result( $kind, strtok( $rest, '/' ) );
		}

		// A file directly in ABSPATH (wp-settings.php) is core; wp-content and the like are not.
		$abspath = $this->dir( ABSPATH );
		if ( 0 === strpos( $path, $abspath ) && false === strpos( substr( $path, strlen( $abspath ) ), '/' ) ) {
			return $this->result( 'core' );
		}
		return $this->result( 'unknown' );
	}

	/**
	 * Map a src URL (absolute, protocol-relative or relative to this site).
	 *
	 * @param string $src Script or style URL.
	 * @return array{kind: string, slug: string}
	 */
	public function map_url( string $src ): array {
		$parts = wp_parse_url( trim( $src ) );
		if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
			return $this->result( 'unknown' );
		}
		$host = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$path = rawurldecode( $parts['path'] );

		foreach ( $this->url_roots as list( $root_host, $root_path, $dir, $kind ) ) {
			if ( '' !== $host && '' !== $root_host && $host !== $root_host ) {
				continue;
			}
			if ( 0 === strpos( $path, $root_path ) ) {
				return $this->map_file( $dir . substr( $path, strlen( $root_path ) ) );
			}
		}
		return $this->result( 'unknown' );
	}

	/**
	 * Build a URL root entry.
	 *
	 * @param string $url  Root URL.
	 * @param string $dir  Matching directory, normalised with a trailing slash.
	 * @param string $kind Kind of the root.
	 * @return array{0: string, 1: string, 2: string, 3: string}
	 */
	private function url_root( string $url, string $dir, string $kind ): array {
		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$path  = is_array( $parts ) && isset( $parts['path'] ) ? $parts['path'] : '/';
		return array( $host, rtrim( $path, '/' ) . '/', $dir, $kind );
	}

	/**
	 * Normalise a directory and add the trailing slash.
	 *
	 * @param string $dir Directory.
	 * @return string
	 */
	private function dir( string $dir ): string {
		return trailingslashit( wp_normalize_path( $dir ) );
	}

	/**
	 * Result shape.
	 *
	 * @param string       $kind plugin, mu-plugin, theme, core or unknown.
	 * @param string|false $slug Folder or file name.
	 * @return array{kind: string, slug: string}
	 */
	private function result( string $kind, $slug = '' ): array {
		return array(
			'kind' => $kind,
			'slug' => false === $slug ? '' : $slug,
		);
	}
}
