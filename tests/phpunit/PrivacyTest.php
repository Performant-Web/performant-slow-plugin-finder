<?php
/**
 * Privacy policy text (CORE C13, SPEC §13).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Tests;

use Performant\SlowPluginFinder\Privacy;
use WP_Privacy_Policy_Content;
use WP_UnitTestCase;

/**
 * Covers src/Privacy.php.
 */
class PrivacyTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// The privacy helpers live in wp-admin and only store text on an admin screen.
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		set_current_screen( 'dashboard' );
		Privacy::register();
	}

	public function test_policy_is_added_on_admin_init() {
		$this->assertNotFalse( has_action( 'admin_init', array( Privacy::class, 'add_policy_text' ) ) );
	}

	public function test_suggested_policy_text_says_no_personal_data_and_nothing_sent() {
		// Core stores the text only while admin_init runs. Run just our callback: the other admin_init callbacks
		// check for core updates over HTTP, which the test environment cannot make.
		$saved = $GLOBALS['wp_filter']['admin_init'] ?? null;
		remove_all_actions( 'admin_init' );
		Privacy::register();
		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core action
		if ( null === $saved ) {
			unset( $GLOBALS['wp_filter']['admin_init'] );
		} else {
			$GLOBALS['wp_filter']['admin_init'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- puts core's admin_init hooks back
		}

		$entry = null;
		foreach ( WP_Privacy_Policy_Content::get_suggested_policy_text() as $section ) {
			if ( 'Performant Slow Plugin Finder' === $section['plugin_name'] ) {
				$entry = $section['policy_text'];
			}
		}

		$this->assertNotNull( $entry, 'No suggested policy entry for the plugin.' );
		$this->assertStringContainsString( 'stores no personal data', $entry );
		$this->assertStringContainsString( 'sends nothing off this site', $entry );
	}

	public function test_registers_no_exporter_or_eraser() {
		// Core's filter names; we only read them to check that the plugin added nothing to them.
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		foreach ( array_merge( array_keys( $exporters ), array_keys( $erasers ) ) as $key ) {
			$this->assertStringNotContainsString( 'perfslow', $key );
			$this->assertStringNotContainsString( 'slow-plugin-finder', $key );
		}
	}
}
