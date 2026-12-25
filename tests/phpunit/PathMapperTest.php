<?php
/**
 * Attribute\PathMapper: files and src URLs to plugin, mu-plugin, theme or core (SPEC §9 #8, F2, F3).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Attribute\PathMapper;
use WP_UnitTestCase;

/**
 * Covers src/Attribute/PathMapper.php.
 */
class PathMapperTest extends WP_UnitTestCase {

	public function tear_down() {
		Lab::remove();
		parent::tear_down();
	}

	public function test_files_map_to_kind_and_slug() {
		$m      = new PathMapper();
		$themes = get_theme_root();
		$cases  = array(
			array( WP_PLUGIN_DIR . '/akismet/akismet.php', 'plugin', 'akismet' ),
			array( WP_PLUGIN_DIR . '/hello.php', 'plugin', 'hello.php' ),
			array( WPMU_PLUGIN_DIR . '/lab-pages.php', 'mu-plugin', 'lab-pages.php' ),
			array( WPMU_PLUGIN_DIR . '/loader/main.php', 'mu-plugin', 'loader' ),
			array( $themes . '/child-theme/functions.php', 'theme', 'child-theme' ),
			array( $themes . '/parent-theme/inc/x.php', 'theme', 'parent-theme' ),
			array( ABSPATH . 'wp-includes/class-wpdb.php', 'core', '' ),
			array( ABSPATH . 'wp-admin/includes/plugin.php', 'core', '' ),
			array( ABSPATH . 'wp-settings.php', 'core', '' ),
			array( WP_CONTENT_DIR . '/cache/x.php', 'unknown', '' ),
			array( WP_CONTENT_DIR . '/uploads/x.php', 'unknown', '' ),
			array( '', 'unknown', '' ),
		);
		foreach ( $cases as list( $path, $kind, $slug ) ) {
			$this->assertSame(
				array(
					'kind' => $kind,
					'slug' => $slug,
				),
				$m->map_file( $path ),
				$path
			);
		}
	}

	public function test_symlinked_plugin_real_path_maps_to_the_link() {
		Lab::install_symlinked( 'lab-queries' );
		$real = realpath( WP_PLUGIN_DIR . '/' . Lab::LINK_NAME ) . '/lab-queries.php';
		$m    = new PathMapper();
		$this->assertSame(
			array(
				'kind' => 'plugin',
				'slug' => 'lab-symlinked',
			),
			$m->map_file( $real )
		);
	}

	public function test_urls_map_as_their_files_do() {
		$m    = new PathMapper();
		$plug = array(
			'kind' => 'plugin',
			'slug' => 'akismet',
		);
		$core = array(
			'kind' => 'core',
			'slug' => '',
		);
		$unk  = array(
			'kind' => 'unknown',
			'slug' => '',
		);
		$url  = plugins_url( 'akismet/a.js' );
		$path = wp_parse_url( $url, PHP_URL_PATH );
		$this->assertSame( $plug, $m->map_url( $url ) );
		$this->assertSame( $plug, $m->map_url( $url . '?ver=1.2' ) );
		$this->assertSame( $plug, $m->map_url( $path ) );
		$this->assertSame( $plug, $m->map_url( '//' . wp_parse_url( $url, PHP_URL_HOST ) . ( wp_parse_url( $url, PHP_URL_PORT ) ? ':' . wp_parse_url( $url, PHP_URL_PORT ) : '' ) . $path ) );
		$this->assertSame(
			array(
				'kind' => 'mu-plugin',
				'slug' => 'lab-pages.php',
			),
			$m->map_url( WPMU_PLUGIN_URL . '/lab-pages.php' )
		);
		$this->assertSame(
			array(
				'kind' => 'theme',
				'slug' => 'child-theme',
			),
			$m->map_url( get_theme_root_uri() . '/child-theme/style.css?ver=3' )
		);
		$this->assertSame( $core, $m->map_url( includes_url( 'js/jquery/jquery.min.js' ) ) );
		$this->assertSame( $core, $m->map_url( admin_url( 'js/common.js' ) ) );
		$this->assertSame( $unk, $m->map_url( 'https://cdn.example.org' . $path ) );
		$this->assertSame( $unk, $m->map_url( content_url( 'cache/lab/combined.min.js' ) ) );
		$this->assertSame( $unk, $m->map_url( '' ) );
	}

	public function test_mapping_adds_no_queries() {
		$m = new PathMapper();
		global $wpdb;
		$before = $wpdb->num_queries;
		$m->map_file( WP_PLUGIN_DIR . '/akismet/akismet.php' );
		$m->map_url( plugins_url( 'akismet/a.js?ver=1' ) );
		$this->assertSame( $before, $wpdb->num_queries );
	}
}
