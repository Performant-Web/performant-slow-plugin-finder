<?php
/**
 * Suggested privacy-policy text for Settings → Privacy (CORE C13, SPEC §13).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder;

/**
 * Adds one paragraph to the suggested privacy policy. There is no exporter and no eraser: the plugin stores
 * no personal data (SPEC §13). Admin only, so a front-end request runs no query for this (SPEC §10).
 */
final class Privacy {

	/**
	 * Hook the policy text (admin only).
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'add_policy_text' ) );
	}

	/**
	 * Add the suggested text. The privacy helpers live in wp-admin, so the function is checked first.
	 */
	public static function add_policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Performant Slow Plugin Finder',
			wp_kses_post( wpautop( self::policy_text() ) )
		);
	}

	/**
	 * The paragraph, in SPEC §13's words. Kept in one place so the policy and the spec cannot drift apart.
	 */
	public static function policy_text(): string {
		return __(
			'Performant Slow Plugin Finder stores no personal data. When an administrator measures a page of this site, it stores the page\'s path without any query string, times, counts, plugin folder names and versions, and option names and sizes. It does not store cookies, request bodies, headers, IP addresses, user names or option values, and it sends nothing off this site.',
			'performant-slow-plugin-finder'
		);
	}
}
