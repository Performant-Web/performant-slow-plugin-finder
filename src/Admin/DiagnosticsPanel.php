<?php
/**
 * The Copy diagnostics panel on the Slow Plugin Finder screen (CORE C8, SPEC §7).
 *
 * @package Performant\SlowPluginFinder
 */

namespace Performant\SlowPluginFinder\Admin;

/**
 * Prints the heading, the privacy line and the button. The text itself is fetched from the
 * diagnostics route on click, so rendering the screen adds no query.
 */
final class DiagnosticsPanel {

	/**
	 * Print the panel.
	 */
	public static function render(): void {
		echo '<h2>' . esc_html__( 'Copy diagnostics', 'performant-slow-plugin-finder' ) . '</h2>';
		echo '<p>' . esc_html__( 'Paste this into your support request. It holds no personal data.', 'performant-slow-plugin-finder' ) . '</p>';
		echo '<p><button type="button" class="button" id="perfslow-diagnostics-copy" hidden>' . esc_html__( 'Copy diagnostics', 'performant-slow-plugin-finder' ) . '</button></p>';
		echo '<p id="perfslow-diagnostics-status" aria-live="polite"></p>';
		echo '<textarea id="perfslow-diagnostics" class="large-text code" rows="12" readonly hidden aria-label="' . esc_attr__( 'Diagnostics', 'performant-slow-plugin-finder' ) . '"></textarea>';
	}
}
