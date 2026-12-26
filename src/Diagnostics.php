<?php
/**
 * The Copy diagnostics block and its Site Health section (CORE C8, SPEC §7).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder;

use Performant\SlowPluginFinder\Attribute\Labeler;
use Performant\SlowPluginFinder\Capture\Session;
use Performant\SlowPluginFinder\Loader\MuInstaller;
use Performant\SlowPluginFinder\Report\RunStore;

/**
 * Builds plain text the owner pastes into a support request. Nothing is sent anywhere, and no
 * measured path, option value, user detail or token goes in it. Checks no capability itself.
 */
final class Diagnostics {

	/**
	 * Site Health section key.
	 */
	public const SECTION = 'performant-slow-plugin-finder';

	/**
	 * Hook the Site Health section (admin only).
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'site_health' ) );
	}

	/**
	 * Add our section to Site Health → Info.
	 *
	 * @param mixed $info Sections so far.
	 * @return array<string, mixed>
	 */
	public static function site_health( $info ): array {
		$info   = is_array( $info ) ? $info : array();
		$fields = array();
		foreach ( self::fields() as $label => $value ) {
			$fields[ sanitize_key( $label ) ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		$info[ self::SECTION ] = array(
			'label'  => __( 'Performant Slow Plugin Finder', 'performant-slow-plugin-finder' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * The block as plain text, one "label: value" per line; multi-line values are indented.
	 *
	 * @return string
	 */
	public static function text(): string {
		$lines = array();
		foreach ( self::fields() as $label => $value ) {
			$parts   = explode( "\n", $value );
			$lines[] = $label . ': ' . array_shift( $parts );
			foreach ( $parts as $part ) {
				$lines[] = '  ' . $part;
			}
		}
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Label → value, in the order the block prints them.
	 *
	 * @return array<string, string>
	 */
	public static function fields(): array {
		global $wpdb, $wp_version;
		$unknown = 'unknown';
		$server  = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$db      = $wpdb instanceof \wpdb ? (string) $wpdb->db_server_info() : '';
		$theme   = wp_get_theme();
		$store   = new RunStore();
		$paths   = $store->paths();

		$fields = array(
			'WordPress'         => $wp_version . ( is_multisite() ? ', multisite: yes' : ', multisite: no' ),
			'PHP'               => PHP_VERSION,
			'Database'          => '' !== $db ? $db : $unknown,
			'Web server'        => '' !== $server ? $server : $unknown,
			'Plugin version'    => PERFSLOW_VERSION . ' (db ' . self::text_of( get_option( Lifecycle::OPTION_DB_VERSION, '' ), $unknown ) . ')',
			'Site'              => self::site(),
			'Keep data'         => get_option( Lifecycle::OPTION_KEEP_DATA ) ? 'yes' : 'no',
			'Early loader'      => ( new MuInstaller() )->status(),
			'SAVEQUERIES'       => self::savequeries(),
			'Object cache'      => wp_using_ext_object_cache() ? 'yes' : 'no',
			'Active plugins'    => self::plugins(),
			'Theme'             => self::theme( $theme ),
			'Results'           => self::results( $paths ),
			'Detected problems' => self::problems( $store, $paths ),
		);
		return $fields;
	}

	/**
	 * A scalar option as text.
	 *
	 * @param mixed  $value   Value.
	 * @param string $fallback Text when empty.
	 * @return string
	 */
	private static function text_of( $value, string $fallback ): string {
		return is_scalar( $value ) && '' !== (string) $value ? (string) $value : $fallback;
	}

	/**
	 * Scheme and host of the home URL, nothing else.
	 *
	 * @return string
	 */
	private static function site(): string {
		$parts = wp_parse_url( home_url() );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return 'unknown';
		}
		return $parts['scheme'] . '://' . $parts['host'];
	}

	/**
	 * SAVEQUERIES as the site has it.
	 *
	 * @return string
	 */
	private static function savequeries(): string {
		$defined = defined( 'SAVEQUERIES' );
		$state   = Session::query_saving( $defined, $defined ? constant( 'SAVEQUERIES' ) : null );
		if ( 'ours' === $state ) {
			return 'not defined';
		}
		return 'site' === $state ? 'true' : 'false';
	}

	/**
	 * Active plugins, one per line, by name ascending.
	 *
	 * @return string
	 */
	private static function plugins(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed = get_plugins();
		$files     = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$files[ (string) $file ] = false;
		}
		if ( is_multisite() ) {
			foreach ( array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) as $file ) {
				$files[ (string) $file ] = true;
			}
		}
		$lines = array();
		foreach ( $files as $file => $network ) {
			$head = $installed[ $file ] ?? array();
			$name = '' !== (string) ( $head['Name'] ?? '' ) ? (string) $head['Name'] : $file;
			$line = trim( $name . ' ' . (string) ( $head['Version'] ?? '' ) );
			$lines[ $line . ( $network ? ' (network)' : '' ) ] = $name;
		}
		uasort( $lines, 'strcasecmp' );
		return $lines ? implode( "\n", array_keys( $lines ) ) : 'none';
	}

	/**
	 * Theme name and version, and the parent's.
	 *
	 * @param \WP_Theme $theme Active theme.
	 * @return string
	 */
	private static function theme( \WP_Theme $theme ): string {
		$text   = trim( (string) $theme->get( 'Name' ) . ' ' . (string) $theme->get( 'Version' ) );
		$parent = $theme->parent();
		if ( $parent ) {
			$text .= ' (parent: ' . trim( (string) $parent->get( 'Name' ) . ' ' . (string) $parent->get( 'Version' ) ) . ')';
		}
		return '' !== $text ? $text : 'unknown';
	}

	/**
	 * Counts only.
	 *
	 * @param array<int, array{path: string, last: int, count: int}> $paths Addresses with results.
	 * @return string
	 */
	private static function results( array $paths ): string {
		if ( ! $paths ) {
			return 'none';
		}
		$runs = array_sum( array_column( $paths, 'count' ) );
		return count( $paths ) . ' addresses, ' . $runs . ' runs';
	}

	/**
	 * Cause-and-fix text for the flags of the most recent run.
	 *
	 * @param RunStore                                               $store Store.
	 * @param array<int, array{path: string, last: int, count: int}> $paths Addresses with results.
	 * @return string
	 */
	private static function problems( RunStore $store, array $paths ): string {
		$latest = null;
		foreach ( $paths as $row ) {
			$runs = $store->runs( $row['path'] );
			if ( $runs && ( null === $latest || (int) ( $runs[0]['time'] ?? 0 ) > (int) ( $latest['time'] ?? 0 ) ) ) {
				$latest = $runs[0];
			}
		}
		$flags = $latest && is_array( $latest['flags'] ?? null ) ? $latest['flags'] : array();
		$lines = array();
		foreach ( Labeler::flag_texts() as $flag => $text ) {
			if ( in_array( $flag, $flags, true ) ) {
				$lines[] = $text;
			}
		}
		return $lines ? implode( "\n", $lines ) : 'none';
	}
}
